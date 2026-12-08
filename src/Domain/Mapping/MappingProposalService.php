<?php

namespace Bros\OctopusWooFree\Domain\Mapping;

use Bros\OctopusWooFree\Domain\Tax\SalesVatMatrix;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MappingProposalService {
	public function propose( array $profiles, array $vat_codes, array $accounts ) {
		$proposals = array();

		foreach ( $profiles as $profile ) {
			if ( ! is_array( $profile ) || empty( $profile['id'] ) ) {
				continue;
			}

			$matches = array();
			$canonical_route = SalesVatMatrix::domestic_route_for_rate( isset( $profile['rate'] ) ? (float) $profile['rate'] : 0.0 );
			$canonical = '' !== $canonical_route ? SalesVatMatrix::definition( $canonical_route ) : array();

			// For the standard Belgian rates, never let another 0%-style fiscal code
			// (CM/EX/VCMD/VR/MC) win merely because it has the same percentage.
			// The fiscal code is the identity; the linked account comes from Octopus.
			if ( ! empty( $canonical['code'] ) ) {
				$preferred = SalesVatMatrix::find_sell_code( $vat_codes, $canonical['code'] );
				if ( is_array( $preferred ) ) {
					$matches[] = $preferred;
				}
			} else {
				foreach ( $vat_codes as $vat_code ) {
					if ( ! is_array( $vat_code ) || 2 !== (int) $vat_code['type'] ) {
						continue;
					}
					if ( abs( (float) $vat_code['base_percentage'] - (float) $profile['rate'] ) < 0.0001 ) {
						$matches[] = $vat_code;
					}
				}
			}

			$proposal = array(
				'vat_code'       => '',
				'account_number' => 0,
				'safe'           => false,
				'reason'         => __( 'Controle nodig', 'bros-webshop-connector-for-octopus' ),
			);

			if ( 1 === count( $matches ) ) {
				$match                  = reset( $matches );
				$proposal['vat_code']   = (string) $match['code'];
				$default_account_number = isset( $match['default_sell_account'] ) ? (int) $match['default_sell_account'] : 0;

				if ( $default_account_number > 0 && $this->account_exists( $accounts, $default_account_number ) ) {
					$proposal['account_number'] = $default_account_number;
					$proposal['safe']           = true;
					$proposal['reason']         = __( 'Automatisch voorgesteld op basis van de bevestigde Octopus-verkoopcode en de verkooprekening die aan die code gekoppeld is.', 'bros-webshop-connector-for-octopus' );
				} else {
					$proposal['reason'] = __( 'Btw-code automatisch gevonden; omzetrekening moet worden bevestigd.', 'bros-webshop-connector-for-octopus' );
				}
			} elseif ( count( $matches ) > 1 ) {
				$proposal['reason'] = __( 'Meerdere Octopus-btw-codes hebben hetzelfde percentage. Kies de juiste code.', 'bros-webshop-connector-for-octopus' );
			} else {
				$proposal['reason'] = __( 'Geen bevestigde Octopus-verkoopcode gevonden voor dit WooCommerce-tarief.', 'bros-webshop-connector-for-octopus' );
			}

			$proposals[ (string) $profile['id'] ] = $proposal;
		}

		return $proposals;
	}

	private function account_exists( array $accounts, $account_number ) {
		foreach ( $accounts as $account ) {
			if ( is_array( $account ) && isset( $account['number'] ) && (int) $account['number'] === (int) $account_number ) {
				return true;
			}
		}
		return false;
	}
}
