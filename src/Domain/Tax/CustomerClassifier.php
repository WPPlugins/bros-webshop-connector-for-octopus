<?php

namespace Bros\OctopusWooFree\Domain\Tax;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Central WooCommerce customer classification.
 *
 * This is a read-only helper: it never recalculates tax and never changes the
 * order. It only reports one stable classification that the order status box
 * builds on.
 *
 * Phase 2A fiscal stripping: B.R.O.S. Free is Belgium-only, 21%-VAT-only (see
 * the hard country guard in PaidOrderProcessor::process()/process_refund()).
 * The EU/non-EU classes this helper used to distinguish are unreachable for
 * any order Free actually processes, so classification is simplified to the
 * Belgian B2B/B2C distinction only. The real order country is still reported
 * in 'country' for diagnostics even when it is not Belgian (e.g. an order the
 * country guard refused) - only the 'class' label no longer branches on it.
 */
final class CustomerClassifier {
	const BE_B2C = 'BE_B2C';
	const BE_B2B = 'BE_B2B';

	/**
	 * @return array{class:string,country:string,is_be:bool,has_vat:bool,vat_number:string,vat_format_valid:bool,vat_validation_status:string,vat_validation_source:string}
	 */
	public function classify( $order, $vat_number = null ) {
		$country = '';
		if ( is_object( $order ) && method_exists( $order, 'get_billing_country' ) ) {
			$country = strtoupper( sanitize_text_field( (string) $order->get_billing_country() ) );
		}

		$explicit_customer_type = is_object( $order ) ? $this->read_customer_type( $order ) : '';

		if ( 'private' === $explicit_customer_type ) {
			// A private checkout choice is authoritative. Stale VAT metadata from a
			// previous customer/account state must never silently turn the order B2B.
			$vat_number = '';
		} elseif ( null === $vat_number && is_object( $order ) ) {
			$vat_number = $this->read_vat_number( $order );
		}
		$vat_number = strtoupper( preg_replace( '/[^A-Z0-9]/i', '', (string) $vat_number ) );
		$has_vat    = '' !== $vat_number;

		$validation_status = '';
		$validation_source = '';
		if ( is_object( $order ) && method_exists( $order, 'get_meta' ) ) {
			$manual_state = sanitize_key( (string) $order->get_meta( '_bros_vat_verification_state', true ) );
			$manual_ok    = sanitize_key( (string) $order->get_meta( '_bros_vat_verified', true ) );
			$manual_check = sanitize_key( (string) $order->get_meta( '_bros_vat_manual_check_required', true ) );
			$route        = sanitize_key( (string) $order->get_meta( '_bros_vat_route', true ) );
			if ( 'verified' === $manual_state && 'yes' === $manual_ok ) {
				$validation_status = 'valid';
				$validation_source = 'manual_vies_registry';
			} elseif (
				'manual_check_required' === $manual_state
				&& 'yes' === $manual_check
				&& 'nl_b2b_reverse_charge' === $route
			) {
				$validation_status = 'manual_check_required';
				$validation_source = 'checkout_format_gate';
			} else {
				$validation_status = sanitize_key( (string) $order->get_meta( '_bros_octopus_free_checkout_vat_validation_status', true ) );
				$validation_source = sanitize_key( (string) $order->get_meta( '_bros_octopus_free_checkout_vat_validation_source', true ) );
			}
		}

		$is_be = 'BE' === $country;

		$is_business = 'business' === $explicit_customer_type || ( '' === $explicit_customer_type && $has_vat );
		$class       = $is_business ? self::BE_B2B : self::BE_B2C;

		return array(
			'class'            => $class,
			'country'          => $country,
			'is_be'            => $is_be,
			'has_vat'          => $has_vat,
			'vat_number'       => $vat_number,
			'vat_format_valid' => $has_vat ? $this->vat_format_valid( $country, $vat_number ) : false,
			'vat_validation_status' => $validation_status,
			'vat_validation_source' => $validation_source,
			'customer_type_source' => '' !== $explicit_customer_type ? 'checkout' : 'vat_fallback',
			'explicit_customer_type' => $explicit_customer_type,
		);
	}

	/**
	 * Basic, offline VAT-number format check per country. This is only a format
	 * gate; it is NOT a VIES existence check. The checkout/order flow may mark a
	 * syntactically valid number for manual follow-up after the sale.
	 */
	public function vat_format_valid( $country, $vat_number ) {
		$country    = strtoupper( (string) $country );
		$vat_number = strtoupper( preg_replace( '/[^A-Z0-9]/i', '', (string) $vat_number ) );
		if ( '' === $vat_number ) {
			return false;
		}

		// The number may or may not be prefixed with the country code.
		$body = $vat_number;
		if ( 0 === strpos( $body, $country ) ) {
			$body = substr( $body, strlen( $country ) );
		}

		$patterns = array(
			'BE' => '/^0?[0-9]{9,10}$/',
			'NL' => '/^[0-9]{9}B[0-9]{2}$/',
			'DE' => '/^[0-9]{9}$/',
			'FR' => '/^[0-9A-Z]{2}[0-9]{9}$/',
			'LU' => '/^[0-9]{8}$/',
		);

		if ( isset( $patterns[ $country ] ) ) {
			return (bool) preg_match( $patterns[ $country ], $body );
		}

		// Unknown format: minimal sanity only. The caller must not treat this as
		// a confirmed reverse-charge number.
		return (bool) preg_match( '/^[0-9A-Z]{6,14}$/', $body );
	}


	private function read_customer_type( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return '';
		}

		foreach ( array( '_billing_customer_type', 'billing_customer_type' ) as $key ) {
			$value = sanitize_key( (string) $order->get_meta( $key, true ) );
			if ( in_array( $value, array( 'private', 'business' ), true ) ) {
				return $value;
			}
		}

		return '';
	}

	private function read_vat_number( $order ) {
		$keys = array(
			'_billing_eu_vat_number', 'billing_eu_vat_number',
			'_billing_vat_number', 'billing_vat_number', '_billing_vat', 'billing_vat',
			'_billing_btw_nummer', 'billing_btw_nummer', '_billing_tax_id', 'billing_tax_id',
			'vat_number', '_vat_number', 'billing_vat_id', '_billing_vat_id',
		);
		$value = '';
		foreach ( $keys as $key ) {
			$candidate = trim( (string) $order->get_meta( $key, true ) );
			if ( '' !== $candidate ) {
				$value = $candidate;
				break;
			}
		}
		$value = (string) apply_filters( 'bros_octopus_free_order_vat_number', $value, $order );
		return strtoupper( preg_replace( '/[^A-Z0-9]/i', '', $value ) );
	}
}
