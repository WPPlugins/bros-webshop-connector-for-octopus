<?php

namespace Bros\OctopusWooFree\Persistence;

use Bros\OctopusWooFree\Domain\Documents\PdfStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Background migration of older PDFs into the current encrypted storage.
 * - 0.6.8: legacy v0.6.7 public uploads (original removed after a verified copy).
 * - 1.0.6: protected files of 1.0.5 and earlier (private folder outside the
 *   webroot, earlier encrypted folder); the originals are always kept.
 * Works in small batches; see PdfStorage::migrate_legacy_file().
 */
final class PrivatePdfMigrator {
	const HOOK            = 'bros_octopus_free_migrate_legacy_pdfs';
	const VERSION_OPTION  = 'bros_octopus_free_private_pdf_migration_version';
	const PAGE_OPTION     = 'bros_octopus_free_private_pdf_migration_page';
	const TARGET_VERSION  = '1.0.6';
	const BATCH_SIZE      = 20;

	/** @var PdfStorage */
	private $storage;

	public function __construct( PdfStorage $storage ) {
		$this->storage = $storage;
	}

	public function register() {
		add_action( self::HOOK, array( $this, 'run_batch' ) );
		add_action( 'admin_init', array( $this, 'maybe_schedule' ) );
	}

	public function maybe_schedule() {
		if ( self::TARGET_VERSION === (string) get_option( self::VERSION_OPTION, '' ) ) {
			return;
		}
		if ( empty( $this->storage->security_status()['ok'] ) ) {
			return;
		}
		$this->schedule_next( 5 );
	}

	public function run_batch() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			$this->schedule_next( 300 );
			return;
		}

		$status = $this->storage->security_status();
		if ( empty( $status['ok'] ) ) {
			$this->schedule_next( 3600 );
			return;
		}

		$page = max( 1, absint( get_option( self::PAGE_OPTION, 1 ) ) );
		$args = array(
			'limit'      => self::BATCH_SIZE,
			'page'       => $page,
			'paginate'   => true,
			'return'     => 'objects',
			'orderby'    => 'ID',
			'order'      => 'ASC',
			'type'       => 'shop_order',
		);
		// 1.0.6: meta_query is only supported by the HPOS order store; the classic
		// (posts) store gets the equivalent meta_key/EXISTS WP_Query arguments.
		if ( $this->hpos_enabled() ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one-time controlled migration batch.
				array(
					'key'     => '_bros_octopus_free_pdf_path',
					'compare' => 'EXISTS',
				),
			);
		} else {
			$args['meta_key']     = '_bros_octopus_free_pdf_path'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time controlled migration batch.
			$args['meta_compare'] = 'EXISTS';
		}

		$result = wc_get_orders( $args );
		$orders = is_object( $result ) && isset( $result->orders ) && is_array( $result->orders ) ? $result->orders : array();
		$total_pages = is_object( $result ) && isset( $result->max_num_pages ) ? max( 1, absint( $result->max_num_pages ) ) : $page;

		if ( empty( $orders ) ) {
			update_option( self::VERSION_OPTION, self::TARGET_VERSION, false );
			delete_option( self::PAGE_OPTION );
			return;
		}

		foreach ( $orders as $order ) {
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
				continue;
			}
			$this->migrate_invoice( $order );
			$this->migrate_refunds( $order );
		}

		if ( $page >= $total_pages ) {
			update_option( self::VERSION_OPTION, self::TARGET_VERSION, false );
			delete_option( self::PAGE_OPTION );
			return;
		}

		update_option( self::PAGE_OPTION, $page + 1, false );
		$this->schedule_next( 5 );
	}

	private function migrate_invoice( $order ) {
		$path = (string) $order->get_meta( '_bros_octopus_free_pdf_path', true );
		if ( '' === $path ) {
			return;
		}
		if ( $this->storage->is_private_path( $path ) ) {
			if ( '' !== (string) $order->get_meta( '_bros_octopus_free_pdf_url', true ) ) {
				$order->delete_meta_data( '_bros_octopus_free_pdf_url' );
				$order->save();
			}
			return;
		}

		$filename = (string) $order->get_meta( '_bros_octopus_free_pdf_filename', true );
		$migrated = $this->storage->migrate_legacy_file( $path, $filename );
		if ( empty( $migrated['ok'] ) ) {
			return;
		}

		$order->update_meta_data( '_bros_octopus_free_pdf_path', (string) $migrated['path'] );
		$order->update_meta_data( '_bros_octopus_free_pdf_filename', sanitize_file_name( (string) $migrated['filename'] ) );
		$order->delete_meta_data( '_bros_octopus_free_pdf_url' );
		$order->save();
	}

	private function migrate_refunds( $order ) {
		if ( ! method_exists( $order, 'get_refunds' ) ) {
			return;
		}

		foreach ( $order->get_refunds() as $refund ) {
			if ( ! is_object( $refund ) || ! method_exists( $refund, 'get_meta' ) ) {
				continue;
			}
			$path = (string) $refund->get_meta( '_bros_octopus_free_credit_pdf_path', true );
			if ( '' === $path ) {
				continue;
			}

			if ( $this->storage->is_private_path( $path ) ) {
				$private_path = $path;
				$filename     = (string) $refund->get_meta( '_bros_octopus_free_credit_pdf_filename', true );
			} else {
				$filename = (string) $refund->get_meta( '_bros_octopus_free_credit_pdf_filename', true );
				$migrated = $this->storage->migrate_legacy_file( $path, $filename );
				if ( empty( $migrated['ok'] ) ) {
					continue;
				}
				$private_path = (string) $migrated['path'];
				$filename     = (string) $migrated['filename'];
				$refund->update_meta_data( '_bros_octopus_free_credit_pdf_path', $private_path );
				$refund->update_meta_data( '_bros_octopus_free_credit_pdf_filename', sanitize_file_name( $filename ) );
			}

			$refund->delete_meta_data( '_bros_octopus_free_credit_pdf_url' );
			$refund->save();

			$order->update_meta_data( '_bros_octopus_free_credit_note_pdf_path', $private_path );
			$order->update_meta_data( '_bros_octopus_free_credit_note_pdf_filename', sanitize_file_name( $filename ) );
			$order->delete_meta_data( '_bros_octopus_free_credit_note_pdf_url' );
			$order->save();
		}
	}

	private function hpos_enabled() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' )
			&& (bool) \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	private function schedule_next( $delay ) {
		$delay = max( 1, absint( $delay ) );
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_single_action' ) ) {
			if ( ! as_has_scheduled_action( self::HOOK, array(), 'bros-octopus-free' ) ) {
				as_schedule_single_action( time() + $delay, self::HOOK, array(), 'bros-octopus-free' );
			}
			return;
		}

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK );
		}
	}
}
