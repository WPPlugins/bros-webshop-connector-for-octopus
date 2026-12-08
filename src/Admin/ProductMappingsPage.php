<?php

namespace Bros\OctopusWooFree\Admin;

use Bros\OctopusWooFree\Config\InstallationState;
use Bros\OctopusWooFree\Config\ProductMappingStore;
use Bros\OctopusWooFree\Octopus\Product\ProductCatalogStore;
use Bros\OctopusWooFree\Octopus\Product\ProductService;
use Bros\OctopusWooFree\Octopus\Connection\ConnectionService;
use Bros\OctopusWooFree\Octopus\Security\AuthenticationManager;
use Bros\OctopusWooFree\Octopus\Security\EphemeralTokenStore;
use Bros\OctopusWooFree\Support\SupportCode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Customer-facing product mapping page.
 *
 * v0.7.9 keeps Octopus article management read-only. The only Octopus call
 * available here is GET /products, manually triggered by an administrator and
 * rate-limited locally to two attempts per dossier/day. Saving a mapping only
 * writes to WordPress.
 */
final class ProductMappingsPage {
	const CAPABILITY = 'manage_bros_connector_free';
	const PAGE_SLUG  = 'bros-octopus-free-product-mappings';

	/** @var InstallationState */
	private $state;
	/** @var ProductCatalogStore */
	private $catalogs;
	/** @var ProductMappingStore */
	private $mappings;
	/** @var ConnectionService */
	private $connection;
	/** @var AuthenticationManager */
	private $auth;
	/** @var EphemeralTokenStore */
	private $tokens;
	/** @var ProductService */
	private $products;

	public function __construct( InstallationState $state, ProductCatalogStore $catalogs, ProductMappingStore $mappings, ConnectionService $connection, AuthenticationManager $auth, EphemeralTokenStore $tokens, ProductService $products ) {
		$this->state      = $state;
		$this->catalogs   = $catalogs;
		$this->mappings   = $mappings;
		$this->connection = $connection;
		$this->auth       = $auth;
		$this->tokens     = $tokens;
		$this->products   = $products;
	}

	public function register_actions() {
		add_action( 'admin_post_bros_octopus_free_save_product_mappings', array( $this, 'handle_save' ) );
		add_action( 'admin_post_bros_octopus_free_refresh_product_catalog', array( $this, 'handle_refresh_catalog' ) );
	}

	public function handle_refresh_catalog() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten voor deze actie.', 'bros-webshop-connector-for-octopus' ), esc_html( SupportCode::WIZARD_CAPABILITY_FAILED ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'bros_octopus_free_refresh_product_catalog', 'bros_octopus_free_product_catalog_nonce' );

		$dossier_id = $this->selected_dossier_id();
		if ( $dossier_id <= 0 ) {
			$this->redirect( 'products_no_dossier' );
		}

		if ( $this->product_read_usage( $dossier_id ) >= 2 ) {
			$this->redirect( 'products_limit' );
		}

		$auth_token = $this->auth->access_token();
		if ( '' === $auth_token ) {
			$this->redirect( 'products_auth' );
		}

		$connect = $this->connection->connect_dossier( $dossier_id, $auth_token, 1 );
		if ( empty( $connect['ok'] ) && isset( $connect['status'] ) && 401 === (int) $connect['status'] && $this->auth->has_oauth_connection() ) {
			$auth_token = $this->auth->access_token( true );
			if ( '' !== $auth_token ) {
				$connect = $this->connection->connect_dossier( $dossier_id, $auth_token, 1 );
			}
		}

		if ( empty( $connect['ok'] ) || empty( $connect['dossier_token'] ) ) {
			$this->redirect( 'products_connect' );
		}

		$dossier_token = (string) $connect['dossier_token'];
		$this->tokens->put_dossier_token( $dossier_token );
		$this->increment_product_read_usage( $dossier_id );

		$result = $this->products->get_all( $dossier_id, $dossier_token );
		if ( empty( $result['ok'] ) ) {
			$this->redirect( 'products_failed' );
		}

		$this->catalogs->save(
			$dossier_id,
			isset( $result['products'] ) && is_array( $result['products'] ) ? $result['products'] : array(),
			current_time( 'mysql', true )
		);
		$this->redirect( 'products_ok' );
	}

	public function handle_save() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten voor deze actie.', 'bros-webshop-connector-for-octopus' ), esc_html( SupportCode::WIZARD_CAPABILITY_FAILED ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'bros_octopus_free_save_product_mappings', 'bros_octopus_free_product_mappings_nonce' );

		$dossier_id = $this->selected_dossier_id();
		if ( $dossier_id <= 0 ) {
			$this->redirect( 'no_dossier' );
		}

		$catalog = $this->catalogs->get( $dossier_id );
		$octopus_products = isset( $catalog['products'] ) && is_array( $catalog['products'] ) ? $catalog['products'] : array();
		if ( empty( $octopus_products ) ) {
			$this->redirect( 'no_catalog' );
		}

		$by_key = array();
		foreach ( $octopus_products as $product ) {
			if ( ! is_array( $product ) || empty( $product['product_key'] ) ) {
				continue;
			}
			$by_key[ (string) absint( $product['product_key'] ) ] = $product;
		}

		$posted = isset( $_POST['mapping'] ) && is_array( $_POST['mapping'] ) ? map_deep( wp_unslash( $_POST['mapping'] ), 'absint' ) : array();
		$posted_extern = isset( $_POST['extern_mapping'] ) && is_array( $_POST['extern_mapping'] ) ? map_deep( wp_unslash( $_POST['extern_mapping'] ), 'sanitize_text_field' ) : array();
		$clean  = array();
		foreach ( $posted as $woo_product_id => $octopus_product_key ) {
			$woo_product_id     = absint( $woo_product_id );
			$octopus_product_key = absint( $octopus_product_key );
			if ( $woo_product_id <= 0 || $octopus_product_key <= 0 ) {
				continue; // 0 = bewust vrije factuurlijn / geen mapping.
			}
			if ( ! function_exists( 'wc_get_product' ) || ! wc_get_product( $woo_product_id ) ) {
				continue;
			}
			$key = (string) $octopus_product_key;
			if ( ! isset( $by_key[ $key ] ) ) {
				continue;
			}
			$product = $by_key[ $key ];

			/*
			 * v0.5.43: store the article reference explicitly with the mapping.
			 * The cached Products snapshot can be older than the Extern Nr. that was
			 * entered later in Octopus. The administrator therefore confirms the
			 * exact external reference here instead of the invoice processor guessing.
			 */
			$catalog_extern = isset( $product['extern_product_nr'] ) ? trim( sanitize_text_field( (string) $product['extern_product_nr'] ) ) : '';
			$posted_extern_value = isset( $posted_extern[ (string) $woo_product_id ] ) ? trim( sanitize_text_field( (string) $posted_extern[ (string) $woo_product_id ] ) ) : '';
			$confirmed_extern = '' !== $posted_extern_value ? $posted_extern_value : $catalog_extern;

			$clean[ $woo_product_id ] = array(
				'octopus_product_key'       => $octopus_product_key,
				'code'                      => isset( $product['code'] ) ? (string) $product['code'] : '',
				'description'               => isset( $product['description'] ) ? (string) $product['description'] : '',
				'extern_product_nr'          => $confirmed_extern,
				'vat_code'                   => isset( $product['vat_code'] ) ? (string) $product['vat_code'] : '',
				'default_booking_account_nr' => isset( $product['default_booking_account_nr'] ) ? absint( $product['default_booking_account_nr'] ) : 0,
				'unit'                       => isset( $product['unit'] ) ? (string) $product['unit'] : '',
				'active'                    => ! empty( $product['active'] ),
			);
		}

		$this->mappings->replace_for_dossier( $dossier_id, $clean );
		$this->redirect( 'saved' );
	}

	public function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten om deze pagina te bekijken.', 'bros-webshop-connector-for-octopus' ) );
		}

		$dossier_id = $this->selected_dossier_id();
		$catalog    = $dossier_id > 0 ? $this->catalogs->get( $dossier_id ) : array();
		$octopus_products = isset( $catalog['products'] ) && is_array( $catalog['products'] ) ? $catalog['products'] : array();
		$saved      = $dossier_id > 0 ? $this->mappings->all_for_dossier( $dossier_id ) : array();
		$woo_rows   = $this->woo_product_rows();
		$notice     = isset( $_GET['mapping'] ) ? sanitize_key( wp_unslash( $_GET['mapping'] ) ) : '';

		/*
		 * v0.7.9 UX status: separate invoice readiness from optional saved article mappings.
		 * A free invoice line is a valid choice. An article mapping is ready when
		 * the article still exists in the local Octopus snapshot and an Extern
		 * Product Nr. has been confirmed.
		 */
		$mapped_count    = 0;
		$free_count      = 0;
		$attention_count = 0;

		if ( ! empty( $catalog ) && ! empty( $woo_rows ) ) {
			foreach ( $woo_rows as $status_row ) {
				$status_woo_id  = isset( $status_row['id'] ) ? absint( $status_row['id'] ) : 0;
				$status_current = isset( $saved[ (string) $status_woo_id ]['octopus_product_key'] ) ? absint( $saved[ (string) $status_woo_id ]['octopus_product_key'] ) : 0;

				if ( $status_current <= 0 ) {
					$free_count++;
					continue;
				}

				$status_product = $this->find_octopus_product_by_key( $octopus_products, $status_current );
				$status_extern  = isset( $saved[ (string) $status_woo_id ]['extern_product_nr'] ) ? trim( sanitize_text_field( (string) $saved[ (string) $status_woo_id ]['extern_product_nr'] ) ) : '';

				if ( is_array( $status_product ) && '' !== $status_extern ) {
					$mapped_count++;
				} else {
					$attention_count++;
				}
			}
		}
		?>
		<div class="wrap bros-octopus-free-admin">
			<div class="bros-octopus-free-shell">
				<header class="bros-octopus-free-header">
					<div>
						<p class="bros-octopus-free-kicker"><?php echo esc_html__( 'Door B.R.O.S. Systeemdenker', 'bros-webshop-connector-for-octopus' ); ?></p>
						<h1><?php echo esc_html__( 'B.R.O.S. Webshop Connector - Productkoppelingen', 'bros-webshop-connector-for-octopus' ); ?></h1>
						<p class="bros-octopus-free-subtitle"><?php echo esc_html__( 'Je facturen werken ook zonder productkoppelingen. Gebruik deze pagina alleen als je het veld Artikel in Octopus wilt invullen.', 'bros-webshop-connector-for-octopus' ); ?></p>
					</div>
					<span class="bros-octopus-free-version">v<?php echo esc_html( BROS_OCTOPUS_FREE_VERSION ); ?></span>
					<?php $help_topic = 'product_mappings'; include BROS_OCTOPUS_FREE_DIR . 'admin/views/help-menu.php'; ?>
				</header>

				<?php if ( 'saved' === $notice ) : ?>
					<div class="bros-octopus-free-next-step bros-octopus-free-next-step--success"><strong><?php echo esc_html__( 'Je keuzes zijn opgeslagen. Je facturatie blijft klaar.', 'bros-webshop-connector-for-octopus' ); ?></strong></div>
				<?php elseif ( 'products_ok' === $notice ) : ?>
					<div class="bros-octopus-free-next-step bros-octopus-free-next-step--success"><strong><?php echo esc_html__( 'Het read-only Octopus-artikeloverzicht is vernieuwd.', 'bros-webshop-connector-for-octopus' ); ?></strong></div>
				<?php elseif ( 'products_limit' === $notice ) : ?>
					<div class="bros-octopus-free-next-step bros-octopus-free-next-step--warning"><strong><?php echo esc_html__( 'Voor dit dossier zijn vandaag al twee artikelopvragingen uitgevoerd. Gebruik het lokaal bewaarde overzicht en probeer morgen opnieuw.', 'bros-webshop-connector-for-octopus' ); ?></strong></div>
				<?php elseif ( in_array( $notice, array( 'products_auth', 'products_connect', 'products_failed' ), true ) ) : ?>
					<div class="bros-octopus-free-next-step bros-octopus-free-next-step--warning"><strong><?php echo esc_html__( 'Het artikeloverzicht kon niet veilig uit Octopus worden opgehaald. Controleer de Octopus-verbinding en probeer opnieuw.', 'bros-webshop-connector-for-octopus' ); ?></strong></div>
				<?php elseif ( in_array( $notice, array( 'no_dossier', 'no_catalog', 'products_no_dossier' ), true ) ) : ?>
					<div class="bros-octopus-free-next-step bros-octopus-free-next-step--warning"><strong><?php echo esc_html__( 'De koppelingen konden niet worden opgeslagen omdat dossier of lokaal artikeloverzicht ontbreekt.', 'bros-webshop-connector-for-octopus' ); ?></strong></div>
				<?php endif; ?>

				<section class="bros-octopus-free-card">
					<h2><?php echo esc_html__( 'Moet ik hier iets doen?', 'bros-webshop-connector-for-octopus' ); ?></h2>
					<div class="bros-octopus-free-next-step bros-octopus-free-next-step--success">
						<strong><?php echo esc_html__( 'Nee - niet om correcte facturen te maken.', 'bros-webshop-connector-for-octopus' ); ?></strong>
						<p><?php echo esc_html__( 'Zonder productkoppeling verwerkt B.R.O.S. gewoon de omschrijving, prijs, aantal, btw en boekhoudrekening. Alleen het veld Artikel in Octopus blijft dan leeg.', 'bros-webshop-connector-for-octopus' ); ?></p>
					</div>
					<details>
						<summary><strong><?php echo esc_html__( 'Ik wil het veld Artikel in Octopus wél invullen', 'bros-webshop-connector-for-octopus' ); ?></strong></summary>
						<ol>
							<li><?php echo esc_html__( 'Maak het verkoopartikel eerst aan in Octopus en geef het een uniek Extern Product Nr.', 'bros-webshop-connector-for-octopus' ); ?></li>
							<li><?php echo esc_html__( 'Haal daarna de artikelen op deze pagina uit Octopus op.', 'bros-webshop-connector-for-octopus' ); ?></li>
							<li><?php echo esc_html__( 'Kies hieronder bij elk WooCommerce-product het juiste Octopus-artikel en sla je keuze op.', 'bros-webshop-connector-for-octopus' ); ?></li>
						</ol>
						<p class="description"><?php echo esc_html__( 'B.R.O.S. leest Octopus-artikelen alleen uit en maakt of wijzigt ze nooit zelf.', 'bros-webshop-connector-for-octopus' ); ?></p>
					</details>
				</section>

				<?php if ( $dossier_id <= 0 ) : ?>
					<section class="bros-octopus-free-card"><p><?php echo esc_html__( 'Selecteer en bevestig eerst een Octopus-administratie via Instellingen.', 'bros-webshop-connector-for-octopus' ); ?></p></section>
				<?php elseif ( empty( $catalog ) ) : ?>
					<section class="bros-octopus-free-card">
						<h2><?php echo esc_html__( 'Wil je Octopus-artikelen koppelen?', 'bros-webshop-connector-for-octopus' ); ?></h2>
						<p><strong><?php echo esc_html__( 'Nee?', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html__( 'Dan ben je klaar. Je hoeft op deze pagina niets meer te doen.', 'bros-webshop-connector-for-octopus' ); ?></p>
						<p><strong><?php echo esc_html__( 'Ja?', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html__( 'Maak de gewenste artikelen eerst aan in Octopus met een uniek Extern Product Nr. en klik daarna op onderstaande knop.', 'bros-webshop-connector-for-octopus' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="bros_octopus_free_refresh_product_catalog" />
							<?php wp_nonce_field( 'bros_octopus_free_refresh_product_catalog', 'bros_octopus_free_product_catalog_nonce' ); ?>
							<?php submit_button( __( 'Artikelen uit Octopus ophalen', 'bros-webshop-connector-for-octopus' ), 'secondary', 'submit', false ); ?>
						</form>
					</section>
				<?php else : ?>
					<section class="bros-octopus-free-card">
						<div class="bros-octopus-free-card-heading bros-octopus-free-card-heading--top">
							<div>
								<h2><?php echo esc_html__( 'Producten', 'bros-webshop-connector-for-octopus' ); ?></h2>
								<p class="description"><?php echo esc_html__( 'Een artikelkoppeling is optioneel. Koppel alleen als je wilt dat het veld Artikel op de Octopus-factuur automatisch wordt ingevuld.', 'bros-webshop-connector-for-octopus' ); ?></p>
							</div>
							<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
							<span class="bros-octopus-free-badge bros-octopus-free-badge--neutral"><?php echo esc_html( sprintf( _n( '%d Octopus-artikel beschikbaar', '%d Octopus-artikelen beschikbaar', count( $octopus_products ), 'bros-webshop-connector-for-octopus' ), count( $octopus_products ) ) ); ?></span>
						</div>

						<div class="bros-octopus-free-next-step bros-octopus-free-next-step--success">
							<strong><?php echo esc_html__( 'Facturatie naar Octopus is klaar.', 'bros-webshop-connector-for-octopus' ); ?></strong>
							<p><?php echo esc_html__( 'De productkoppelingen hieronder bepalen alleen of Octopus ook het veld Artikel invult. Zonder koppeling wordt de factuur nog steeds correct doorgestuurd.', 'bros-webshop-connector-for-octopus' ); ?></p>
						</div>

						<?php if ( 0 === $attention_count ) : ?>
							<div class="bros-octopus-free-next-step">
								<?php if ( $mapped_count > 0 ) : ?>
									<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
									<strong><?php echo esc_html( sprintf( _n( '%d artikelkoppeling is opgeslagen.', '%d artikelkoppelingen zijn opgeslagen.', $mapped_count, 'bros-webshop-connector-for-octopus' ), $mapped_count ) ); ?></strong>
									<?php if ( $free_count > 0 ) : ?>
										<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
										<p><?php echo esc_html( sprintf( _n( '%d product heeft geen artikelkoppeling; het veld Artikel blijft voor dat product leeg.', '%d producten hebben geen artikelkoppeling; het veld Artikel blijft voor die producten leeg.', $free_count, 'bros-webshop-connector-for-octopus' ), $free_count ) ); ?></p>
									<?php endif; ?>
								<?php else : ?>
									<strong><?php echo esc_html__( 'Er zijn nog geen artikelkoppelingen opgeslagen.', 'bros-webshop-connector-for-octopus' ); ?></strong>
									<p><?php echo esc_html__( 'Dat is toegestaan: facturatie werkt, maar het veld Artikel blijft leeg totdat je een koppeling kiest en opslaat.', 'bros-webshop-connector-for-octopus' ); ?></p>
								<?php endif; ?>
							</div>
						<?php else : ?>
							<div class="bros-octopus-free-next-step bros-octopus-free-next-step--warning">
								<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
								<strong><?php echo esc_html( sprintf( _n( '%d koppeling vraagt nog controle.', '%d koppelingen vragen nog controle.', $attention_count, 'bros-webshop-connector-for-octopus' ), $attention_count ) ); ?></strong>
								<p><?php echo esc_html__( 'Controleer hieronder alleen de regels met een gele status. De overige regels zijn in orde.', 'bros-webshop-connector-for-octopus' ); ?></p>
							</div>
						<?php endif; ?>

						<?php if ( ! empty( $catalog['fetched_at'] ) ) : ?>
							<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
							<p class="description"><strong><?php echo esc_html__( 'Octopus-artikelen beschikbaar.', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( sprintf( __( 'Laatst opgehaald op %s UTC. Alleen opnieuw ophalen nadat je artikelen in Octopus hebt toegevoegd of gewijzigd.', 'bros-webshop-connector-for-octopus' ), (string) $catalog['fetched_at'] ) ); ?></p>
						<?php endif; ?>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0 0 12px;">
							<input type="hidden" name="action" value="bros_octopus_free_refresh_product_catalog" />
							<?php wp_nonce_field( 'bros_octopus_free_refresh_product_catalog', 'bros_octopus_free_product_catalog_nonce' ); ?>
							<?php submit_button( __( 'Artikelen opnieuw ophalen', 'bros-webshop-connector-for-octopus' ), 'secondary', 'submit', false ); ?>
						</form>

						<?php if ( empty( $woo_rows ) ) : ?>
							<p><?php echo esc_html__( 'Geen WooCommerce-producten gevonden.', 'bros-webshop-connector-for-octopus' ); ?></p>
						<?php else : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="bros-octopus-free-product-mappings-form">
								<input type="hidden" name="action" value="bros_octopus_free_save_product_mappings" />
								<?php wp_nonce_field( 'bros_octopus_free_save_product_mappings', 'bros_octopus_free_product_mappings_nonce' ); ?>
								<div class="bros-octopus-free-next-step bros-octopus-free-next-step--warning" id="bros-octopus-free-unsaved-mappings" hidden>
									<strong><?php echo esc_html__( 'Je hebt een productkeuze gewijzigd.', 'bros-webshop-connector-for-octopus' ); ?></strong>
									<p><?php echo esc_html__( 'Klik op “Keuzes opslaan” om de nieuwe artikelkoppeling actief te maken. Tot dan blijft de eerder opgeslagen keuze gelden.', 'bros-webshop-connector-for-octopus' ); ?></p>
								</div>
								<p class="description"><strong><?php echo esc_html__( 'Belangrijk:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html__( 'Een keuze in de keuzelijst is pas gekoppeld nadat je onderaan op “Keuzes opslaan” hebt geklikt.', 'bros-webshop-connector-for-octopus' ); ?></p>
								<div class="bros-octopus-free-mapping-table-wrap">
									<table class="widefat striped bros-octopus-free-mapping-table bros-octopus-free-mapping-table--compact">
										<thead><tr>
											<th><?php echo esc_html__( 'WooCommerce-product', 'bros-webshop-connector-for-octopus' ); ?></th>
											<th><?php echo esc_html__( 'Gebruik in Octopus', 'bros-webshop-connector-for-octopus' ); ?></th>
											<th><?php echo esc_html__( 'Extern Product Nr.', 'bros-webshop-connector-for-octopus' ); ?></th>
											<th><?php echo esc_html__( 'Status', 'bros-webshop-connector-for-octopus' ); ?></th>
										</tr></thead>
										<tbody>
										<?php foreach ( $woo_rows as $row ) :
											$woo_id = (int) $row['id'];
											$current = isset( $saved[ (string) $woo_id ]['octopus_product_key'] ) ? absint( $saved[ (string) $woo_id ]['octopus_product_key'] ) : 0;
											$current_product = $this->find_octopus_product_by_key( $octopus_products, $current );
											$saved_extern = isset( $saved[ (string) $woo_id ]['extern_product_nr'] ) ? sanitize_text_field( (string) $saved[ (string) $woo_id ]['extern_product_nr'] ) : '';
											$catalog_extern = is_array( $current_product ) && ! empty( $current_product['extern_product_nr'] ) ? sanitize_text_field( (string) $current_product['extern_product_nr'] ) : '';
											$extern_needs_confirmation = $current > 0 && '' === $saved_extern;
											$display_extern = '' !== $saved_extern ? $saved_extern : ( '' !== $catalog_extern ? $catalog_extern : ( $current > 0 ? (string) $woo_id : '' ) );
											$extern_source = '' !== $catalog_extern ? __( 'Uit lokaal Octopus-overzicht', 'bros-webshop-connector-for-octopus' ) : __( 'Voorstel op basis van WooCommerce-ID', 'bros-webshop-connector-for-octopus' );
											?>
											<tr>
												<td>
													<strong><?php echo esc_html( $row['name'] ); ?></strong>
													<div class="bros-octopus-free-mapping-meta">
														<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
														<?php echo esc_html( sprintf( __( 'Woo ID %1$d · %2$s', 'bros-webshop-connector-for-octopus' ), $woo_id, $row['type'] ) ); ?>
														<?php if ( ! empty( $row['parent_name'] ) ) : ?> · <?php echo esc_html( $row['parent_name'] ); ?><?php endif; ?>
													</div>
												</td>
												<td>
													<select name="mapping[<?php echo esc_attr( (string) $woo_id ); ?>]" class="bros-octopus-free-mapping-select" data-saved-value="<?php echo esc_attr( (string) $current ); ?>">
														<option value="0" <?php selected( $current, 0 ); ?>><?php echo esc_html__( 'Geen Octopus-artikel gebruiken', 'bros-webshop-connector-for-octopus' ); ?></option>
														<?php foreach ( $octopus_products as $product ) :
															$key = isset( $product['product_key'] ) ? absint( $product['product_key'] ) : 0;
															if ( $key <= 0 ) { continue; }
															$label = $this->octopus_option_label( $product );
															?>
															<option value="<?php echo esc_attr( (string) $key ); ?>" <?php selected( $current, $key ); ?>><?php echo esc_html( $label ); ?></option>
														<?php endforeach; ?>
													</select>
												</td>
												<td>
													<?php if ( 0 === $current ) : ?>
														<span class="bros-octopus-free-mapping-empty">-</span>
													<?php else : ?>
														<input type="text" name="extern_mapping[<?php echo esc_attr( (string) $woo_id ); ?>]" value="<?php echo esc_attr( $display_extern ); ?>" placeholder="<?php echo esc_attr( (string) $woo_id ); ?>" class="bros-octopus-free-extern-input" />
														<?php if ( $extern_needs_confirmation ) : ?>
															<span class="bros-octopus-free-mapping-hint"><?php echo esc_html( $extern_source ); ?></span>
														<?php endif; ?>
													<?php endif; ?>
												</td>
												<?php
													if ( 0 === $current ) {
														$status_text  = __( 'Niet gekoppeld', 'bros-webshop-connector-for-octopus' );
														$status_class = 'bros-octopus-free-badge--neutral';
													} elseif ( ! is_array( $current_product ) ) {
														$status_text  = __( 'Controleren', 'bros-webshop-connector-for-octopus' );
														$status_class = 'bros-octopus-free-badge--warning';
													} elseif ( $extern_needs_confirmation ) {
														$status_text  = __( 'Controleren', 'bros-webshop-connector-for-octopus' );
														$status_class = 'bros-octopus-free-badge--warning';
													} elseif ( '' !== $display_extern ) {
														$status_text  = __( '✓ Gekoppeld', 'bros-webshop-connector-for-octopus' );
														$status_class = 'bros-octopus-free-badge--safe';
													} else {
														$status_text  = __( 'Extern nr. mist', 'bros-webshop-connector-for-octopus' );
														$status_class = 'bros-octopus-free-badge--warning';
													}
													?>
													<td class="bros-octopus-free-mapping-status" data-saved-status-text="<?php echo esc_attr( $status_text ); ?>" data-saved-status-class="<?php echo esc_attr( $status_class ); ?>">
														<span class="bros-octopus-free-badge <?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( $status_text ); ?></span>
													</td>
											</tr>
										<?php endforeach; ?>
										</tbody>
									</table>
								</div>
								<?php submit_button( __( 'Keuzes opslaan', 'bros-webshop-connector-for-octopus' ) ); ?>
							</form>
						<?php endif; ?>
					</section>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	private function selected_dossier_id() {
		$state = $this->state->get();
		return isset( $state['meta']['octopus_selected_dossier_id'] ) ? absint( $state['meta']['octopus_selected_dossier_id'] ) : 0;
	}

	private function woo_product_rows() {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return array();
		}

		$products = wc_get_products( array(
			'limit'   => -1,
			'status'  => array( 'publish', 'private' ),
			'orderby' => 'name',
			'order'   => 'ASC',
			'return'  => 'objects',
		) );
		$rows = array();
		foreach ( $products as $product ) {
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$rows[] = array(
				'id'          => $product->get_id(),
				'name'        => $product->get_name(),
				'type'        => $product->get_type(),
				'parent_name' => '',
			);

			if ( $product->is_type( 'variable' ) && $product instanceof \WC_Product_Variable ) {
				foreach ( $product->get_children() as $variation_id ) {
					$variation = wc_get_product( $variation_id );
					if ( ! $variation instanceof \WC_Product_Variation ) {
						continue;
					}
					$rows[] = array(
						'id'          => $variation->get_id(),
						'name'        => $variation->get_name(),
						'type'        => 'variation',
						/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
						'parent_name' => sprintf( __( 'Variatie van %s', 'bros-webshop-connector-for-octopus' ), $product->get_name() ),
					);
				}
			}
		}
		return $rows;
	}


	private function find_octopus_product_by_key( array $products, $product_key ) {
		$product_key = absint( $product_key );
		if ( $product_key <= 0 ) {
			return null;
		}
		foreach ( $products as $product ) {
			if ( is_array( $product ) && isset( $product['product_key'] ) && absint( $product['product_key'] ) === $product_key ) {
				return $product;
			}
		}
		return null;
	}

	private function octopus_option_label( array $product ) {
		$code = isset( $product['code'] ) ? trim( (string) $product['code'] ) : '';
		$description = isset( $product['description'] ) ? trim( (string) $product['description'] ) : '';
		$key = isset( $product['product_key'] ) ? absint( $product['product_key'] ) : 0;
		$parts = array();
		if ( '' !== $code ) {
			$parts[] = $code;
		}
		if ( '' !== $description ) {
			$parts[] = $description;
		}
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$label = ! empty( $parts ) ? implode( ' - ', $parts ) : sprintf( __( 'Octopus-artikel %d', 'bros-webshop-connector-for-octopus' ), $key );
		// Keep the selector readable. Technical ID and Extern nr. are shown in
		// their own columns/status instead of making every option excessively long.
		if ( empty( $product['active'] ) ) {
			$label .= ' - ' . __( 'inactief', 'bros-webshop-connector-for-octopus' );
		}
		return $label;
	}

	private function product_read_usage( $dossier_id ) {
		$key = $this->product_usage_key( $dossier_id );
		return absint( get_transient( $key ) );
	}

	private function increment_product_read_usage( $dossier_id ) {
		$key   = $this->product_usage_key( $dossier_id );
		$count = $this->product_read_usage( $dossier_id ) + 1;
		set_transient( $key, $count, 2 * DAY_IN_SECONDS );
	}

	private function product_usage_key( $dossier_id ) {
		return 'bros_oct_free_products_usage_' . absint( $dossier_id ) . '_' . gmdate( 'Ymd' );
	}

	private function redirect( $status ) {
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE_SLUG, 'mapping' => sanitize_key( $status ) ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
