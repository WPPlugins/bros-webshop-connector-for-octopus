<?php

namespace Bros\OctopusWooFree\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress-only mapping between WooCommerce product/variation IDs and an
 * Octopus product inside one dossier.
 *
 * v0.5.11 exposes the saved mapping to invoice processing in a
 * deliberately narrow way. The selected Octopus product key is used only to
 * resolve the latest locally cached Octopus product. Invoice amounts and VAT
 * continue to come from WooCommerce/accounting mapping. The invoice API only receives the explicitly confirmed externProductNr stored
 * with the selected mapping; productKey/code are never guessed into an
 * undocumented invoice-line field.
 */
final class ProductMappingStore {
	const OPTION_NAME = 'bros_octopus_free_product_mappings';

	public function all_for_dossier( $dossier_id ) {
		$dossier_id = absint( $dossier_id );
		if ( $dossier_id <= 0 ) {
			return array();
		}
		$all = get_option( self::OPTION_NAME, array() );
		$all = is_array( $all ) ? $all : array();
		$key = (string) $dossier_id;
		return isset( $all[ $key ] ) && is_array( $all[ $key ] ) ? $all[ $key ] : array();
	}

	public function replace_for_dossier( $dossier_id, array $mappings ) {
		$dossier_id = absint( $dossier_id );
		if ( $dossier_id <= 0 ) {
			return false;
		}

		$clean = array();
		foreach ( $mappings as $woo_product_id => $mapping ) {
			$woo_product_id = absint( $woo_product_id );
			if ( $woo_product_id <= 0 || ! is_array( $mapping ) ) {
				continue;
			}
			$product_key = isset( $mapping['octopus_product_key'] ) ? absint( $mapping['octopus_product_key'] ) : 0;
			if ( $product_key <= 0 ) {
				continue;
			}
			$clean[ (string) $woo_product_id ] = array(
				'octopus_product_key'       => $product_key,
				'code'                      => isset( $mapping['code'] ) ? sanitize_text_field( (string) $mapping['code'] ) : '',
				'description'               => isset( $mapping['description'] ) ? sanitize_text_field( (string) $mapping['description'] ) : '',
				'extern_product_nr'          => isset( $mapping['extern_product_nr'] ) ? sanitize_text_field( (string) $mapping['extern_product_nr'] ) : '',
				'vat_code'                   => isset( $mapping['vat_code'] ) ? strtoupper( sanitize_text_field( (string) $mapping['vat_code'] ) ) : '',
				'default_booking_account_nr' => isset( $mapping['default_booking_account_nr'] ) ? absint( $mapping['default_booking_account_nr'] ) : 0,
				'unit'                       => isset( $mapping['unit'] ) ? sanitize_text_field( (string) $mapping['unit'] ) : '',
				'active'                    => ! empty( $mapping['active'] ),
				'saved_at'                  => current_time( 'mysql', true ),
			);
		}

		$all = get_option( self::OPTION_NAME, array() );
		$all = is_array( $all ) ? $all : array();
		$all[ (string) $dossier_id ] = $clean;
		return update_option( self::OPTION_NAME, $all, false );
	}
}
