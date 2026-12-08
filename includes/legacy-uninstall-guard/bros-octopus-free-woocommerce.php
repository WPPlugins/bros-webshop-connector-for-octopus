<?php
/*
 * Compatibility marker for earlier releases. This file is not a plugin and contains no code.
 *
 * Earlier releases of this plugin (1.0.2 to 1.0.4, previously named
 * "B.R.O.S. Connector for Octopus and WooCommerce") were installed in another
 * folder. Their uninstall.php keeps the shared settings, the Octopus connection
 * and the order data when it finds another copy of the connector, recognised by
 * this file name and the text domain line below. Because this plugin now lives
 * in the folder bros-webshop-connector-for-octopus, this marker makes sure that
 * deleting such an earlier copy from the Plugins screen does not wipe the data
 * that this version still uses.
 *
 * Text Domain: bros-connector-for-octopus-and-woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
