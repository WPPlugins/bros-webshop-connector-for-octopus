<?php

namespace Bros\OctopusWooFree\Woo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Presentation-only compatibility for the existing B.R.O.S. checkout snippet.
 * It never changes VAT calculations or fiscal routing.
 */
final class CheckoutExperience {
	public function register() {
		add_filter( 'woocommerce_checkout_fields', array( $this, 'clarify_vat_description' ), 1000000 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_css' ), 30 );
	}

	public function clarify_vat_description( $fields ) {
		$sales_checkout_active = class_exists( '\\BROS_Sales_Checkout_Legal' );

		foreach ( array( 'billing_eu_vat_number', 'billing_vat_number' ) as $vat_field ) {
			if ( ! isset( $fields['billing'][ $vat_field ] ) || ! is_array( $fields['billing'][ $vat_field ] ) ) {
				continue;
			}

			if ( $sales_checkout_active ) {
				// De B.R.O.S. Sales Checkout toont zelf landafhankelijke hulptekst.
				unset( $fields['billing'][ $vat_field ]['description'] );
				continue;
			}

			$fields['billing'][ $vat_field ]['description'] = __( 'Vul indien van toepassing je BTW-/VAT-/Taxnummer in. De connector controleert de fiscale route vóór er naar Octopus wordt geschreven.', 'bros-webshop-connector-for-octopus' );
		}
		return $fields;
	}

	public function enqueue_checkout_css() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) ) {
			return;
		}
		wp_enqueue_style( 'bros-octopus-free-checkout', BROS_OCTOPUS_FREE_URL . 'assets/css/checkout.css', array(), BROS_OCTOPUS_FREE_VERSION );
	}
}
