<?php

namespace Bros\OctopusWooFree\Admin;

use Bros\OctopusWooFree\Domain\Documents\PdfStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Authenticated download boundary for locally stored Octopus PDFs.
 * No invoice PDF is ever linked directly from public storage.
 */
final class SecurePdfController {
	/** @var PdfStorage */
	private $storage;

	public function __construct( PdfStorage $storage ) {
		$this->storage = $storage;
	}

	public function register() {
		add_action( 'admin_post_bros_octopus_free_download_pdf', array( $this, 'download' ) );
	}

	public static function url( $order_id, $kind = 'invoice' ) {
		$order_id = absint( $order_id );
		$kind     = in_array( $kind, array( 'invoice', 'credit' ), true ) ? $kind : 'invoice';
		if ( $order_id <= 0 ) {
			return '';
		}

		$url = add_query_arg(
			array(
				'action'   => 'bros_octopus_free_download_pdf',
				'order_id' => $order_id,
				'kind'     => $kind,
			),
			admin_url( 'admin-post.php' )
		);

		return wp_nonce_url( $url, self::nonce_action( $order_id, $kind ), 'bros_pdf_nonce' );
	}

	public function download() {
		if ( ! is_user_logged_in() || ! $this->can_view_order_pdfs() ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten om dit document te openen.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 403 ) );
		}

		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		$kind     = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : 'invoice';
		$kind     = in_array( $kind, array( 'invoice', 'credit' ), true ) ? $kind : 'invoice';

		if ( $order_id <= 0 ) {
			wp_die( esc_html__( 'Ongeldige bestelling.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 400 ) );
		}

		check_admin_referer( self::nonce_action( $order_id, $kind ), 'bros_pdf_nonce' );

		if ( ! function_exists( 'wc_get_order' ) ) {
			wp_die( esc_html__( 'WooCommerce is niet beschikbaar.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 503 ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_die( esc_html__( 'Bestelling niet gevonden.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 404 ) );
		}

		$document = 'credit' === $kind ? $this->credit_document( $order ) : $this->invoice_document( $order );
		if ( empty( $document['path'] ) || ! is_readable( $document['path'] ) ) {
			wp_die( esc_html__( 'Het PDF-document is niet beschikbaar.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 404 ) );
		}

		/*
		 * Just-in-time migration of an older document into the current encrypted
		 * storage (see PdfStorage::migrate_legacy_file()). Protected originals from
		 * 1.0.5 and earlier are kept; only a legacy v0.6.7 public upload is removed
		 * after the verified copy. If copying is not possible right now, a
		 * protected original is still served; a public one is refused.
		 */
		if ( ! $this->storage->is_private_path( $document['path'] ) ) {
			$migrated = $this->storage->migrate_legacy_file( $document['path'], $document['filename'] );
			if ( ! empty( $migrated['ok'] ) && ! empty( $migrated['path'] ) ) {
				$document['path']     = (string) $migrated['path'];
				$document['filename'] = (string) $migrated['filename'];
				$this->persist_migrated_document( $order, $kind, $document );
			} elseif ( '' === $this->storage->read( $document['path'] ) ) {
				wp_die( esc_html__( 'Dit oudere PDF-document kon niet veilig naar de private opslag worden verplaatst.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 503 ) );
			}
		}

		$binary = $this->storage->read( $document['path'] );
		if ( '' === $binary || 0 !== strncmp( (string) $binary, '%PDF-', 5 ) ) {
			wp_die( esc_html__( 'Het opgeslagen document kon niet veilig worden gelezen als PDF.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 500 ) );
		}

		$filename = sanitize_file_name( $document['filename'] );
		if ( '' === $filename ) {
			$filename = 'Octopus-document.pdf';
		}
		if ( '.pdf' !== strtolower( substr( $filename, -4 ) ) ) {
			$filename .= '.pdf';
		}

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $filename ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . strlen( $binary ) );
		echo $binary; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw PDF response after signature validation.
		exit;
	}

	private function invoice_document( $order ) {
		return array(
			'path'     => (string) $order->get_meta( '_bros_octopus_free_pdf_path', true ),
			'filename' => (string) $order->get_meta( '_bros_octopus_free_pdf_filename', true ),
		);
	}

	private function credit_document( $order ) {
		$path     = (string) $order->get_meta( '_bros_octopus_free_credit_note_pdf_path', true );
		$filename = (string) $order->get_meta( '_bros_octopus_free_credit_note_pdf_filename', true );
		$refund   = null;

		if ( '' === $path ) {
			$refund_id = absint( $order->get_meta( '_bros_octopus_free_last_refund_id', true ) );
			if ( $refund_id > 0 && function_exists( 'wc_get_order' ) ) {
				$refund = wc_get_order( $refund_id );
			}
			if ( $refund && is_a( $refund, 'WC_Order_Refund' ) ) {
				$path = (string) $refund->get_meta( '_bros_octopus_free_credit_pdf_path', true );
				if ( '' === $filename ) {
					$filename = (string) $refund->get_meta( '_bros_octopus_free_credit_pdf_filename', true );
				}
			}
		}

		return array(
			'path'      => $path,
			'filename'  => $filename,
			'refund_id' => $refund ? absint( $refund->get_id() ) : 0,
		);
	}

	private function persist_migrated_document( $order, $kind, array $document ) {
		if ( 'invoice' === $kind ) {
			$order->update_meta_data( '_bros_octopus_free_pdf_path', (string) $document['path'] );
			$order->update_meta_data( '_bros_octopus_free_pdf_filename', sanitize_file_name( (string) $document['filename'] ) );
			$order->delete_meta_data( '_bros_octopus_free_pdf_url' );
			$order->save();
			return;
		}

		$order->update_meta_data( '_bros_octopus_free_credit_note_pdf_path', (string) $document['path'] );
		$order->update_meta_data( '_bros_octopus_free_credit_note_pdf_filename', sanitize_file_name( (string) $document['filename'] ) );
		$order->delete_meta_data( '_bros_octopus_free_credit_note_pdf_url' );
		$order->save();

		$refund_id = isset( $document['refund_id'] ) ? absint( $document['refund_id'] ) : 0;
		if ( $refund_id > 0 && function_exists( 'wc_get_order' ) ) {
			$refund = wc_get_order( $refund_id );
			if ( $refund && is_a( $refund, 'WC_Order_Refund' ) ) {
				$refund->update_meta_data( '_bros_octopus_free_credit_pdf_path', (string) $document['path'] );
				$refund->update_meta_data( '_bros_octopus_free_credit_pdf_filename', sanitize_file_name( (string) $document['filename'] ) );
				$refund->delete_meta_data( '_bros_octopus_free_credit_pdf_url' );
				$refund->save();
			}
		}
	}

	private function can_view_order_pdfs() {
		return current_user_can( 'manage_bros_connector_free' ) || current_user_can( 'manage_woocommerce' );
	}

	private static function nonce_action( $order_id, $kind ) {
		return 'bros_octopus_free_download_pdf_' . absint( $order_id ) . '_' . sanitize_key( $kind );
	}
}
