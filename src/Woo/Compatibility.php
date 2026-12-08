<?php

namespace Bros\OctopusWooFree\Woo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Compatibility {
	public static function is_woocommerce_active() {
		return class_exists( 'WooCommerce' ) || defined( 'WC_VERSION' );
	}

	public static function hpos_status() {
		if ( ! self::is_woocommerce_active() ) {
			return 'unavailable';
		}

		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ) ) {
			return \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
				? 'enabled'
				: 'disabled';
		}

		return 'unknown';
	}
}
