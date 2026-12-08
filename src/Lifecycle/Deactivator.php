<?php

namespace Bros\OctopusWooFree\Lifecycle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Deactivator {
	public static function deactivate() {
		// Deactivatie is bewust niet-destructief. OAuth-tokens en configuratie blijven bewaard; geplande WooCommerce/Action Scheduler-acties worden niet blind verwijderd.
	}
}
