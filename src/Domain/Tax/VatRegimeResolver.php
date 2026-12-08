<?php

namespace Bros\OctopusWooFree\Domain\Tax;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Central customer/VAT-regime label engine.
 *
 * Phase 2A fiscal stripping: B.R.O.S. Free is Belgium-only, 21%-VAT-only (see
 * the hard country guard in PaidOrderProcessor::process()/process_refund()).
 * The EU-B2B reverse-charge, EU-B2C and non-EU regimes this resolver used to
 * distinguish are unreachable for any order Free actually processes - Free
 * only ever classifies BE_B2C/BE_B2B (see CustomerClassifier), so this always
 * resolves to the single Belgian-normal outcome.
 */
final class VatRegimeResolver {
	const BE_NORMAL = 'BE_NORMAL';

	/**
	 * @param array $classification Result of CustomerClassifier::classify().
	 * @param bool  $legacy_mode    Ignored. Kept for backward call compatibility.
	 * @return array{regime:string,label:string,writable_now:bool,reason:string}
	 */
	public function resolve( array $classification, $legacy_mode = false ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$class = isset( $classification['class'] ) ? (string) $classification['class'] : '';

		switch ( $class ) {
			case CustomerClassifier::BE_B2C:
			case CustomerClassifier::BE_B2B:
				return $this->result( self::BE_NORMAL, true, __( 'Belgische klant. B.R.O.S. gebruikt de btw en bedragen zoals WooCommerce ze op de bestelling heeft opgeslagen.', 'bros-webshop-connector-for-octopus' ) );

			default:
				return $this->result( self::BE_NORMAL, false, __( 'Btw-regime kon niet worden bepaald.', 'bros-webshop-connector-for-octopus' ) );
		}
	}

	public static function labels() {
		return array(
			self::BE_NORMAL => __( 'België - btw volgens WooCommerce', 'bros-webshop-connector-for-octopus' ),
		);
	}

	private function result( $regime, $writable_now, $reason ) {
		$labels = self::labels();
		return array(
			'regime'       => $regime,
			'label'        => isset( $labels[ $regime ] ) ? $labels[ $regime ] : $regime,
			'writable_now' => (bool) $writable_now,
			'reason'       => sanitize_text_field( (string) $reason ),
		);
	}
}
