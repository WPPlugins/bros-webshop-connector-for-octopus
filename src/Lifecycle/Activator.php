<?php

namespace Bros\OctopusWooFree\Lifecycle;

use Bros\OctopusWooFree\Config\InstallationState;
use Bros\OctopusWooFree\Config\Settings;
use Bros\OctopusWooFree\Persistence\MigrationRunner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Activator {
	public static function activate() {
		MigrationRunner::maybe_migrate();
		InstallationState::seed();
		Settings::seed();
		self::harden_capabilities();
	}

	/**
	 * v0.6.8: only administrators may configure the accounting connector.
	 * Shop Managers keep their normal WooCommerce order capabilities, but no
	 * longer inherit the right to reconnect Octopus or change accounting routes.
	 */
	public static function harden_capabilities() {
		$administrator = get_role( 'administrator' );
		if ( $administrator && ! $administrator->has_cap( 'manage_bros_connector_free' ) ) {
			$administrator->add_cap( 'manage_bros_connector_free' );
		}

		$shop_manager = get_role( 'shop_manager' );
		if ( $shop_manager && $shop_manager->has_cap( 'manage_bros_connector_free' ) ) {
			$shop_manager->remove_cap( 'manage_bros_connector_free' );
		}
	}
}
