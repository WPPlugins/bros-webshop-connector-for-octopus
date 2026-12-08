<?php

namespace Bros\OctopusWooFree\Domain\Documents;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Defines the structured outbound document filename convention used by the connector.
 *
 * This service only builds and validates filenames. It never changes the
 * official Octopus document number and performs no I/O.
 */
final class DocumentNamingPolicy {
	const PATTERN_KEY = 'date_party_documenttype_number_amount';

	/**
	 * Required semantic components of the structured document filename.
	 *
	 * @return array
	 */
	public function required_components() {
		return array(
			'date'            => __( 'Datum', 'bros-webshop-connector-for-octopus' ),
			'party'           => __( 'Partij', 'bros-webshop-connector-for-octopus' ),
			'document_type'   => __( 'Documenttype', 'bros-webshop-connector-for-octopus' ),
			'document_number' => __( 'Documentnummer / kenmerk', 'bros-webshop-connector-for-octopus' ),
			'amount'          => __( 'Bedrag', 'bros-webshop-connector-for-octopus' ),
		);
	}

	/**
	 * Human-readable format.
	 *
	 * @return string
	 */
	public function format_label() {
		return 'YYYY-MM-DD_Partij_Documenttype_Documentnummer_BedragValuta.pdf';
	}

	/**
	 * Safe, illustrative preview. This is not an Octopus invoice number.
	 *
	 * @return string
	 */
	public function preview() {
		return '2026-09-04_ACME-BV_FAC_V2-384_199.00EUR.pdf';
	}

	/**
	 * Build a safe filename once all real values are known.
	 *
	 * @param array $data date, party, document_type, document_number, amount.
	 * @return string
	 */
	public function build_filename( array $data ) {
		$date            = isset( $data['date'] ) ? $this->safe_component( $data['date'], true ) : '';
		$party           = isset( $data['party'] ) ? $this->safe_component( $data['party'] ) : '';
		$document_type   = isset( $data['document_type'] ) ? $this->safe_component( $data['document_type'] ) : '';
		$document_number = isset( $data['document_number'] ) ? $this->safe_component( $data['document_number'] ) : '';
		$amount          = isset( $data['amount'] ) ? $this->safe_component( $data['amount'], true ) : '';

		if ( '' === $date || '' === $party || '' === $document_type || '' === $document_number || '' === $amount ) {
			return '';
		}

		return implode( '_', array( $date, $party, $document_type, $document_number, $amount ) ) . '.pdf';
	}

	/**
	 * Validate that the fixed policy contains all required components.
	 *
	 * @return array
	 */
	public function validation_summary() {
		$components = $this->required_components();

		return array(
			'valid'      => 5 === count( $components ),
			'count'      => count( $components ),
			'required'   => 5,
			'components' => $components,
		);
	}

	private function safe_component( $value, $allow_comma = false ) {
		$value = sanitize_text_field( (string) $value );
		$value = remove_accents( $value );

		$allowed = $allow_comma ? '/[^A-Za-z0-9,.-]+/' : '/[^A-Za-z0-9.-]+/';
		$value   = preg_replace( $allowed, '-', $value );
		$value   = trim( (string) $value, '-._' );

		return substr( $value, 0, 80 );
	}
}
