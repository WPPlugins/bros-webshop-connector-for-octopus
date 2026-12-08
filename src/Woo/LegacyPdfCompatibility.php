<?php

namespace Bros\OctopusWooFree\Woo;

use Bros\OctopusWooFree\Domain\Runtime\RuntimeGate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prevents the existing WP Overnight invoice PDF from being attached to B2C
 * WooCommerce e-mails while B.R.O.S. Octopus B2C delivery is enabled.
 * The official Octopus PDF is then sent separately by B.R.O.S.
 */
final class LegacyPdfCompatibility {
	/** @var RuntimeGate */
	private $gate;

	public function __construct( RuntimeGate $gate ) {
		$this->gate = $gate;
	}

	public function register() {
		add_filter( 'wpo_wcpdf_custom_attachment_condition', array( $this, 'allow_attachment' ), 99, 4 );
		add_filter( 'wpo_wcpdf_custom_email_condition', array( $this, 'allow_legacy_attachment' ), 99, 3 );
		// Defensive fallback for modern/alternate WP Overnight attachment flows:
		// after all plugins have built the WooCommerce attachment list, remove
		// PDF files coming from the WP Overnight temp folder for B2C orders.
		add_filter( 'woocommerce_email_attachments', array( $this, 'strip_legacy_pdf_attachments' ), 9999, 4 );
		// Add the legally relevant reverse-charge notice to WP Overnight invoice PDFs.
		add_action( 'wpo_wcpdf_after_order_details', array( $this, 'render_reverse_charge_notice' ), 20, 2 );
	}

	public function allow_attachment( $allowed, $order, $email_id, $document_type ) {
		if ( 'invoice' !== (string) $document_type ) {
			return $allowed;
		}
		return $this->should_suppress( $order ) ? false : $allowed;
	}

	public function allow_legacy_attachment( $allowed, $order, $email_id ) {
		return $this->should_suppress( $order ) ? false : $allowed;
	}


	public function strip_legacy_pdf_attachments( $attachments, $email_id, $order, $email = null ) {
		if ( ! $this->should_suppress( $order ) || ! is_array( $attachments ) ) {
			return $attachments;
		}

		$filtered = array();
		foreach ( $attachments as $attachment ) {
			$path = wp_normalize_path( (string) $attachment );
			$is_pdf = 'pdf' === strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			$is_wpo = false !== strpos( strtolower( $path ), '/wpo_wcpdf/' )
				|| false !== strpos( strtolower( $path ), '/woocommerce-pdf-invoices-packing-slips/' );
			if ( $is_pdf && $is_wpo ) {
				continue;
			}
			$filtered[] = $attachment;
		}
		return $filtered;
	}


	public function render_reverse_charge_notice( $document_type, $order ) {
		if ( 'invoice' !== (string) $document_type || ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return;
		}

		$route = sanitize_key( (string) $order->get_meta( '_bros_vat_route', true ) );
		if ( 'nl_b2b_reverse_charge' !== $route ) {
			$route = sanitize_key( (string) $order->get_meta( '_bros_octopus_free_tax_route', true ) );
		}
		if ( 'nl_b2b_reverse_charge' !== $route ) {
			return;
		}

		echo '<div class="bros-reverse-charge-notice" style="margin-top:14px;padding:10px 12px;border:1px solid #222;font-size:10pt;line-height:1.4;">';
		echo '<strong>' . esc_html__( 'BTW verlegd / Reverse charge', 'bros-webshop-connector-for-octopus' ) . '</strong><br>';
		echo esc_html__( 'De btw is verschuldigd door de afnemer.', 'bros-webshop-connector-for-octopus' );
		echo '</div>';
	}

	private function should_suppress( $order ) {
		if ( ! $this->gate->can_send_b2c_pdf() || ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return false;
		}

		return '' === $this->vat_number( $order );
	}

	private function vat_number( $order ) {
		$keys = array(
			'_billing_eu_vat_number', 'billing_eu_vat_number',
			'_billing_vat_number', 'billing_vat_number', '_billing_vat', 'billing_vat',
			'_billing_btw_nummer', 'billing_btw_nummer', '_billing_tax_id', 'billing_tax_id',
			'vat_number', '_vat_number', 'billing_vat_id', '_billing_vat_id',
		);
		foreach ( $keys as $key ) {
			$value = strtoupper( preg_replace( '/[^A-Z0-9]/i', '', (string) $order->get_meta( $key, true ) ) );
			if ( '' !== $value ) {
				return $value;
			}
		}
		return '';
	}
}
