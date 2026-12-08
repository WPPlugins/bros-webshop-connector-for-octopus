<?php

namespace Bros\OctopusWooFree\Octopus\Product;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores the latest successful, read-only Octopus product snapshot per dossier.
 *
 * The snapshot lives in WordPress only. Reading or writing this store never
 * performs an Octopus API request. v0.5.9 also imports the temporary v0.5.8
 * transient once, so an already-fetched list can be reused without spending a
 * second Products API call.
 */
final class ProductCatalogStore {
	const OPTION_NAME = 'bros_octopus_free_product_catalogs';

	public function get( $dossier_id ) {
		$dossier_id = absint( $dossier_id );
		if ( $dossier_id <= 0 ) {
			return array();
		}

		$all = get_option( self::OPTION_NAME, array() );
		$all = is_array( $all ) ? $all : array();
		$key = (string) $dossier_id;

		if ( isset( $all[ $key ] ) && is_array( $all[ $key ] ) ) {
			return $this->sanitize_snapshot( $all[ $key ], $dossier_id );
		}

		// Upgrade bridge from v0.5.8: reuse its already-fetched transient without
		// touching Octopus again.
		$legacy = get_transient( 'bros_oct_free_products_' . $dossier_id );
		if ( is_array( $legacy ) && ! empty( $legacy ) ) {
			$snapshot = $this->sanitize_snapshot( $legacy, $dossier_id );
			if ( ! empty( $snapshot ) ) {
				$this->save( $dossier_id, isset( $snapshot['products'] ) ? $snapshot['products'] : array(), isset( $snapshot['fetched_at'] ) ? $snapshot['fetched_at'] : '' );
				return $snapshot;
			}
		}

		return array();
	}

	public function save( $dossier_id, array $products, $fetched_at = '' ) {
		$dossier_id = absint( $dossier_id );
		if ( $dossier_id <= 0 ) {
			return false;
		}

		$snapshot = array(
			'dossier_id' => $dossier_id,
			'fetched_at' => '' !== (string) $fetched_at ? sanitize_text_field( (string) $fetched_at ) : current_time( 'mysql', true ),
			'products'   => $this->sanitize_products( $products ),
		);

		$all = get_option( self::OPTION_NAME, array() );
		$all = is_array( $all ) ? $all : array();
		$all[ (string) $dossier_id ] = $snapshot;

		return update_option( self::OPTION_NAME, $all, false );
	}

	private function sanitize_snapshot( array $snapshot, $dossier_id ) {
		return array(
			'dossier_id' => absint( $dossier_id ),
			'fetched_at' => isset( $snapshot['fetched_at'] ) ? sanitize_text_field( (string) $snapshot['fetched_at'] ) : '',
			'products'   => isset( $snapshot['products'] ) && is_array( $snapshot['products'] ) ? $this->sanitize_products( $snapshot['products'] ) : array(),
		);
	}

	private function sanitize_products( array $products ) {
		$clean = array();
		foreach ( $products as $product ) {
			if ( ! is_array( $product ) ) {
				continue;
			}
			$product_key = isset( $product['product_key'] ) ? absint( $product['product_key'] ) : 0;
			if ( $product_key <= 0 ) {
				continue;
			}
			$clean[] = array(
				'product_key'                => $product_key,
				'extern_product_nr'          => isset( $product['extern_product_nr'] ) ? sanitize_text_field( (string) $product['extern_product_nr'] ) : '',
				'code'                       => isset( $product['code'] ) ? sanitize_text_field( (string) $product['code'] ) : '',
				'description'                => isset( $product['description'] ) ? sanitize_text_field( (string) $product['description'] ) : '',
				'price_vat_exclusive'        => isset( $product['price_vat_exclusive'] ) && is_numeric( $product['price_vat_exclusive'] ) ? (float) $product['price_vat_exclusive'] : null,
				'price_vat_inclusive'        => isset( $product['price_vat_inclusive'] ) && is_numeric( $product['price_vat_inclusive'] ) ? (float) $product['price_vat_inclusive'] : null,
				'currency_code'              => isset( $product['currency_code'] ) ? strtoupper( sanitize_text_field( (string) $product['currency_code'] ) ) : '',
				'vat_code'                   => isset( $product['vat_code'] ) ? strtoupper( sanitize_text_field( (string) $product['vat_code'] ) ) : '',
				'unit'                       => isset( $product['unit'] ) ? sanitize_text_field( (string) $product['unit'] ) : '',
				'default_booking_account_nr' => isset( $product['default_booking_account_nr'] ) ? absint( $product['default_booking_account_nr'] ) : 0,
				'active'                     => ! empty( $product['active'] ),
			);
		}
		return $clean;
	}
}
