<?php

namespace Bros\OctopusWooFree\Octopus\Product;

use Bros\OctopusWooFree\Octopus\Http\Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only Octopus product/article access.
 *
 * This service deliberately exposes GET only. Creating or modifying Octopus
 * products is not implemented here, so this service cannot alter the dossier.
 */
final class ProductService {
	/** @var Transport */
	private $transport;

	public function __construct( Transport $transport ) {
		$this->transport = $transport;
	}

	/**
	 * Fetch all Octopus products for one dossier and normalize only the fields
	 * needed for read-only product mapping.
	 */
	public function get_all( $dossier_id, $dossier_token ) {
		$dossier_id = absint( $dossier_id );
		$dossier_token = (string) $dossier_token;

		if ( $dossier_id <= 0 || '' === $dossier_token ) {
			return array(
				'ok'       => false,
				'status'   => 0,
				'products' => array(),
				'message'  => __( 'Dossier of tijdelijke Octopus-sessie ontbreekt.', 'bros-webshop-connector-for-octopus' ),
			);
		}

		$result = $this->transport->get(
			'/dossiers/' . $dossier_id . '/products',
			array(
				'Accept'       => 'application/json',
				'dossierToken' => $dossier_token,
			)
		);

		$status = isset( $result['status'] ) ? (int) $result['status'] : 0;

		// The Octopus API documents 404 as "No Products found". For a read-only
		// list this is a valid empty result, not a fatal connector error.
		if ( 404 === $status ) {
			return array(
				'ok'       => true,
				'status'   => 404,
				'products' => array(),
				'message'  => '',
			);
		}

		if ( empty( $result['ok'] ) || ! is_array( $result['data'] ) ) {
			return array(
				'ok'       => false,
				'status'   => $status,
				'products' => array(),
				'message'  => Transport::safe_error_message( $result ),
			);
		}

		$products = array();
		foreach ( $result['data'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$product_key = 0;
			if ( isset( $item['productKey']['id'] ) ) {
				$product_key = absint( $item['productKey']['id'] );
			}

			$code        = $this->localized_string( isset( $item['code'] ) ? $item['code'] : array() );
			$description = $this->localized_string( isset( $item['description'] ) ? $item['description'] : array() );

			$products[] = array(
				'product_key'               => $product_key,
				'extern_product_nr'         => isset( $item['externProductNr'] ) ? sanitize_text_field( (string) $item['externProductNr'] ) : '',
				'code'                      => $code,
				'description'               => $description,
				'price_vat_exclusive'       => isset( $item['priceVatExclusive'] ) && is_numeric( $item['priceVatExclusive'] ) ? (float) $item['priceVatExclusive'] : null,
				'price_vat_inclusive'       => isset( $item['priceVatInclusive'] ) && is_numeric( $item['priceVatInclusive'] ) ? (float) $item['priceVatInclusive'] : null,
				'currency_code'             => isset( $item['currencyCode'] ) ? strtoupper( sanitize_text_field( (string) $item['currencyCode'] ) ) : '',
				'vat_code'                  => isset( $item['vatCode'] ) ? strtoupper( sanitize_text_field( (string) $item['vatCode'] ) ) : '',
				'unit'                      => isset( $item['unit'] ) ? sanitize_text_field( (string) $item['unit'] ) : '',
				'default_booking_account_nr'=> isset( $item['defaultBookingAccountNr'] ) ? absint( $item['defaultBookingAccountNr'] ) : 0,
				'active'                    => ! empty( $item['active'] ),
			);
		}

		return array(
			'ok'       => true,
			'status'   => $status,
			'products' => $products,
			'message'  => '',
		);
	}

	/**
	 * Octopus StringServiceData is multilingual. Prefer NL for the current
	 * test, then fall back to FR/EN/DE. Raw nested data is never printed.
	 */
	private function localized_string( $value ) {
		if ( is_scalar( $value ) ) {
			return sanitize_text_field( (string) $value );
		}
		if ( ! is_array( $value ) ) {
			return '';
		}

		foreach ( array( 'description_NL', 'description_FR', 'description_EN', 'description_DE' ) as $key ) {
			if ( isset( $value[ $key ] ) && is_scalar( $value[ $key ] ) && '' !== trim( (string) $value[ $key ] ) ) {
				return sanitize_text_field( (string) $value[ $key ] );
			}
		}
		return '';
	}
}
