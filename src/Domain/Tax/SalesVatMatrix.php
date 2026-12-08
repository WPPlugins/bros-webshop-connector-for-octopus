<?php

namespace Bros\OctopusWooFree\Domain\Tax;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Canonical Octopus sales-VAT matrix used by the B.R.O.S. connector.
 *
 * The fiscal identity (Octopus VAT code + VAT-return boxes) is the reference.
 * Booking-account numbers below are the confirmed reference layout from the
 * B.R.O.S. Octopus test dossier, but are NEVER forced on another dossier.
 * Runtime/mapping code always uses the default sales account returned by that
 * customer's Octopus VAT-code configuration.
 */
final class SalesVatMatrix {
	const BE_0               = 'BE_0';
	const BE_6               = 'BE_6';
	const BE_12              = 'BE_12';
	const BE_21              = 'BE_21';
	const NON_EU_EXPORT      = 'NON_EU_EXPORT';
	// Phase 2B: BE_COCONTRACTOR ('BE_MEDECONTRACTANT') and VAT_EXEMPT
	// ('BTW_VRIJ') were removed here after an exhaustive grep across the whole
	// build tree found zero remaining readers of either constant or their
	// definitions() entries.
	// Phase 2D: EU_B2B_GOODS ('EU_B2B_GOEDEREN') and EU_B2B_SERVICES
	// ('EU_B2B_DIENSTEN') were removed for the same proven-zero-readers reason
	// - the only remaining references were WizardController::render()'s own
	// $eu_goods_route/$eu_services_route locals, which fed template variables
	// that admin/views/wizard.php never actually read (confirmed by a
	// tree-wide grep) and were removed together with these constants.
	// BE_0/6/12/21 stay: domestic_route_for_rate() below still classifies
	// every real-world WooCommerce tax rate the wizard's accounting_setup
	// step may encounter, not only 21% (MappingProposalService::propose()
	// iterates every discovered WooCommerce tax profile). NON_EU_EXPORT
	// stays: WizardController::restore_dossier_profile() (a live, executed
	// dossier-reconnect path, not a dead handler) still writes it into a
	// restored non_eu_export_account_rules entry.

	/**
	 * Confirmed matrix supplied/checked in Octopus on 2026-09-02.
	 * Empty VAT boxes/accounts are represented as empty strings/null.
	 */
	public static function definitions() {
		return array(
			self::BE_0 => array(
				'code' => '00', 'description' => 'Verkopen aan nultarief', 'base_percentage' => 0.0,
				'reference_account' => 700000, 'sales_turnover_box' => '+00', 'credit_turnover_box' => '+49',
				'vat_box_1' => '', 'vat_box_2' => '', 'credit_account' => null, 'debit_account' => null,
			),
			self::BE_6 => array(
				'code' => '06', 'description' => 'Verkopen 6%', 'base_percentage' => 6.0,
				'reference_account' => 700100, 'sales_turnover_box' => '+01', 'credit_turnover_box' => '+49',
				'vat_box_1' => '+54', 'vat_box_2' => '+64', 'credit_account' => 451000, 'debit_account' => 411000,
			),
			self::BE_12 => array(
				'code' => '12', 'description' => 'Verkopen 12%', 'base_percentage' => 12.0,
				'reference_account' => 700200, 'sales_turnover_box' => '+02', 'credit_turnover_box' => '+49',
				'vat_box_1' => '+54', 'vat_box_2' => '+64', 'credit_account' => 451000, 'debit_account' => 411000,
			),
			self::BE_21 => array(
				'code' => '21', 'description' => 'Verkopen 21%', 'base_percentage' => 21.0,
				'reference_account' => 700300, 'sales_turnover_box' => '+03', 'credit_turnover_box' => '+49',
				'vat_box_1' => '+54', 'vat_box_2' => '+64', 'credit_account' => 451000, 'debit_account' => 411000,
			),
			self::NON_EU_EXPORT => array(
				'code' => 'EX', 'description' => 'Verkopen export buiten EEG', 'base_percentage' => 0.0,
				'reference_account' => 700700, 'sales_turnover_box' => '+47', 'credit_turnover_box' => '+49',
				'vat_box_1' => '', 'vat_box_2' => '', 'credit_account' => null, 'debit_account' => null,
			),
		);
	}

	/** Domestic WooCommerce percentage -> canonical Octopus sales route. */
	public static function domestic_route_for_rate( $rate ) {
		$rate = (float) $rate;
		if ( abs( $rate - 0.0 ) <= 0.01 ) { return self::BE_0; }
		if ( abs( $rate - 6.0 ) <= 0.01 ) { return self::BE_6; }
		if ( abs( $rate - 12.0 ) <= 0.01 ) { return self::BE_12; }
		if ( abs( $rate - 21.0 ) <= 0.01 ) { return self::BE_21; }
		return '';
	}

	public static function definition( $route ) {
		$definitions = self::definitions();
		return isset( $definitions[ $route ] ) ? $definitions[ $route ] : array();
	}

	/**
	 * Compare the canonical matrix with the active Octopus dossier.
	 * The API-returned default sales account is authoritative for that dossier.
	 */
	public static function inspect( array $vat_codes, array $accounts ) {
		$result = array();
		foreach ( self::definitions() as $route => $definition ) {
			$actual = self::find_sell_code( $vat_codes, $definition['code'] );
			$account_number = $actual && isset( $actual['default_sell_account'] ) ? absint( $actual['default_sell_account'] ) : 0;
			$base_ok = true;
			if ( null !== $definition['base_percentage'] && $actual ) {
				$base_ok = abs( (float) $actual['base_percentage'] - (float) $definition['base_percentage'] ) <= 0.01;
			}
			$account_ok = $account_number > 0 && self::account_exists( $accounts, $account_number );
			$result[ $route ] = array_merge(
				$definition,
				array(
					'present' => (bool) $actual,
					'actual_description' => $actual && isset( $actual['description'] ) ? sanitize_text_field( (string) $actual['description'] ) : '',
					'actual_base_percentage' => $actual && isset( $actual['base_percentage'] ) ? (float) $actual['base_percentage'] : null,
					'account_number' => $account_number,
					'base_matches' => $base_ok,
					'account_exists' => $account_ok,
					'safe' => (bool) ( $actual && $base_ok && $account_ok ),
				)
			);
		}
		return $result;
	}

	public static function find_sell_code( array $vat_codes, $code ) {
		$code = strtoupper( sanitize_text_field( (string) $code ) );
		foreach ( $vat_codes as $vat_code ) {
			if ( ! is_array( $vat_code ) || ! isset( $vat_code['code'], $vat_code['type'] ) ) {
				continue;
			}
			if ( 2 === (int) $vat_code['type'] && $code === strtoupper( sanitize_text_field( (string) $vat_code['code'] ) ) ) {
				return $vat_code;
			}
		}
		return null;
	}

	private static function account_exists( array $accounts, $account_number ) {
		foreach ( $accounts as $account ) {
			if ( is_array( $account ) && isset( $account['number'] ) && absint( $account['number'] ) === absint( $account_number ) ) {
				return true;
			}
		}
		return false;
	}
}
