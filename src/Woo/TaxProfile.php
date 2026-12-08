<?php

namespace Bros\OctopusWooFree\Woo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TaxProfile {
	public function discover() {
		if ( ! class_exists( '\\WC_Tax' ) ) {
			return array(
				'taxes_enabled' => false,
				'profiles'      => array(),
			);
		}

		$taxes_enabled = function_exists( 'wc_tax_enabled' ) ? (bool) wc_tax_enabled() : ( 'yes' === get_option( 'woocommerce_calc_taxes', 'no' ) );

		if ( ! $taxes_enabled ) {
			return array(
				'taxes_enabled' => false,
				'profiles'      => array(
					array(
						'id'           => 'standard-zero',
						'class_slug'   => '',
						'class_label'  => __( 'Standaard', 'bros-webshop-connector-for-octopus' ),
						'rate'         => 0.0,
						'rate_label'   => __( 'Geen btw', 'bros-webshop-connector-for-octopus' ),
						'is_base_rate' => true,
						'countries'    => array(),
					),
				),
			);
		}

		$classes = array(
			array(
				'slug'  => '',
				'label' => __( 'Standaard', 'bros-webshop-connector-for-octopus' ),
			),
		);

		if ( method_exists( '\\WC_Tax', 'get_tax_rate_classes' ) ) {
			foreach ( (array) \WC_Tax::get_tax_rate_classes() as $class ) {
				if ( ! is_object( $class ) || empty( $class->slug ) ) {
					continue;
				}
				$classes[] = array(
					'slug'  => sanitize_title( (string) $class->slug ),
					'label' => ! empty( $class->name ) ? sanitize_text_field( (string) $class->name ) : sanitize_title( (string) $class->slug ),
				);
			}
		}

		$base = function_exists( 'wc_get_base_location' ) ? (array) wc_get_base_location() : array();
		$location = array(
			isset( $base['country'] ) ? (string) $base['country'] : '',
			isset( $base['state'] ) ? (string) $base['state'] : '',
			(string) get_option( 'woocommerce_store_postcode', '' ),
			(string) get_option( 'woocommerce_store_city', '' ),
		);

		$profiles = array();

		foreach ( $classes as $class ) {
			$base_rates = array();
			if ( method_exists( '\\WC_Tax', 'get_rates_from_location' ) ) {
				$base_rates = (array) \WC_Tax::get_rates_from_location( $class['slug'], $location );
			}
			$base_rate_ids = array();
			foreach ( array_keys( $base_rates ) as $base_rate_id ) {
				$base_rate_ids[ absint( $base_rate_id ) ] = true;
			}

			// Keep foreign/customer-specific WooCommerce rates discoverable as diagnostic
			// context. From 1.0.18 they are no longer shown as a manual B.R.O.S. mapping
			// table; destination-country processing reads the paid order and resolves
			// existing Octopus sales VAT codes read-only. The profile remains deduped by
			// tax class + percentage; countries remain diagnostic context.
			$rates = array();
			if ( method_exists( '\\WC_Tax', 'get_rates_for_tax_class' ) ) {
				$rates = (array) \WC_Tax::get_rates_for_tax_class( $class['slug'] );
			}
			if ( empty( $rates ) ) {
				$rates = $base_rates;
			}

			foreach ( $rates as $rate_id => $rate ) {
				if ( is_object( $rate ) ) {
					$percentage = isset( $rate->tax_rate ) ? (float) $rate->tax_rate : 0.0;
					$label      = isset( $rate->tax_rate_name ) ? sanitize_text_field( (string) $rate->tax_rate_name ) : '';
					$country    = isset( $rate->tax_rate_country ) ? strtoupper( sanitize_text_field( (string) $rate->tax_rate_country ) ) : '';
				} elseif ( is_array( $rate ) ) {
					$percentage = isset( $rate['rate'] ) ? (float) $rate['rate'] : ( isset( $rate['tax_rate'] ) ? (float) $rate['tax_rate'] : 0.0 );
					$label      = isset( $rate['label'] ) ? sanitize_text_field( (string) $rate['label'] ) : ( isset( $rate['tax_rate_name'] ) ? sanitize_text_field( (string) $rate['tax_rate_name'] ) : '' );
					$country    = isset( $rate['country'] ) ? strtoupper( sanitize_text_field( (string) $rate['country'] ) ) : ( isset( $rate['tax_rate_country'] ) ? strtoupper( sanitize_text_field( (string) $rate['tax_rate_country'] ) ) : '' );
				} else {
					continue;
				}

				$key = $class['slug'] . '|' . number_format( $percentage, 4, '.', '' );
				if ( ! isset( $profiles[ $key ] ) ) {
					$profiles[ $key ] = array(
						'id'           => 'tax-' . substr( md5( $key ), 0, 12 ),
						'class_slug'   => $class['slug'],
						'class_label'  => $class['label'],
						'rate'         => $percentage,
						/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
						'rate_label'   => '' !== $label ? $label : sprintf( __( '%s%% btw', 'bros-webshop-connector-for-octopus' ), wc_format_localized_decimal( $percentage ) ),
						'rate_id'      => absint( $rate_id ),
						'is_base_rate' => false,
						'countries'    => array(),
					);
				}

				$rate_id_int = absint( $rate_id );
				if ( isset( $base_rate_ids[ $rate_id_int ] ) ) {
					$profiles[ $key ]['is_base_rate'] = true;
				}
				if ( '' !== $country && ! in_array( $country, $profiles[ $key ]['countries'], true ) ) {
					$profiles[ $key ]['countries'][] = $country;
				}
			}
		}

		return array(
			'taxes_enabled' => true,
			'profiles'      => array_values( $profiles ),
		);
	}
}
