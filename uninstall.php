<?php

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/*
 * Veiligheidsregel voor historische parallelle installaties.
 *
 * Alle B.R.O.S.-Octopus-kopieën delen dezelfde WordPress-opties. Als nog een
 * andere Connector-kopie fysiek aanwezig is, verwijdert deze uninstall daarom
 * GEEN gedeelde configuratie, OAuth-tokens of mappings. Een kopie wordt herkend
 * aan het hoofdbestand (tot en met 1.0.2 bros-octopus-free-woocommerce.php,
 * 1.0.3/1.0.4 bros-connector-for-octopus-and-woocommerce.php, vanaf 1.0.5
 * bros-webshop-connector-for-octopus.php) en de text domain, niet aan de
 * pluginnaam: die is sinds 1.0.0 meermaals gewijzigd.
 *
 * Bestanden binnen deze eigen pluginmap tellen nooit mee: daar staan ook de
 * markeerbestanden uit includes/legacy-uninstall-guard/ (zie aldaar).
 */
$plugin_root = wp_normalize_path( WP_PLUGIN_DIR );
$own_dir     = trailingslashit( wp_normalize_path( __DIR__ ) );
$other_copy  = false;

$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( WP_PLUGIN_DIR, FilesystemIterator::SKIP_DOTS ),
	RecursiveIteratorIterator::SELF_FIRST
);

foreach ( $iterator as $file_info ) {
	if ( ! $file_info->isFile() || ! in_array( $file_info->getFilename(), array( 'bros-octopus-free-woocommerce.php', 'bros-connector-for-octopus-and-woocommerce.php', 'bros-webshop-connector-for-octopus.php' ), true ) ) {
		continue;
	}
	$path = wp_normalize_path( $file_info->getPathname() );
	if ( 0 === strpos( $path, $own_dir ) || 0 !== strpos( $path, $plugin_root . '/' ) ) {
		continue;
	}
	$header = file_get_contents( $path, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	if ( false !== $header
		&& 1 === preg_match( '/^[ \t\/*#@]*Text Domain:\s*(bros-webshop-connector-for-octopus|bros-connector-for-octopus-and-woocommerce|octopus-connector-for-woocommerce-free)\s*$/mi', $header ) ) {
		$other_copy = true;
		break;
	}
}

if ( $other_copy ) {
	// return, not exit: WordPress must still remove this copy's files after skipping the cleanup.
	return;
}

global $wpdb;

delete_option( 'bros_octopus_free_installation_state' );
delete_option( 'bros_octopus_free_settings' );
delete_option( 'bros_octopus_free_dossier_profiles' );
delete_option( 'bros_octopus_free_schema_version' );
delete_option( 'bros_octopus_free_oauth_tokens' );
delete_option( 'bros_octopus_free_product_read_usage' );
delete_option( 'bros_octopus_free_license' ); // Leftover of earlier test versions.
delete_option( 'bros_octopus_free_test_runtime_build' );
delete_option( 'bros_octopus_free_product_catalogs' );
delete_option( 'bros_octopus_free_product_mappings' );
delete_option( 'bros_octopus_free_data_version' );
delete_option( 'bros_octopus_free_plugin_version' );
delete_option( 'bros_octopus_free_private_pdf_migration_version' );
delete_option( 'bros_octopus_free_private_pdf_migration_page' );
delete_option( 'bros_octopus_free_legacy_plugin_basenames' );

// v0.7.23 self-service relation identity mappings are stored as individual
// non-autoloaded options so they scale without one ever-growing option array.
$relation_identity_like = $wpdb->esc_like( 'bros_octopus_free_rel_identity_' ) . '%';
$relation_identity_options = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
		$relation_identity_like
	)
);
foreach ( is_array( $relation_identity_options ) ? $relation_identity_options : array() as $relation_identity_option ) {
	delete_option( (string) $relation_identity_option );
}

delete_transient( 'bros_octopus_free_auth_token' );
delete_transient( 'bros_octopus_free_dossier_token' );
delete_transient( 'bros_octopus_free_session_cookies' );

$administrator = get_role( 'administrator' );
if ( $administrator ) {
	$administrator->remove_cap( 'manage_bros_connector_free' );
}
$shop_manager = get_role( 'shop_manager' );
if ( $shop_manager ) {
	$shop_manager->remove_cap( 'manage_bros_connector_free' );
}

$table = $wpdb->prefix . 'bros_octopus_free_log';
$wpdb->query(
	$wpdb->prepare(
		'DROP TABLE IF EXISTS %i',
		$table
	)
);

delete_option( 'bros_octopus_free_bookthrough_queue_v1' );
delete_option( 'bros_octopus_free_bookthrough_usage_v1' );
delete_option( 'bros_octopus_free_bookthrough_last_batch_v1' );
delete_option( 'bros_octopus_free_bookthrough_blocked_routes_v1' );
delete_option( 'bros_octopus_free_manual_unverified_v1' );
delete_option( 'bros_octopus_free_reconciliation_usage_v1' );

// Legacy Free usage data from versions before 1.0.1. The limiter no longer
// runs, but uninstall still removes the old option from upgraded sites.
delete_option( 'bros_octopus_free_usage_v1' );
