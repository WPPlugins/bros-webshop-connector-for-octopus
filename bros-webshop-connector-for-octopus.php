<?php
/**
 * Plugin Name:       B.R.O.S. Webshop Connector for Octopus
 * Description:       Connect your WooCommerce webshop to Octopus Accounting. Less administration. More control.
 * Version:           1.0.6
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            B.R.O.S. Systeemdenker
 * Author URI:        https://bros-systeemdenker.be/
 * Text Domain:       bros-webshop-connector-for-octopus
 * Domain Path:       /languages
 * WC requires at least: 8.2
 * WC tested up to:   11.2
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Vaste pluginidentiteit vanaf 1.0.5 (WordPress.org-slug bros-webshop-connector-for-octopus):
 *
 *   bros-webshop-connector-for-octopus/bros-webshop-connector-for-octopus.php
 *
 * Eerdere kopieën blijven uitsluitend als legacy herkenbaar zodat een bestaande
 * installatie gecontroleerd kan migreren zonder opties, OAuth-tokens,
 * dossierkeuzes, mappings, tabellen, ordermetadata, logs of wizardstatus te wissen:
 * de historische beta-/testmappen, 1.0.0/1.0.1 (map octopus-connector-for-woocommerce-free),
 * 1.0.2 (hoofdbestand bros-octopus-free-woocommerce.php) en 1.0.3/1.0.4
 * (bros-connector-for-octopus-and-woocommerce/bros-connector-for-octopus-and-woocommerce.php).
 *
 * De functienamen hieronder zijn bewust nieuw in 1.0.5. WordPress laadt actieve
 * plugins alfabetisch, dus 1.0.3/1.0.4 (map bros-connector-...) laadt vóór deze
 * map. Met de oude functienamen zou de function_exists()-guard de oudere
 * definities hergebruiken, die deze versie niet kennen.
 */
if ( ! function_exists( 'bros_webshop_connector_canonical_plugin_basename' ) ) {
	function bros_webshop_connector_canonical_plugin_basename() {
		return 'bros-webshop-connector-for-octopus/bros-webshop-connector-for-octopus.php';
	}
}

if ( ! function_exists( 'bros_webshop_connector_is_legacy_plugin_basename' ) ) {
	function bros_webshop_connector_is_legacy_plugin_basename( $basename, $current_basename ) {
		$basename = (string) $basename;
		if ( '' === $basename || $basename === $current_basename ) {
			return false;
		}
		if ( ! in_array( basename( $basename ), array( 'bros-octopus-free-woocommerce.php', 'bros-connector-for-octopus-and-woocommerce.php', 'bros-webshop-connector-for-octopus.php' ), true ) ) {
			return false;
		}
		$directory = dirname( $basename );
		return 0 === strpos( $directory, 'bros-octopus-free-woocommerce' )
			|| 0 === strpos( $directory, 'octopus-connector-for-woocommerce-free' )
			|| 0 === strpos( $directory, 'bros-connector-for-octopus-and-woocommerce' )
			|| 0 === strpos( $directory, 'bros-webshop-connector-for-octopus' );
	}
}

if ( ! function_exists( 'bros_webshop_connector_disable_parallel_legacy_copies' ) ) {
	function bros_webshop_connector_disable_parallel_legacy_copies() {
		$current_basename = plugin_basename( __FILE__ );
		if ( bros_webshop_connector_canonical_plugin_basename() !== $current_basename ) {
			return;
		}

		$legacy  = array();
		$active  = (array) get_option( 'active_plugins', array() );
		$filtered = array();
		foreach ( $active as $active_plugin ) {
			if ( bros_webshop_connector_is_legacy_plugin_basename( $active_plugin, $current_basename ) ) {
				$legacy[] = (string) $active_plugin;
				continue;
			}
			$filtered[] = $active_plugin;
		}
		if ( $filtered !== $active ) {
			update_option( 'active_plugins', array_values( $filtered ) );
		}

		if ( is_multisite() ) {
			$network_active  = (array) get_site_option( 'active_sitewide_plugins', array() );
			$network_changed = false;
			foreach ( array_keys( $network_active ) as $active_plugin ) {
				if ( bros_webshop_connector_is_legacy_plugin_basename( $active_plugin, $current_basename ) ) {
					$legacy[] = (string) $active_plugin;
					unset( $network_active[ $active_plugin ] );
					$network_changed = true;
				}
			}
			if ( $network_changed ) {
				update_site_option( 'active_sitewide_plugins', $network_active );
			}
		}

		if ( ! empty( $legacy ) ) {
			update_option( 'bros_octopus_free_legacy_plugin_basenames', array_values( array_unique( $legacy ) ), false );
		}
	}
}

bros_webshop_connector_disable_parallel_legacy_copies();

/*
 * Als een reeds geladen legacy-kopie in deze ene request de globale B.R.O.S.-
 * constanten al heeft gezet, stoppen we hier veilig. De guard hierboven heeft
 * die legacy-kopie ondertussen uit de actieve-pluginlijst verwijderd, zodat de
 * volgende refresh alleen de permanente updatebuild laadt.
 */
if ( defined( 'BROS_OCTOPUS_FREE_FILE' ) && wp_normalize_path( BROS_OCTOPUS_FREE_FILE ) !== wp_normalize_path( __FILE__ ) ) {
	return;
}

define( 'BROS_OCTOPUS_FREE_VERSION', '1.0.6' );
define( 'BROS_OCTOPUS_FREE_BUILD_DATE', '2026-11-24' );

/* B.R.O.S. release fingerprint (shown in the help area for support). */
if ( ! defined( 'BROS_OCTOPUS_FREE_BUILD_ID' ) ) {
	define( 'BROS_OCTOPUS_FREE_BUILD_ID', 'BROS-BLD-REL-106' );
}
if ( ! defined( 'BROS_OCTOPUS_FREE_FILE' ) ) {
	define( 'BROS_OCTOPUS_FREE_FILE', __FILE__ );
}
if ( ! defined( 'BROS_OCTOPUS_FREE_DIR' ) ) {
	define( 'BROS_OCTOPUS_FREE_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'BROS_OCTOPUS_FREE_URL' ) ) {
	define( 'BROS_OCTOPUS_FREE_URL', plugin_dir_url( __FILE__ ) );
}

/*
 * Centrale B.R.O.S.-omgeving.
 * De releasebuild gebruikt de B.R.O.S. OAuth-broker voor de Octopus-koppeling.
 * Staging kan nog altijd expliciet worden geforceerd door deze constanten vooraf
 * in wp-config.php te definiëren.
 */
if ( ! defined( 'BROS_OCTOPUS_FREE_ENVIRONMENT' ) ) {
	define( 'BROS_OCTOPUS_FREE_ENVIRONMENT', 'production' );
}
if ( ! defined( 'BROS_OCTOPUS_FREE_OAUTH_SERVER' ) ) {
	define( 'BROS_OCTOPUS_FREE_OAUTH_SERVER', 'https://oauth.bros-systeemdenker.be' );
}
/* Product code with which the OAuth broker recognises this plugin (no licence). */
if ( ! defined( 'BROS_OCTOPUS_FREE_PRODUCT_CODE' ) ) {
	define( 'BROS_OCTOPUS_FREE_PRODUCT_CODE', 'octopus-connector-free' );
}

$bros_octopus_free_autoloader = BROS_OCTOPUS_FREE_DIR . 'vendor/autoload.php';
if ( file_exists( $bros_octopus_free_autoloader ) ) {
	require_once $bros_octopus_free_autoloader;
}

/*
 * Phase 2A fiscal stripping: the standalone VAT/VIES checkout add-on
 * (includes/vat-check/*, global BROS_OCTOPUS_VAT_Check(_Vies) classes) has
 * been removed entirely from B.R.O.S. Free, which is Belgium-only and
 * 21%-VAT-only. This also permanently closes the previously-flagged
 * Free/Paid global-class-name collision risk: those two unguarded global
 * classes no longer exist in Free at all.
 */

/*
 * Free/Paid wederzijdse-uitsluiting.
 *
 * Free en de betaalde Octopus Connector for WooCommerce mogen nooit
 * tegelijk actief zijn op dezelfde site: beide delen dezelfde optienamen,
 * capability en Action Scheduler-hooks. Dit blokkeert uitsluitend Free's
 * eigen activatie (via register_activation_hook, vóór WordPress Free aan
 * active_plugins toevoegt) zodra de betaalde plugin al actief is. De
 * betaalde plugin wordt hier nooit gedeactiveerd of verwijderd; alleen
 * Free's eigen activatie wordt geweigerd met een duidelijke, vertaalbare
 * melding en een "Terug"-link (standaard wp_die()-gedrag).
 */
if ( ! function_exists( 'bros_octopus_free_paid_plugin_basename' ) ) {
	function bros_octopus_free_paid_plugin_basename() {
		// De betaalde plugin kent zichzelf dit basename toe via de eigen
		// bros_octopus_canonical_plugin_basename() helper (zelfde patroon als
		// bros_webshop_connector_canonical_plugin_basename() hierboven). Gebruik die
		// functie wanneer de betaalde plugin toevallig al geladen is; anders
		// valt dit terug op het bekende, vaste pad van de betaalde plugin.
		return function_exists( 'bros_octopus_canonical_plugin_basename' )
			? bros_octopus_canonical_plugin_basename()
			: 'octopus-connector-for-woocommerce/bros-octopus-woocommerce.php';
	}
}

if ( ! function_exists( 'bros_octopus_free_paid_plugin_active' ) ) {
	function bros_octopus_free_paid_plugin_active() {
		$paid_basename = bros_octopus_free_paid_plugin_basename();

		$active_plugins = (array) get_option( 'active_plugins', array() );
		if ( in_array( $paid_basename, $active_plugins, true ) ) {
			return true;
		}

		if ( is_multisite() ) {
			$network_active = (array) get_site_option( 'active_sitewide_plugins', array() );
			if ( array_key_exists( $paid_basename, $network_active ) ) {
				return true;
			}
		}

		return false;
	}
}

if ( ! function_exists( 'bros_octopus_free_activate' ) ) {
	function bros_octopus_free_activate() {
		if ( bros_octopus_free_paid_plugin_active() ) {
			// De activatiehook draait vóór WordPress dit basename aan
			// active_plugins toevoegt, dus Free wordt hierdoor nooit echt
			// actief. deactivate_plugins() blijft hier als extra vangnet staan
			// (bv. bij netwerkactivatie-volgorde), zonder dat dit de betaalde
			// plugin raakt.
			deactivate_plugins( plugin_basename( __FILE__ ) );

			wp_die(
				esc_html__(
					'B.R.O.S. Webshop Connector for Octopus kan niet tegelijk met de betaalde Octopus Connector for WooCommerce actief zijn op dezelfde site, omdat beide dezelfde instellingen gebruiken. Deactiveer eerst die plugin.',
					'bros-webshop-connector-for-octopus'
				),
				esc_html__( 'Activatie geblokkeerd', 'bros-webshop-connector-for-octopus' ),
				array( 'back_link' => true )
			);
		}

		\Bros\OctopusWooFree\Lifecycle\Activator::activate();
	}
}

register_activation_hook( __FILE__, 'bros_octopus_free_activate' );
register_deactivation_hook( __FILE__, array( '\\Bros\\OctopusWooFree\\Lifecycle\\Deactivator', 'deactivate' ) );

/*
 * Herkende legacy-kopieën blijven zichtbaar in het pluginoverzicht (gedeactiveerd
 * door de guard hierboven). Hun eigen uninstall.php herkent deze permanente kopie
 * niet en kan bij verwijderen via het pluginoverzicht de gedeelde B.R.O.S.-
 * instellingen, OAuth-tokens en de logtabel wissen. Deze plugin grijpt daar niet
 * in, maar waarschuwt de beheerder en legt de veilige route uit: na een back-up
 * uitsluitend de bevestigde oude pluginmap via bestandsbeheer verwijderen, zodat
 * de oude uninstallroutine niet draait.
 */
add_action(
	'admin_notices',
	static function () {
		if ( ! current_user_can( 'delete_plugins' ) || ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ( 'plugins' !== $screen->id && false === strpos( (string) $screen->id, 'bros-octopus-free' ) ) ) {
			return;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$current_basename = plugin_basename( __FILE__ );
		$plugins_path     = trailingslashit( str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( WP_PLUGIN_DIR ) ) );
		$items            = array();
		foreach ( get_plugins() as $basename => $data ) {
			if ( ! bros_webshop_connector_is_legacy_plugin_basename( $basename, $current_basename ) ) {
				continue;
			}
			$version = isset( $data['Version'] ) ? (string) $data['Version'] : '';
			if ( dirname( $basename ) === dirname( $current_basename ) ) {
				$items[] = sprintf(
					/* translators: 1: file path, 2: plugin version. */
					__( 'Bestand %1$s (versie %2$s). Verwijder alleen dit bestand, niet de map: daarin staat ook de huidige versie.', 'bros-webshop-connector-for-octopus' ),
					$plugins_path . $basename,
					$version
				);
			} else {
				$items[] = sprintf(
					/* translators: 1: folder path, 2: plugin version. */
					__( 'Map %1$s (versie %2$s).', 'bros-webshop-connector-for-octopus' ),
					$plugins_path . dirname( $basename ) . '/',
					$version
				);
			}
		}
		if ( empty( $items ) ) {
			return;
		}
		?>
		<div class="notice notice-warning">
			<p><strong><?php echo esc_html__( 'Oudere versie van B.R.O.S. Webshop Connector for Octopus gevonden', 'bros-webshop-connector-for-octopus' ); ?></strong></p>
			<p><?php echo esc_html__( 'Verwijder deze oudere versie niet via het WordPress-pluginoverzicht. Daarbij draait de verwijderroutine van de oudere versie, en die kan de gedeelde instellingen en de Octopus-koppeling van deze versie wissen.', 'bros-webshop-connector-for-octopus' ); ?></p>
			<ul style="list-style:disc;margin-left:20px;">
				<?php foreach ( $items as $item ) : ?>
					<li><code><?php echo esc_html( $item ); ?></code></li>
				<?php endforeach; ?>
			</ul>
			<p><?php echo esc_html__( 'Veilige werkwijze:', 'bros-webshop-connector-for-octopus' ); ?></p>
			<ol style="margin-left:20px;">
				<li><?php echo esc_html__( 'Maak een volledige back-up van de site (bestanden en database).', 'bros-webshop-connector-for-octopus' ); ?></li>
				<li><?php echo esc_html__( 'Controleer dat de map of het bestand hierboven de oudere versie is.', 'bros-webshop-connector-for-octopus' ); ?></li>
				<li><?php echo esc_html__( 'Verwijder uitsluitend die bevestigde oude map of dat bestand via FTP of het bestandsbeheer van je hosting. Zo draait de oude verwijderroutine niet en blijven je instellingen en de Octopus-koppeling bewaard.', 'bros-webshop-connector-for-octopus' ); ?></li>
			</ol>
		</div>
		<?php
	}
);

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				BROS_OCTOPUS_FREE_FILE,
				true
			);
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		\Bros\OctopusWooFree\Plugin::instance()->boot();
	},
	20
);
