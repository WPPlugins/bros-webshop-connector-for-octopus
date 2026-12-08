<?php

namespace Bros\OctopusWooFree\Persistence;

use Bros\OctopusWooFree\Config\DossierProfileStore;
use Bros\OctopusWooFree\Config\InstallationState;
use Bros\OctopusWooFree\Config\Settings;
use Bros\OctopusWooFree\Domain\Invoice\BookThroughQueue;
use Bros\OctopusWooFree\Domain\Tax\SalesVatMatrix;
use Bros\OctopusWooFree\Support\SupportCode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Versioned migration runner.
 *
 * Every release that changes persisted data adds a new migration step here.
 * Steps are kept in the newest plugin build, so a customer can skip one or
 * more intermediate plugin versions and still reach the current structure in
 * the correct order. Each step must be safe to run once and must preserve
 * existing customer choices unless that release explicitly requires a change.
 */
final class MigrationRunner {
	const SCHEMA_OPTION_NAME = 'bros_octopus_free_schema_version';
	const SCHEMA_VERSION     = '0.2.0';
	const DATA_OPTION_NAME   = 'bros_octopus_free_data_version';
	const DATA_VERSION       = '1.0.0-rc1';
	const PLUGIN_OPTION_NAME = 'bros_octopus_free_plugin_version';

	public static function maybe_migrate() {
		$schema_current = (string) get_option( self::SCHEMA_OPTION_NAME, '' );
		if ( self::SCHEMA_VERSION !== $schema_current ) {
			self::migrate_schema();
		}

		$data_current = (string) get_option( self::DATA_OPTION_NAME, '0.0.0' );
		if ( '' === $data_current ) {
			$data_current = '0.0.0';
		}

		if ( version_compare( $data_current, self::DATA_VERSION, '<' ) ) {
			if ( false === self::migrate_data( $data_current ) ) {
				return;
			}
		}

		$current_plugin_version = (string) get_option( self::PLUGIN_OPTION_NAME, '' );
		if ( defined( 'BROS_OCTOPUS_FREE_VERSION' ) && BROS_OCTOPUS_FREE_VERSION !== $current_plugin_version ) {
			self::migrate_plugin_release( $current_plugin_version, BROS_OCTOPUS_FREE_VERSION );
			update_option( self::PLUGIN_OPTION_NAME, BROS_OCTOPUS_FREE_VERSION, false );
		}
	}


	/**
	 * Small release-level migrations that intentionally change a persisted
	 * test-build choice without advancing the long-lived data schema.
	 */
	private static function migrate_plugin_release( $from_version, $to_version ) {
		if ( '1.0.19-test' === (string) $to_version ) {
			self::reset_eu_b2c_mode_to_belgian_default();
		}

		if ( in_array( (string) $to_version, array( '1.0.39-test', '1.0.40-test', '1.0.41-test', '1.0.42-test', '1.0.43-test' ), true ) ) {
			self::retime_test_bookthrough_batches();
		}

	}

	/**
	 * 1.0.39-test through 1.0.43-test temporarily keep the automatic batch cadence at five minutes.
	 * Existing pending route actions from the one-hour test build are re-timed so
	 * testers do not have to wait for an already scheduled one-hour slot. Queue
	 * contents, document numbers and accounting state are not changed.
	 */
	private static function retime_test_bookthrough_batches() {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		$queue = get_option( BookThroughQueue::QUEUE_OPTION, array() );
		if ( ! is_array( $queue ) || empty( $queue ) ) {
			return;
		}

		$routes = array();
		foreach ( $queue as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$dossier_id  = isset( $entry['dossier_id'] ) ? absint( $entry['dossier_id'] ) : 0;
			$bookyear_id = isset( $entry['bookyear_id'] ) ? absint( $entry['bookyear_id'] ) : 0;
			$journal     = isset( $entry['journal'] ) ? strtoupper( sanitize_text_field( (string) $entry['journal'] ) ) : '';
			if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal ) {
				continue;
			}

			$args = array( $dossier_id, $bookyear_id, $journal );
			$routes[ implode( '|', array_map( 'strval', $args ) ) ] = $args;
		}

		foreach ( $routes as $args ) {
			as_unschedule_all_actions( BookThroughQueue::BATCH_HOOK, $args, BookThroughQueue::BATCH_GROUP );
			as_schedule_single_action(
				time() + BookThroughQueue::AUTO_DELAY_SECONDS,
				BookThroughQueue::BATCH_HOOK,
				$args,
				BookThroughQueue::BATCH_GROUP,
				true
			);
		}
	}

	/**
	 * 1.0.41-test upgrade repair for orders that exhausted SEND-207 while an
	 * earlier local invoice delivery was unresolved. If that exact predecessor
	 * is already resolved at upgrade time, schedule only the earliest waiting
	 * successor for a fresh normal processing pass. The processor itself then
	 * re-validates the live FIFO guard and clears stale sequence metadata.
	 */
	/**
	 * 1.0.42-test hotfix: order scanning must not run during plugins_loaded.
	 * Run the one-time 1.0.41 SEND-207 repair only after WooCommerce has
	 * initialized. Any runtime/query error is contained so the site remains up.
	 */
	public static function run_deferred_delivery_waiter_repair() {
		if ( ! defined( 'BROS_OCTOPUS_FREE_VERSION' ) || ! in_array( (string) BROS_OCTOPUS_FREE_VERSION, array( '1.0.42-test', '1.0.43-test' ), true ) ) {
			return;
		}

		$is_1043  = '1.0.43-test' === (string) BROS_OCTOPUS_FREE_VERSION;
		$done_key = $is_1043 ? 'bros_octopus_free_1043_delivery_repair_done' : 'bros_octopus_free_1042_delivery_waiter_repair_done';
		if ( 'yes' === (string) get_option( $done_key, '' ) ) {
			return;
		}

		try {
			// 1.0.44-test: repair_stale_manually_skipped_delivery_states() is
			// capped at one query batch (100 orders) per call. If a site has
			// more matching orders than that, the done-flag must not be set
			// yet, or every order past the first 100 would be silently and
			// permanently skipped. Only mark this repair done once a pass
			// reports the queue is actually exhausted (see that method).
			$stale_repair_exhausted = true;
			if ( $is_1043 ) {
				$stale_repair_exhausted = self::repair_stale_manually_skipped_delivery_states();
			}
			self::resume_resolved_delivery_waiters();
			if ( $stale_repair_exhausted ) {
				update_option( $done_key, 'yes', false );
			}
		} catch ( \Throwable $e ) {
			// Fail closed: leave the repair pending for a later request, but never
			// take WordPress down because an upgrade-repair query failed.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'B.R.O.S. deferred delivery repair failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	/**
	 * 1.0.43-test: earlier test builds could correctly store
	 * MANUALLY_SKIPPED but leave the old local SEND support code and overall
	 * ACTION_REQUIRED status behind. Repair only that proven stale combination.
	 * No Octopus, mail or accounting write is performed.
	 *
	 * 1.0.44-test: this query is capped at one 100-order batch per call (see
	 * the limit/posts_per_page below). Returns true when the queue is
	 * exhausted (fewer than 100 matches found, so nothing was left behind),
	 * false when a full batch was processed and more matching orders may
	 * still remain. The caller must not mark the repair done on a false
	 * return; a repeated call is safe because this method's own writes
	 * (deleting _bros_octopus_free_support_code) remove already-repaired orders
	 * from the next pass's meta_query.
	 */
	private static function repair_stale_manually_skipped_delivery_states() {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return true;
		}

		$delivery_codes = array(
			SupportCode::B2C_EMAIL_INVALID,
			SupportCode::B2C_EMAIL_FAILED,
			SupportCode::B2C_EMAIL_UNCERTAIN,
			SupportCode::DELIVERY_SEQUENCE_BLOCKED,
			SupportCode::B2C_DELIVERY_BLOCKED,
			SupportCode::DELIVERY_RETRY_SCHEDULING_FAILED,
			SupportCode::DELIVERY_RETRY_EXHAUSTED,
		);

		$meta_query = array(
			'relation' => 'AND',
			array( 'key' => '_bros_octopus_free_b2c_email_status', 'value' => 'MANUALLY_SKIPPED', 'compare' => '=' ),
			array( 'key' => '_bros_octopus_free_support_code', 'value' => $delivery_codes, 'compare' => 'IN' ),
		);

		$orders = array();
		if ( self::hpos_storage_active() && function_exists( 'wc_get_orders' ) ) {
			$found = wc_get_orders(
				array(
					'limit'      => 100,
					'return'     => 'objects',
					'orderby'    => 'ID',
					'order'      => 'ASC',
					'meta_query' => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one-time narrowly-scoped upgrade repair.
				)
			);
			$orders = is_array( $found ) ? $found : array();
		} elseif ( function_exists( 'get_posts' ) ) {
			$ids = get_posts(
				array(
					'post_type'      => 'shop_order',
					'post_status'    => 'any',
					'posts_per_page' => 100,
					'fields'         => 'ids',
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'meta_query'     => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one-time narrowly-scoped upgrade repair.
				)
			);
			if ( is_array( $ids ) ) {
				foreach ( $ids as $id ) {
					$order = wc_get_order( absint( $id ) );
					if ( $order ) {
						$orders[] = $order;
					}
				}
			}
		}

		foreach ( $orders as $order ) {
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
				continue;
			}

			$order->update_meta_data( '_bros_octopus_free_b2c_delivery_required', 'no' );
			$order->delete_meta_data( '_bros_octopus_free_support_code' );
			$order->delete_meta_data( '_bros_octopus_free_b2c_sequence_blocking_order' );
			$order->delete_meta_data( '_bros_octopus_free_b2c_sequence_blocking_doc' );
			$order->delete_meta_data( '_bros_octopus_free_b2c_sequence_wait_count' );
			$order->delete_meta_data( '_bros_octopus_free_b2c_sequence_recovered_from_order' );
			$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Local invoice delivery manually skipped. Later invoices in this route are no longer blocked by it.', 'bros-webshop-connector-for-octopus' ) );
			if ( 'DOORGEBOEKT' === strtoupper( (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true ) ) ) {
				$order->update_meta_data( '_bros_octopus_free_status', 'BOOKED' );
			}
			$order->save();
		}

		return count( $orders ) < 100;
	}

	private static function resume_resolved_delivery_waiters() {
		if ( ! function_exists( 'wc_get_order' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$meta_query = array(
			'relation' => 'AND',
			array( 'key' => '_bros_octopus_free_b2c_email_status', 'value' => 'WAITING_SEQUENCE', 'compare' => '=' ),
			array( 'key' => '_bros_octopus_free_b2c_sequence_blocking_order', 'compare' => 'EXISTS' ),
		);

		$candidates = array();
		if ( self::hpos_storage_active() && function_exists( 'wc_get_orders' ) ) {
			$orders = wc_get_orders(
				array(
					'limit'      => 100,
					'return'     => 'objects',
					'orderby'    => 'meta_value_num',
					'meta_key'   => '_bros_octopus_free_invoice_document_nr', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time narrowly-scoped upgrade repair.
					'order'      => 'ASC',
					'meta_query' => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one-time narrowly-scoped upgrade repair.
				)
			);
			$candidates = is_array( $orders ) ? $orders : array();
		} elseif ( function_exists( 'get_posts' ) ) {
			$ids = get_posts(
				array(
					'post_type'      => 'shop_order',
					'post_status'    => 'any',
					'posts_per_page' => 100,
					'fields'         => 'ids',
					'orderby'        => 'meta_value_num',
					'meta_key'       => '_bros_octopus_free_invoice_document_nr', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time narrowly-scoped upgrade repair.
					'order'          => 'ASC',
					'meta_query'     => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one-time narrowly-scoped upgrade repair.
				)
			);
			if ( is_array( $ids ) ) {
				foreach ( $ids as $id ) {
					$order = wc_get_order( absint( $id ) );
					if ( $order ) {
						$candidates[] = $order;
					}
				}
			}
		}

		$scheduled_blockers = array();
		foreach ( $candidates as $candidate ) {
			if ( ! is_object( $candidate ) || ! method_exists( $candidate, 'get_meta' ) || ! method_exists( $candidate, 'get_id' ) ) {
				continue;
			}

			$blocking_order_id = absint( $candidate->get_meta( '_bros_octopus_free_b2c_sequence_blocking_order', true ) );
			if ( $blocking_order_id <= 0 || isset( $scheduled_blockers[ $blocking_order_id ] ) ) {
				continue;
			}

			$blocking_order = wc_get_order( $blocking_order_id );
			if ( ! self::delivery_predecessor_resolved_for_migration( $blocking_order ) ) {
				continue;
			}

			$order_id = absint( $candidate->get_id() );
			if ( $order_id <= 0 ) {
				continue;
			}

			$candidate->update_meta_data( '_bros_octopus_free_b2c_sequence_wait_count', 0 );
			$candidate->save();

			$has_pending = function_exists( 'as_has_scheduled_action' )
				? as_has_scheduled_action( 'bros_octopus_free_process_paid_order', array( $order_id ), 'bros-octopus-free' )
				: false;
			if ( ! $has_pending ) {
				as_schedule_single_action( time() + 10, 'bros_octopus_free_process_paid_order', array( $order_id ), 'bros-octopus-free', true );
			}
			$scheduled_blockers[ $blocking_order_id ] = true;
		}
	}

	private static function delivery_predecessor_resolved_for_migration( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return false;
		}
		if ( 'yes' !== (string) $order->get_meta( '_bros_octopus_free_b2c_delivery_required', true ) ) {
			return true;
		}
		$status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_b2c_email_status', true ) );
		return in_array( $status, array( 'SENT', 'MANUALLY_SKIPPED' ), true );
	}

	private static function hpos_storage_active() {
		if (
			class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' )
		) {
			return (bool) \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		}
		return false;
	}

	/**
	 * 1.0.19-test corrects the EU-B2C default introduced during the OSS tests.
	 *
	 * Earlier test builds may have persisted "oss_destination" while the UI was
	 * being exercised. The agreed product default is the Belgian regime. Reset
	 * only this one preference in both the active installation state and saved
	 * dossier profiles; every other connection, mapping, licence and runtime
	 * setting is preserved unchanged.
	 */
	private static function reset_eu_b2c_mode_to_belgian_default() {
		InstallationState::seed();

		$state = get_option( InstallationState::OPTION_NAME, array() );
		if ( is_array( $state ) ) {
			if ( ! isset( $state['meta'] ) || ! is_array( $state['meta'] ) ) {
				$state['meta'] = array();
			}
			$state['meta']['nl_b2c_mode'] = 'be_threshold';
			$state['meta']['eu_b2c_account_rules'] = array();
			$state['meta']['eu_b2c_default_reset_version'] = '1.0.19-test';
			$state['updated_at'] = current_time( 'mysql', true );
			update_option( InstallationState::OPTION_NAME, $state, false );
		}

		$profiles = get_option( DossierProfileStore::OPTION_NAME, array() );
		if ( is_array( $profiles ) ) {
			$changed = false;
			foreach ( $profiles as $key => $profile ) {
				if ( ! is_array( $profile ) ) {
					continue;
				}
				if ( ! isset( $profile['nl_b2c_mode'] ) || 'be_threshold' !== (string) $profile['nl_b2c_mode'] || ! empty( $profile['eu_b2c_account_rules'] ) ) {
					$profiles[ $key ]['nl_b2c_mode'] = 'be_threshold';
					$profiles[ $key ]['eu_b2c_account_rules'] = array();
					$profiles[ $key ]['updated_at'] = current_time( 'mysql', true );
					$changed = true;
				}
			}
			if ( $changed ) {
				update_option( DossierProfileStore::OPTION_NAME, $profiles, false );
			}
		}
	}

	/**
	 * Kept public for backwards compatibility with earlier internal calls.
	 */
	public static function migrate() {
		self::maybe_migrate();
	}

	private static function migrate_schema() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table           = $wpdb->prefix . 'bros_octopus_free_log';
		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			level varchar(20) NOT NULL,
			message varchar(255) NOT NULL,
			context longtext NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY level (level)
		) {$charset_collate};";

		dbDelta( $sql );
		update_option( self::SCHEMA_OPTION_NAME, self::SCHEMA_VERSION, false );
	}

	private static function migrate_data( $current ) {
		$migrations = array(
			'0.5.20' => array( __CLASS__, 'migrate_to_0520' ),
			'0.5.21' => array( __CLASS__, 'migrate_to_0521' ),
			'0.5.22' => array( __CLASS__, 'migrate_to_0522' ),
			'0.5.23' => array( __CLASS__, 'migrate_to_0523' ),
			'0.5.24' => array( __CLASS__, 'migrate_to_0524' ),
			'0.5.25' => array( __CLASS__, 'migrate_to_0525' ),
			'0.5.26' => array( __CLASS__, 'migrate_to_0526' ),
			'0.5.27' => array( __CLASS__, 'migrate_to_0527' ),
			'0.5.28' => array( __CLASS__, 'migrate_to_0528' ),
			'0.5.29' => array( __CLASS__, 'migrate_to_0529' ),
			'0.5.30' => array( __CLASS__, 'migrate_to_0530' ),
			'0.5.31' => array( __CLASS__, 'migrate_to_0531' ),
			'0.5.32' => array( __CLASS__, 'migrate_to_0532' ),
			'0.5.33' => array( __CLASS__, 'migrate_to_0533' ),
			'0.5.34' => array( __CLASS__, 'migrate_to_0534' ),
			'0.5.36' => array( __CLASS__, 'migrate_to_0536' ),
			'0.5.37' => array( __CLASS__, 'migrate_to_0537' ),
			'0.5.38' => array( __CLASS__, 'migrate_to_0538' ),
			'0.5.39' => array( __CLASS__, 'migrate_to_0539' ),
			'0.5.45' => array( __CLASS__, 'migrate_to_0545' ),
			'0.6.0'  => array( __CLASS__, 'migrate_to_0600' ),
			'0.6.1'  => array( __CLASS__, 'migrate_to_0610' ),
			'0.6.2'  => array( __CLASS__, 'migrate_to_0620' ),
			'0.6.3'  => array( __CLASS__, 'migrate_to_0630' ),
			'0.6.4'  => array( __CLASS__, 'migrate_to_0640' ),
			'0.6.5'  => array( __CLASS__, 'migrate_to_0650' ),
			'0.6.6'  => array( __CLASS__, 'migrate_to_0660' ),
			'0.6.7'  => array( __CLASS__, 'migrate_to_0670' ),
			'0.6.8'  => array( __CLASS__, 'migrate_to_0680' ),
			'0.7.24'    => array( __CLASS__, 'migrate_to_0724' ),
			'1.0.0-rc1' => array( __CLASS__, 'migrate_to_1000_rc1' ),
		);

		foreach ( $migrations as $target_version => $callback ) {
			if ( ! version_compare( $current, $target_version, '<' ) ) {
				continue;
			}

			$result = call_user_func( $callback );
			if ( false === $result ) {
				return false;
			}

			update_option( self::DATA_OPTION_NAME, $target_version, false );
			$current = $target_version;
		}

		return true;
	}

	/**
	 * v0.5.20 establishes the sequential migration baseline without resetting
	 * existing Octopus selections, OAuth tokens, mappings or wizard progress.
	 */
	public static function migrate_to_0520() {
		InstallationState::seed();
		Settings::seed();

		$state = get_option( InstallationState::OPTION_NAME, array() );
		if ( ! is_array( $state ) ) {
			$state = InstallationState::defaults();
		}

		$normalised = wp_parse_args( $state, InstallationState::defaults() );
		if ( ! is_array( $normalised['completed_steps'] ) ) {
			$normalised['completed_steps'] = array();
		}
		if ( ! is_array( $normalised['meta'] ) ) {
			$normalised['meta'] = array();
		}

		if ( $normalised !== $state ) {
			update_option( InstallationState::OPTION_NAME, $normalised, false );
		}

		return true;
	}

	/**
	 * v0.5.21 is a customer-facing UX refinement. It intentionally preserves
	 * all existing OAuth tokens, dossier choices, bookyear/journal selections,
	 * mappings and completed wizard state. Keeping an explicit ordered step
	 * means customers may skip 0.5.20 and still migrate through both releases.
	 */
	public static function migrate_to_0521() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}

	/**
	 * v0.5.22 is a presentation-only refinement. Keep the migration explicit so
	 * installations that skip one or more releases still advance in order, while
	 * preserving OAuth tokens, dossier choices, accounting mappings and progress.
	 */
	public static function migrate_to_0522() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}

	/**
	 * v0.5.23 refines post-install navigation only. No persisted customer data
	 * changes: preserve OAuth tokens, dossier, bookyear, journal, mappings and
	 * completed wizard state while advancing skipped installations in order.
	 */
	public static function migrate_to_0523() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}

	/**
	 * v0.5.24 introduces the canonical Octopus sales-VAT matrix. Existing
	 * customer mappings remain untouched. When the current Octopus source cache
	 * is available, derive a fresh read-only matrix status so an update can use
	 * the new fiscal reference immediately without forcing a reconnect.
	 */
	public static function migrate_to_0524() {
		InstallationState::seed();
		Settings::seed();

		$state = get_option( InstallationState::OPTION_NAME, array() );
		if ( ! is_array( $state ) ) {
			return true;
		}
		$meta = isset( $state['meta'] ) && is_array( $state['meta'] ) ? $state['meta'] : array();
		$vat_codes = isset( $meta['octopus_vat_codes'] ) && is_array( $meta['octopus_vat_codes'] ) ? $meta['octopus_vat_codes'] : array();
		$accounts = isset( $meta['octopus_accounts'] ) && is_array( $meta['octopus_accounts'] ) ? $meta['octopus_accounts'] : array();
		if ( ! empty( $vat_codes ) && ! empty( $accounts ) ) {
			$state['meta']['sales_vat_matrix_status'] = SalesVatMatrix::inspect( $vat_codes, $accounts );
			update_option( InstallationState::OPTION_NAME, $state, false );
		}
		return true;
	}

	/**
	 * v0.5.25 separates optional EU sales-account overrides from non-EU export
	 * overrides and adds an explicit fail-closed non-EU runtime guard. Existing
	 * mappings and connection data remain untouched. Older installations simply
	 * receive an empty non-EU override list until the customer chooses one.
	 */
	public static function migrate_to_0525() {
		InstallationState::seed();
		Settings::seed();

		$state = get_option( InstallationState::OPTION_NAME, array() );
		if ( ! is_array( $state ) ) {
			return true;
		}
		if ( ! isset( $state['meta'] ) || ! is_array( $state['meta'] ) ) {
			$state['meta'] = array();
		}
		if ( ! isset( $state['meta']['non_eu_export_account_rules'] ) || ! is_array( $state['meta']['non_eu_export_account_rules'] ) ) {
			$state['meta']['non_eu_export_account_rules'] = array();
			update_option( InstallationState::OPTION_NAME, $state, false );
		}
		return true;
	}

	/**
	 * v0.5.26 adds buffered/serial processing metadata, a default-off Octopus
	 * send/Peppol test switch and delivery-state tracking. Existing connection,
	 * mapping and wizard data remain untouched.
	 */
	public static function migrate_to_0526() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}


	/**
	 * v0.5.27 repairs legacy admin routing only. No customer data changes:
	 * preserve OAuth tokens, dossier, bookyear, journal, VAT mappings, queue
	 * metadata, order references and wizard progress.
	 */
	public static function migrate_to_0527() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}


	/**
	 * v0.5.28 releases the already-confirmed EX/+47 Belgian export route for
	 * zero-tax PHYSICAL non-EU B2C orders as well as B2B orders. No persisted
	 * customer choices change; foreign VAT/import handling remains outside this
	 * no-op migration and is guarded at runtime by the WooCommerce tax total.
	 */
	public static function migrate_to_0528() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}


	/**
	 * v0.5.29 adds no new customer setting. After a confirmed invoice
	 * book-through the existing official Octopus PDF is automatically linked to
	 * that same accounting booking through the documented DMS endpoint. Existing
	 * connection, mappings, invoice references and queue state are preserved.
	 */
	public static function migrate_to_0529() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}


	/**
	 * v0.5.30 switches new invoice book-throughs to Octopus' native
	 * attachUbl=true path. No existing booking is modified automatically; the
	 * REST PDF attachment endpoint remains available only through the explicit
	 * DMS backfill order action. Existing customer choices and queue state stay
	 * untouched.
	 */
	public static function migrate_to_0530() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}

	/**
	 * v0.5.31 releases the guarded WooCommerce-refund -> Octopus-credit-note
	 * test flow. It introduces no new customer setting and never rewrites an
	 * existing invoice/order. Existing refunds are processed only after an
	 * explicit WooCommerce refund event or manual recovery action.
	 */
	public static function migrate_to_0531() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}

	/**
	 * v0.5.32 makes the paid-order queue dossier-switch resilient. No existing
	 * invoice, refund, mapping or dossier profile is rewritten. Paid orders that
	 * were missed while the selected Octopus dossier was temporarily unavailable
	 * are recovered idempotently after the saved dossier profile is ready again.
	 */
	public static function migrate_to_0532() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}

	/**
	 * v0.5.33 makes per-dossier runtime preferences authoritative during a
	 * switch and changes target binding from eager to stable/confirmed. Existing
	 * waiting orders are not rewritten here; the normal recovery scan re-enters
	 * them and the processor safely upgrades legacy v0.5.32 provisional bindings
	 * only when no Octopus write footprint exists.
	 */
	public static function migrate_to_0533() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}


	/**
	 * v0.5.34 introduces a proof marker for stable order -> dossier bindings and
	 * repairs the specific legacy WAITING_CONFIGURATION deadlock in the normal
	 * recovery path. No accounting document, relation, refund or mapping is
	 * migrated here; only orders with zero Octopus write footprint can be rebound
	 * by the runtime recovery logic.
	 */
	public static function migrate_to_0534() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}


	/**
	 * v0.5.36 adds read-only runtime readiness diagnostics and makes the
	 * difference between completed configuration and enabled controlled writes
	 * visible in the dashboard/order status UI. No accounting data, dossier
	 * profile, retry state or write authorization is changed by this migration.
	 */
	public static function migrate_to_0536() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}


	/**
	 * v0.5.37 hardens customer classification and relation reuse. No existing
	 * Octopus relation, invoice, mapping, order identity or dossier profile is
	 * modified by migration; the stricter checks apply only on future processing.
	 */
	public static function migrate_to_0537() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}


	/**
	 * v0.5.38 makes structured outbound naming the recommended default without
	 * overriding an administrator who explicitly saved an earlier preference.
	 * Existing invoice/order references are never rewritten.
	 */
	public static function migrate_to_0538() {
		InstallationState::seed();
		Settings::seed();

		$state = get_option( InstallationState::OPTION_NAME, array() );
		$state = is_array( $state ) ? wp_parse_args( $state, InstallationState::defaults() ) : InstallationState::defaults();
		$meta  = isset( $state['meta'] ) && is_array( $state['meta'] ) ? $state['meta'] : array();
		if ( empty( $meta['bros_document_naming_pattern'] ) ) {
			$meta['bros_document_naming_enabled']  = true;
			$meta['bros_document_naming_pattern']  = 'date_party_documenttype_number_amount';
			$meta['bros_document_naming_saved_at'] = current_time( 'mysql', true );
			$meta['bros_document_naming_valid']    = true;
			$state['meta'] = $meta;
			$state['updated_at'] = current_time( 'mysql', true );
			update_option( InstallationState::OPTION_NAME, $state, false );
		}

		$profiles = get_option( 'bros_octopus_free_dossier_profiles', array() );
		if ( is_array( $profiles ) ) {
			$changed = false;
			foreach ( $profiles as $key => $profile ) {
				if ( ! is_array( $profile ) || ! empty( $profile['document_pattern'] ) ) {
					continue;
				}
				$profiles[ $key ]['document_naming']  = true;
				$profiles[ $key ]['document_pattern'] = 'date_party_documenttype_number_amount';
				$profiles[ $key ]['updated_at']       = current_time( 'mysql', true );
				$changed = true;
			}
			if ( $changed ) {
				update_option( 'bros_octopus_free_dossier_profiles', $profiles, false );
			}
		}

		return true;
	}


	/**
	 * v0.5.39 clarifies the structured naming setup for non-technical users.
	 * Structured naming remains enabled by default; an administrator who
	 * deliberately opted out is not silently overridden during an update.
	 */
	public static function migrate_to_0539() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}


	/** v0.5.45 adds persistent batch queue/call-usage options lazily. */
	public static function migrate_to_0545() {
		// Options are created on first use; no customer configuration is reset.
		return true;
	}

	/**
	 * v0.6.0 is a commercial-polish migration. Existing connections, mappings,
	 * queue rows and runtime permissions remain untouched. The new journal-safety
	 * confirmations are intentionally left unknown on upgrades and are presented
	 * as a one-time dashboard check instead of silently assuming correctness.
	 */
	public static function migrate_to_0600() {
		InstallationState::seed();
		Settings::seed();
		return true;
	}


	/**
	 * v0.6.1 adds an optional separate Octopus sales journal for credit notes.
	 * Existing installations keep their current behaviour by defaulting the
	 * credit-note route to the already selected sales-invoice journal.
	 */
	public static function migrate_to_0610() {
		InstallationState::seed();
		$state = new InstallationState();
		$data  = $state->get();
		$meta  = isset( $data['meta'] ) && is_array( $data['meta'] ) ? $data['meta'] : array();
		$sales_key  = isset( $meta['octopus_selected_journal_key'] ) ? strtoupper( sanitize_text_field( (string) $meta['octopus_selected_journal_key'] ) ) : '';
		$sales_name = isset( $meta['octopus_selected_journal_name'] ) ? sanitize_text_field( (string) $meta['octopus_selected_journal_name'] ) : '';
		if ( empty( $meta['octopus_selected_credit_journal_key'] ) && '' !== $sales_key ) {
			$state->set_meta( 'octopus_selected_credit_journal_key', $sales_key );
			$state->set_meta( 'octopus_selected_credit_journal_name', $sales_name );
			$state->set_meta( 'octopus_credit_journal_same_as_sales', true );
		}
		return true;
	}


	/**
	 * v0.6.2 reorganises the customer UI. Existing connection, dossier,
	 * bookyear, journal and VAT mappings are preserved. For completed
	 * installations the guided wizard starts at Welcome when it is opened
	 * again, so a post-update review never drops the customer in the middle.
	 */
	public static function migrate_to_0620() {
		InstallationState::seed();
		Settings::seed();
		$state = new InstallationState();
		$data  = $state->get();
		$meta  = isset( $data['meta'] ) && is_array( $data['meta'] ) ? $data['meta'] : array();
		if ( ! empty( $meta['installation_finished_at'] ) ) {
			$state->set_current_step( 'welcome' );
		}
		$state->set_meta( 'last_update_version', '0.6.2' );
		$state->set_meta( 'last_update_at', current_time( 'mysql', true ) );
		return true;
	}


	/**
	 * v0.6.3 is a targeted persistence fix for Step 4. Journal selections are
	 * now saved before the one-time safety confirmations are used as a
	 * navigation gate. No existing dossier, OAuth, mapping, queue or runtime
	 * data is reset by this migration.
	 */
	public static function migrate_to_0630() {
		InstallationState::seed();
		Settings::seed();
		$state = new InstallationState();
		$state->set_meta( 'last_update_version', '0.6.3' );
		$state->set_meta( 'last_update_at', current_time( 'mysql', true ) );
		return true;
	}


	/**
	 * v0.6.4 simplifies navigation: Start is always the six-step guided flow
	 * beginning at Welcome; Instellingen remains the permanent configuration
	 * page. This migration changes no accounting, OAuth, dossier, journal,
	 * mapping, queue or runtime data.
	 */
	public static function migrate_to_0640() {
		InstallationState::seed();
		Settings::seed();
		$state = new InstallationState();
		$state->set_meta( 'last_update_version', '0.6.4' );
		$state->set_meta( 'last_update_at', current_time( 'mysql', true ) );
		return true;
	}


	/**
	 * v0.6.5 refines only customer-facing wizard communication and navigation.
	 * Existing OAuth, dossier, bookyear, journal, mapping, queue and runtime data
	 * are deliberately preserved.
	 */
	public static function migrate_to_0650() {
		InstallationState::seed();
		Settings::seed();
		$state = new InstallationState();
		$state->set_meta( 'last_update_version', '0.6.5' );
		$state->set_meta( 'last_update_at', current_time( 'mysql', true ) );
		return true;
	}


	/**
	 * v0.6.6 is a final LESS IS MORE polish pass. It preserves all customer
	 * connection, dossier, bookyear, journal, mapping, queue and runtime data.
	 * On update only the wizard navigation position is reset to Welcome, so the
	 * first click on Start can never reopen an old remembered step.
	 */
	public static function migrate_to_0660() {
		InstallationState::seed();
		Settings::seed();
		$state = new InstallationState();
		$state->set_current_step( 'welcome' );
		$state->set_meta( 'last_update_version', '0.6.6' );
		$state->set_meta( 'last_update_at', current_time( 'mysql', true ) );
		return true;
	}



	/**
	 * v0.6.7 further simplifies first-install onboarding and keeps the
	 * operational/bookkeeping engine untouched. Existing customer settings,
	 * OAuth/dossier data, journals, mappings, queue and runtime data are kept.
	 * The wizard position is reset to Welcome after update for deterministic
	 * Start behaviour.
	 */
	public static function migrate_to_0670() {
		InstallationState::seed();
		Settings::seed();
		$state = new InstallationState();
		$state->set_current_step( 'welcome' );
		$state->set_meta( 'last_update_version', '0.6.7' );
		$state->set_meta( 'last_update_at', current_time( 'mysql', true ) );
		return true;
	}


	/**
	 * v0.6.8 security hardening. Existing OAuth tokens, selected dossier,
	 * bookyear, journals, accounting mappings, queue and authorised runtime
	 * profile are deliberately preserved. Legacy direct-login display values are
	 * cleared because the production runtime now uses the central OAuth route only.
	 */
	public static function migrate_to_0680() {
		InstallationState::seed();
		Settings::seed();

		$settings = new Settings();
		$settings->set( 'octopus_username', '' );
		$settings->set( 'octopus_house_id', '' );
		$settings->set( 'test_vies_mode', 'live' );

		$state = new InstallationState();
		$state->set_current_step( 'welcome' );
		$state->set_meta( 'last_update_version', '0.6.8' );
		$state->set_meta( 'last_update_at', current_time( 'mysql', true ) );
		return true;
	}


	/**
	 * v0.7.24 repairs the legacy update path from the production-oriented
	 * v0.5.4 line and from any intermediate build that still has useful B.R.O.S.
	 * configuration but no current wizard flow marker.
	 *
	 * The migration is deliberately additive and fail-safe:
	 * - existing InstallationState values always win;
	 * - OAuth/licence options, order metadata, queue data and logs are untouched;
	 * - a dossier profile is used only to backfill fields that are currently
	 *   missing;
	 * - when more than one profile is available we never guess which dossier is
	 *   active, unless the already-saved runtime dossier identifies it exactly;
	 * - no Octopus network call and no accounting write is performed here.
	 */
	public static function migrate_to_0724() {
		InstallationState::seed();
		Settings::seed();

		$raw_state = get_option( InstallationState::OPTION_NAME, array() );
		$state = is_array( $raw_state )
			? wp_parse_args( $raw_state, InstallationState::defaults() )
			: InstallationState::defaults();

		if ( ! is_array( $state['completed_steps'] ) ) {
			$state['completed_steps'] = array();
		}
		if ( ! is_array( $state['meta'] ) ) {
			$state['meta'] = array();
		}
		$meta = $state['meta'];

		/*
		 * Never reset an older wizard merely because its flow marker is absent
		 * or older. v0.7.24 normalises the marker in place; all actual customer
		 * selections remain untouched.
		 */
		$previous_flow = isset( $meta['flow_version'] )
			? sanitize_text_field( (string) $meta['flow_version'] )
			: '';
		$meta['flow_version'] = '0.2.4';

		$selected_dossier_id = isset( $meta['octopus_selected_dossier_id'] )
			? absint( $meta['octopus_selected_dossier_id'] )
			: 0;

		$profiles = get_option( DossierProfileStore::OPTION_NAME, array() );
		$profiles = is_array( $profiles ) ? $profiles : array();

		/*
		 * Prefer the dossier that was already armed for order processing. This
		 * is a durable legacy signal and avoids choosing a random profile.
		 */
		$settings = new Settings();
		$armed_dossier_id = absint( $settings->get( 'test_write_dossier_id', 0 ) );

		$candidate = array();
		if ( $selected_dossier_id > 0 && isset( $profiles[ (string) $selected_dossier_id ] ) && is_array( $profiles[ (string) $selected_dossier_id ] ) ) {
			$candidate = $profiles[ (string) $selected_dossier_id ];
		} elseif ( $armed_dossier_id > 0 && isset( $profiles[ (string) $armed_dossier_id ] ) && is_array( $profiles[ (string) $armed_dossier_id ] ) ) {
			$selected_dossier_id = $armed_dossier_id;
			$candidate = $profiles[ (string) $armed_dossier_id ];
		} else {
			$usable_profiles = array();
			foreach ( $profiles as $profile_key => $profile ) {
				if ( ! is_array( $profile ) ) {
					continue;
				}
				$profile_dossier_id = isset( $profile['dossier_id'] ) ? absint( $profile['dossier_id'] ) : absint( $profile_key );
				$has_configuration = $profile_dossier_id > 0 && (
					! empty( $profile['bookyear_id'] )
					|| ! empty( $profile['journal_key'] )
					|| ! empty( $profile['accounting_mapping'] )
					|| ! empty( $profile['test_runtime'] )
				);
				if ( $has_configuration ) {
					$profile['dossier_id'] = $profile_dossier_id;
					$usable_profiles[] = $profile;
				}
			}
			if ( 1 === count( $usable_profiles ) ) {
				$candidate = $usable_profiles[0];
				$selected_dossier_id = absint( $candidate['dossier_id'] );
			}
		}

		/*
		 * Last-resort legacy signal: an armed dossier may exist even when an old
		 * build predates the profile store. Restore only the dossier id; every
		 * accounting choice must then be reconfirmed normally.
		 */
		if ( $selected_dossier_id <= 0 && $armed_dossier_id > 0 ) {
			$selected_dossier_id = $armed_dossier_id;
		}

		if ( $selected_dossier_id > 0 && empty( $meta['octopus_selected_dossier_id'] ) ) {
			$meta['octopus_selected_dossier_id'] = $selected_dossier_id;
		}

		if ( ! empty( $candidate ) ) {
			$backfill = array(
				'octopus_selected_dossier_label'          => 'dossier_label',
				'octopus_selected_bookyear_id'            => 'bookyear_id',
				'octopus_selected_bookyear_label'         => 'bookyear_label',
				'octopus_selected_journal_key'            => 'journal_key',
				'octopus_selected_journal_name'           => 'journal_name',
				'octopus_selected_journal_insertion_type' => 'journal_insertion_type',
				'octopus_selected_journal_currency'       => 'journal_currency',
				'octopus_selected_credit_journal_key'     => 'credit_journal_key',
				'octopus_selected_credit_journal_name'    => 'credit_journal_name',
				'octopus_unit_price_4dp_confirmed'        => 'unit_price_4dp_confirmed',
				'octopus_batch_journal_scope_confirmed'   => 'batch_journal_scope_confirmed',
				'accounting_mapping'                      => 'accounting_mapping',
				'accounting_mapping_confirmed_at'         => 'mapping_confirmed_at',
				'eu_b2c_account_rules'                    => 'eu_b2c_account_rules',
				'eu_b2c_oss_rules'                        => 'eu_b2c_oss_rules',
				'non_eu_export_account_rules'             => 'non_eu_export_account_rules',
				'nl_b2c_mode'                             => 'nl_b2c_mode',
				'nl_b2b_service_vat_code'                 => 'nl_b2b_service_vat_code',
			);

			foreach ( $backfill as $meta_key => $profile_key ) {
				$existing = isset( $meta[ $meta_key ] ) ? $meta[ $meta_key ] : null;
				$missing  = null === $existing || '' === $existing || 0 === $existing || array() === $existing;
				if ( $missing && array_key_exists( $profile_key, $candidate ) ) {
					$value = $candidate[ $profile_key ];
					if ( null !== $value && '' !== $value && array() !== $value ) {
						$meta[ $meta_key ] = $value;
					}
				}
			}

			if ( ! array_key_exists( 'octopus_credit_journal_same_as_sales', $meta ) && array_key_exists( 'credit_journal_same_as_sales', $candidate ) ) {
				$meta['octopus_credit_journal_same_as_sales'] = ! empty( $candidate['credit_journal_same_as_sales'] );
			}

			if ( empty( $meta['bros_document_naming_saved_at'] ) && ! empty( $candidate['document_pattern'] ) ) {
				$meta['bros_document_naming_enabled'] = ! empty( $candidate['document_naming'] );
				$meta['bros_document_naming_pattern'] = sanitize_text_field( (string) $candidate['document_pattern'] );
				$meta['bros_document_naming_saved_at'] = current_time( 'mysql', true );
				$meta['bros_document_naming_valid'] = true;
			}

			$meta['legacy_profile_restored_at'] = current_time( 'mysql', true );
		}

		$meta['legacy_update_preserved_at'] = current_time( 'mysql', true );
		$meta['legacy_update_flow_from'] = '' !== $previous_flow ? $previous_flow : 'missing';
		$meta['last_update_version'] = '0.7.24';
		$meta['last_update_at'] = current_time( 'mysql', true );

		$state['meta'] = $meta;
		$state['updated_at'] = current_time( 'mysql', true );
		update_option( InstallationState::OPTION_NAME, $state, false );

		return true;
	}


	/**
	 * 1.0.0-RC1 introduces the permanent commercial product identity only.
	 * No accounting configuration, OAuth token, licence, queue, order metadata
	 * or dossier profile is reset. The migration only normalises release metadata.
	 */
	public static function migrate_to_1000_rc1() {
		InstallationState::seed();
		Settings::seed();

		$raw_state = get_option( InstallationState::OPTION_NAME, array() );
		$state = is_array( $raw_state )
			? wp_parse_args( $raw_state, InstallationState::defaults() )
			: InstallationState::defaults();

		if ( ! is_array( $state['meta'] ) ) {
			$state['meta'] = array();
		}

		$state['meta']['last_update_version'] = '1.0.0-rc1';
		$state['meta']['last_update_at'] = current_time( 'mysql', true );
		$state['meta']['commercial_identity_migrated_at'] = current_time( 'mysql', true );
		$state['updated_at'] = current_time( 'mysql', true );
		update_option( InstallationState::OPTION_NAME, $state, false );

		return true;
	}

}
