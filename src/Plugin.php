<?php

namespace Bros\OctopusWooFree;

use Bros\OctopusWooFree\Admin\AdminMenu;
use Bros\OctopusWooFree\Admin\Dashboard;
use Bros\OctopusWooFree\Admin\HelpCenter;
use Bros\OctopusWooFree\Admin\ProductMappingsPage;
use Bros\OctopusWooFree\Admin\OrderStatusBox;
use Bros\OctopusWooFree\Domain\Status\OrderStatusProjector;
use Bros\OctopusWooFree\Admin\SecurePdfController;
use Bros\OctopusWooFree\Admin\OAuthController;
use Bros\OctopusWooFree\Admin\WizardController;
use Bros\OctopusWooFree\Config\InstallationState;
use Bros\OctopusWooFree\Config\Settings;
use Bros\OctopusWooFree\Config\DossierProfileStore;
use Bros\OctopusWooFree\Config\ProductMappingStore;
use Bros\OctopusWooFree\Config\LanguagePreference;
use Bros\OctopusWooFree\Domain\Documents\DocumentNamingPolicy;
use Bros\OctopusWooFree\Domain\Documents\PdfStorage;
use Bros\OctopusWooFree\Domain\Delivery\B2CPdfMailer;
use Bros\OctopusWooFree\Domain\Delivery\DeliverySequenceGuard;
use Bros\OctopusWooFree\Domain\Invoice\InvoiceLineBuilder;
use Bros\OctopusWooFree\Domain\Invoice\InvoicePreflightService;
use Bros\OctopusWooFree\Domain\Invoice\PaidOrderProcessor;
use Bros\OctopusWooFree\Domain\Invoice\RefundLineBuilder;
use Bros\OctopusWooFree\Domain\Invoice\BookThroughQueue;
use Bros\OctopusWooFree\Domain\Mapping\MappingProposalService;
use Bros\OctopusWooFree\Domain\Runtime\RuntimeGate;
use Bros\OctopusWooFree\Domain\Runtime\TestDossierPolicy;
use Bros\OctopusWooFree\Logging\Logger;
use Bros\OctopusWooFree\Octopus\Connection\ConnectionService;
use Bros\OctopusWooFree\Octopus\Connection\OAuthService;
use Bros\OctopusWooFree\Octopus\Http\Transport;
use Bros\OctopusWooFree\Octopus\Invoice\InvoiceService;
use Bros\OctopusWooFree\Octopus\Relation\RelationService;
use Bros\OctopusWooFree\Octopus\Product\ProductService;
use Bros\OctopusWooFree\Octopus\Product\ProductCatalogStore;
use Bros\OctopusWooFree\Octopus\Security\EphemeralTokenStore;
use Bros\OctopusWooFree\Octopus\Security\OAuthTokenStore;
use Bros\OctopusWooFree\Octopus\Security\AuthenticationManager;
use Bros\OctopusWooFree\Persistence\JournalLock;
use Bros\OctopusWooFree\Persistence\MigrationRunner;
use Bros\OctopusWooFree\Persistence\PrivatePdfMigrator;
use Bros\OctopusWooFree\Lifecycle\Activator;
use Bros\OctopusWooFree\Woo\Compatibility;
use Bros\OctopusWooFree\Woo\CheckoutExperience;
use Bros\OctopusWooFree\Woo\OrderEventSource;
use Bros\OctopusWooFree\Woo\LegacyPdfCompatibility;
use Bros\OctopusWooFree\Woo\TaxProfile;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {
	/** @var Plugin|null */
	private static $instance = null;

	/** @var bool */
	private $booted = false;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {}

	public function boot() {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		$settings          = new Settings();
		$settings->reset_test_runtime_on_build_change( BROS_OCTOPUS_FREE_VERSION );
		$language          = new LanguagePreference( $settings );
		$language->migrate_legacy_preference();
		$language->register();
		// Since 1.0.6 WordPress loads the translations of this text domain just in time;
		// the per-user language choice uses the gettext filters registered above.

		/*
		 * v1.0.1-test Free independence: the commercial B.R.O.S. License Engine
		 * (LicenseStore/LicenseClient/LicensePage) and the license-gated
		 * self-hosted update channel (UpdateClient, which was never registered
		 * here to begin with - Free has no "Update URI" plugin header) have
		 * been removed entirely from Free. Free no longer requires an active
		 * commercial license for OAuth, the wizard or any admin page; see
		 * OAuthService for the non-commercial installation identity Free now
		 * uses instead. Free updates are distributed as a new plugin download,
		 * not through an automatic update mechanism.
		 */
		if ( ! Compatibility::is_woocommerce_active() ) {
			add_action( 'admin_notices', array( $this, 'render_dependency_notice' ) );
			return;
		}

		MigrationRunner::maybe_migrate();
		// 1.0.42-test/1.0.43-test: deferred delivery repairs query orders only
		// after WooCommerce has initialized; never during plugins_loaded.
		add_action( 'woocommerce_init', array( '\Bros\OctopusWooFree\Persistence\MigrationRunner', 'run_deferred_delivery_waiter_repair' ), 30 );
		Activator::harden_capabilities();

		$logger            = new Logger();
		$state             = new InstallationState();
		$transport         = new Transport();
		$connection        = new ConnectionService( $transport );
		$tokens            = new EphemeralTokenStore();
		$oauth_service     = new OAuthService();
		$oauth_tokens      = new OAuthTokenStore();
		$auth_manager      = new AuthenticationManager( $settings, $tokens, $oauth_tokens, $oauth_service, $logger );
		$tax_profile       = new TaxProfile();
		$mapping_proposals = new MappingProposalService();
		$invoice_preflight = new InvoicePreflightService();
		$document_naming   = new DocumentNamingPolicy();
		$dossier_profiles  = new DossierProfileStore();

		// Upgrade bridge: capture the already confirmed v0.3.4 dossier choices
		// once, so reconnecting after the update can restore them immediately.
		$existing_state = $state->get();
		$existing_meta  = isset( $existing_state['meta'] ) && is_array( $existing_state['meta'] ) ? $existing_state['meta'] : array();
		$existing_dossier_id = isset( $existing_meta['octopus_selected_dossier_id'] ) ? absint( $existing_meta['octopus_selected_dossier_id'] ) : 0;
		if ( $existing_dossier_id > 0 && empty( $dossier_profiles->get( $existing_dossier_id ) ) ) {
			$dossier_profiles->save_from_meta( $existing_dossier_id, $existing_meta );
		}

		// v0.5.2 migration: older builds stored A/B/C only as global test
		// switches. Capture that already-approved state once for the exact armed
		// dossier so a later reconnect does not unexpectedly clear it.
		$existing_profile = $existing_dossier_id > 0 ? $dossier_profiles->get( $existing_dossier_id ) : array();
		$legacy_armed_dossier = absint( $settings->get( 'test_write_dossier_id', 0 ) );
		if (
			$existing_dossier_id > 0
			&& $legacy_armed_dossier === $existing_dossier_id
			&& ! empty( $settings->get( 'test_order_processing_enabled', false ) )
			&& ( empty( $existing_profile['test_runtime'] ) || ! is_array( $existing_profile['test_runtime'] ) )
		) {
			$dossier_profiles->save_runtime_preferences(
				$existing_dossier_id,
				true,
				! empty( $settings->get( 'test_bookthrough_enabled', false ) ),
				! empty( $settings->get( 'test_b2c_delivery_enabled', false ) )
			);
		}

		// v0.5.32 dossier-switch resilience: if the currently selected dossier
		// already has an explicitly authorised per-dossier runtime profile, keep
		// the global RuntimeGate switches synchronised on every boot. This does not
		// re-enable a dossier whose saved profile has order processing disabled.
		if ( $existing_dossier_id > 0 ) {
			$runtime_profile = $dossier_profiles->runtime_preferences( $existing_dossier_id );
			if ( ! empty( $runtime_profile['order_processing'] ) && ( TestDossierPolicy::is_preapproved( $existing_dossier_id ) || ! empty( $runtime_profile['write_authorized'] ) ) ) {
				$settings->set( 'test_write_dossier_id', $existing_dossier_id );
				$settings->set( 'test_order_processing_enabled', true );
				$settings->set( 'test_bookthrough_enabled', ! empty( $runtime_profile['bookthrough'] ) );
				$settings->set( 'test_b2c_delivery_enabled', ! empty( $runtime_profile['b2c_delivery'] ) && ! empty( $runtime_profile['bookthrough'] ) );
			}
		}

		$relations      = new RelationService( $transport );
		$invoices       = new InvoiceService( $transport );
		$products       = new ProductService( $transport );
		$product_catalogs = new ProductCatalogStore();
		$product_mappings_store = new ProductMappingStore();
		$line_builder   = new InvoiceLineBuilder();
		$refund_line_builder = new RefundLineBuilder();
		$bookthrough_queue = new BookThroughQueue();
		$journal_lock   = new JournalLock();
		$runtime_gate   = new RuntimeGate( $settings, $state );
		$pdf_storage    = new PdfStorage();
		$b2c_mailer     = new B2CPdfMailer( $settings, $pdf_storage );
		$delivery_sequence = new DeliverySequenceGuard();
		$order_processor = new PaidOrderProcessor(
			$state,
			$settings,
			$runtime_gate,
			$tokens,
			$auth_manager,
			$connection,
			$relations,
			$invoices,
			$line_builder,
			$refund_line_builder,
			$bookthrough_queue,
			$product_mappings_store,
			$product_catalogs,
			$journal_lock,
			$document_naming,
			$pdf_storage,
			$b2c_mailer,
			$delivery_sequence,
			$logger
		);
		$order_events     = new OrderEventSource( $order_processor, $runtime_gate, $logger );
		$status_projector = new OrderStatusProjector( $order_processor );
		$order_status_box = new OrderStatusBox( $runtime_gate, $order_processor, $bookthrough_queue, $status_projector );
		$legacy_pdf_compat = new LegacyPdfCompatibility( $runtime_gate );
		$checkout_experience = new CheckoutExperience();
		/*
		 * Phase 2A fiscal stripping: CheckoutVatInterop (non-EU B2B VAT-exempt
		 * checkout interop), EuB2cTaxLocationPolicy (EU-B2C destination tax
		 * location routing) and the standalone VAT/VIES checkout add-on
		 * (includes/vat-check/*, global BROS_OCTOPUS_VAT_Check(_Vies) classes)
		 * are all removed in Free, which is Belgium-only and 21%-VAT-only.
		 */

		// v0.5.45: queued Octopus book-throughs are executed in batches. The queue
		// schedules at most one action per dossier/bookyear/journal window.
		// The same processor is reused for retries so duplicate booking is avoided.
		add_action( BookThroughQueue::BATCH_HOOK, array( $order_processor, 'process_bookthrough_batch' ), 10, 3 );
		// 1.0.11-test: do not miss queue reconciliation when Action Scheduler
		// initialized before this plugin finished booting.
		if ( did_action( 'action_scheduler_init' ) ) {
			$order_processor->reconcile_bookthrough_queue();
		} else {
			add_action( 'action_scheduler_init', array( $order_processor, 'reconcile_bookthrough_queue' ), 20 );
		}

		// 1.0.46-test: same idempotent-registration pattern as immediately above,
		// now for the missed-paid-order recovery scan, which no longer runs on
		// admin_init (see OrderEventSource::RECOVERY_HOOK).
		if ( did_action( 'action_scheduler_init' ) ) {
			$order_events->ensure_missed_order_recovery_scheduled();
		} else {
			add_action( 'action_scheduler_init', array( $order_events, 'ensure_missed_order_recovery_scheduled' ), 20 );
		}

		// 1.0.50-test: permanent, read-only follow-up for documents confirmed
		// only through the manual F12 recovery routes (never through a real
		// book_through() success). Same idempotent-registration pattern as
		// immediately above. See BookThroughQueue::MANUAL_UNVERIFIED_OPTION and
		// PaidOrderProcessor::run_manual_unverified_followup().
		add_action( BookThroughQueue::MANUAL_UNVERIFIED_HOOK, array( $order_processor, 'run_manual_unverified_followup' ), 10 );
		if ( did_action( 'action_scheduler_init' ) ) {
			$order_processor->ensure_manual_unverified_followup_scheduled();
		} else {
			add_action( 'action_scheduler_init', array( $order_processor, 'ensure_manual_unverified_followup_scheduled' ), 20 );
		}

		$wizard = new WizardController(
			$state,
			$logger,
			$connection,
			$tokens,
			$auth_manager,
			$tax_profile,
			$mapping_proposals,
			$invoice_preflight,
			$document_naming,
			$settings,
			$dossier_profiles
		);
		$oauth_controller = new OAuthController( $settings, $state, $oauth_service, $oauth_tokens, $tokens, $connection, $logger );
		$oauth_controller->register();

		$dashboard = new Dashboard( $state, $runtime_gate, $bookthrough_queue, $order_processor );
		$help = new HelpCenter();
		$product_mappings_page = new ProductMappingsPage( $state, $product_catalogs, $product_mappings_store, $connection, $auth_manager, $tokens, $products );
		$menu = new AdminMenu( $dashboard, $wizard, $help, $settings, $product_mappings_page );
		$secure_pdf_controller = new SecurePdfController( $pdf_storage );
		$private_pdf_migrator  = new PrivatePdfMigrator( $pdf_storage );

		$menu->register();
		$dashboard->register_actions();
		$wizard->register_actions();
		$product_mappings_page->register_actions();
		$secure_pdf_controller->register();
		$private_pdf_migrator->register();
		$order_events->register();
		$order_status_box->register();
		$legacy_pdf_compat->register();
		$checkout_experience->register();
	}

	public function render_dependency_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		?>
		<div class="notice notice-error">
			<p>
				<?php
				echo esc_html__(
					'B.R.O.S. Webshop Connector for Octopus vereist WooCommerce. Activeer WooCommerce om de connector te gebruiken.',
					'bros-webshop-connector-for-octopus'
				);
				?>
			</p>
		</div>
		<?php
	}
}
