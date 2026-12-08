<?php

namespace Bros\OctopusWooFree\Admin;

use Bros\OctopusWooFree\Config\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AdminMenu {
	/** @var Dashboard */
	private $dashboard;
	/** @var WizardController */
	private $wizard;
	/** @var HelpCenter */
	private $help;
	/** @var Settings */
	private $settings;
	/** @var ProductMappingsPage */
	private $product_mappings;

	public function __construct( Dashboard $dashboard, WizardController $wizard, HelpCenter $help, Settings $settings, ProductMappingsPage $product_mappings ) {
		$this->dashboard        = $dashboard;
		$this->wizard           = $wizard;
		$this->help             = $help;
		$this->settings         = $settings;
		$this->product_mappings = $product_mappings;
	}

	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'admin_body_class', array( $this, 'admin_body_class' ) );
	}

	public function add_menu() {
		add_menu_page(
			__( 'B.R.O.S. Webshop Connector for Octopus', 'bros-webshop-connector-for-octopus' ),
			__( 'B.R.O.S. Webshop Connector', 'bros-webshop-connector-for-octopus' ),
			'manage_bros_connector_free',
			'bros-octopus-free-connector',
			array( $this, 'render_main' ),
			'dashicons-admin-links',
			56
		);

		add_submenu_page(
			'bros-octopus-free-connector',
			__( 'Start', 'bros-webshop-connector-for-octopus' ),
			__( 'Start', 'bros-webshop-connector-for-octopus' ),
			'manage_bros_connector_free',
			'bros-octopus-free-connector',
			array( $this, 'render_main' )
		);

		add_submenu_page(
			'bros-octopus-free-connector',
			__( 'Verwerking', 'bros-webshop-connector-for-octopus' ),
			__( 'Verwerking', 'bros-webshop-connector-for-octopus' ),
			'manage_bros_connector_free',
			'bros-octopus-free-processing',
			array( $this->dashboard, 'render_processing_overview' )
		);

		add_submenu_page(
			'bros-octopus-free-connector',
			__( 'Instellingen', 'bros-webshop-connector-for-octopus' ),
			__( 'Instellingen', 'bros-webshop-connector-for-octopus' ),
			'manage_bros_connector_free',
			'bros-octopus-free-settings',
			array( $this->wizard, 'render' )
		);

		/*
		 * The optional product-mappings page is not a menu item: the wizard and
		 * settings-overview.php link to it. It is a live, opt-in runtime feature
		 * (PaidOrderProcessor::process() passes the mappings to
		 * InvoiceLineBuilder::build()), so the page must stay reachable (settings-overview.php links to it
		 * as "Optioneel: productkoppelingen beheren"). It is registered under
		 * the real parent slug, exactly like every other submenu here (so it
		 * gets the identical 'octopus-connector_page_bros-octopus-free-
		 * product-mappings' hook suffix already present in
		 * enqueue_assets()/admin_body_class()'s allow-lists below - CSS/JS
		 * keep loading), then immediately unhooked from the visible $submenu
		 * global so it does not appear as a nav item, matching Phase 2B's
		 * "not in the simplified menu" intent.
		 */
		add_submenu_page(
			'bros-octopus-free-connector',
			__( 'Productkoppelingen', 'bros-webshop-connector-for-octopus' ),
			__( 'Productkoppelingen', 'bros-webshop-connector-for-octopus' ),
			'manage_bros_connector_free',
			'bros-octopus-free-product-mappings',
			array( $this->product_mappings, 'render' )
		);
		// Hidden only after WordPress' page-access check: removing it here made the page refuse access (1.0.2 fix).
		add_action(
			'admin_head',
			static function () {
				remove_submenu_page( 'bros-octopus-free-connector', 'bros-octopus-free-product-mappings' );
			}
		);

		add_submenu_page(
			'bros-octopus-free-connector',
			__( 'Help', 'bros-webshop-connector-for-octopus' ),
			__( 'Help', 'bros-webshop-connector-for-octopus' ),
			'manage_bros_connector_free',
			'bros-octopus-free-help',
			array( $this->help, 'render' )
		);


	}

	public function render_main() {
		$mode = isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : '';

		// v0.6.4: Start means start. A normal click on Start always opens
		// Step 1 (Welkom) while preserving every saved customer setting. During
		// the guided flow, mode=wizard resumes the selected/current step on the
		// same Start menu item so the customer never jumps between menu pages.
		if ( 'wizard' === $mode ) {
			$this->wizard->render();
			return;
		}

		$this->wizard->render_start();
	}

	public function admin_body_class( $classes ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$connector_pages = array(
			'bros-octopus-free-connector',
			'bros-octopus-free-settings',
			'bros-octopus-free-processing',
			'bros-octopus-free-help',
			'bros-octopus-free-product-mappings',
		);
		$is_connector_screen = in_array( $page, $connector_pages, true );
		$wizard_mode = isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : '';
		$is_wizard = 'bros-octopus-free-connector' === $page || ( 'bros-octopus-free-settings' === $page && 'wizard' === $wizard_mode );

		if ( $is_connector_screen ) {
			$classes .= ' bros-octopus-free-screen';
		}

		if ( $is_wizard ) {
			$classes .= ' bros-octopus-free-wizard-screen';
		}

		return $classes;
	}

	public function enqueue_assets( $hook_suffix ) {
		// WordPress builds a submenu hook from the (translatable) menu title, so match only
		// the fixed "_page_<slug>" end; the prefix changed with the 1.0.2 menu name.
		$allowed_pages = array(
			'bros-octopus-free-connector',
			'bros-octopus-free-settings',
			'bros-octopus-free-processing',
			'bros-octopus-free-help',
			'bros-octopus-free-product-mappings',
		);
		$allowed = false;
		foreach ( $allowed_pages as $allowed_page ) {
			$suffix = '_page_' . $allowed_page;
			if ( substr( (string) $hook_suffix, -strlen( $suffix ) ) === $suffix ) {
				$allowed = true;
				break;
			}
		}
		if ( ! $allowed ) {
			return;
		}

		wp_enqueue_style( 'bros-octopus-free-tokens', BROS_OCTOPUS_FREE_URL . 'assets/css/tokens.css', array(), BROS_OCTOPUS_FREE_VERSION );
		wp_enqueue_style( 'bros-octopus-free-admin', BROS_OCTOPUS_FREE_URL . 'assets/css/admin.css', array( 'bros-octopus-free-tokens' ), BROS_OCTOPUS_FREE_VERSION );

		// Wizard journal selection and product-mapping "unsaved" state (both self-guarding).
		wp_enqueue_script( 'bros-octopus-free-admin', BROS_OCTOPUS_FREE_URL . 'assets/js/admin.js', array(), BROS_OCTOPUS_FREE_VERSION, true );
		wp_localize_script(
			'bros-octopus-free-admin',
			'brosOctopusFreeAdmin',
			array(
				'sameJournal'   => __( 'Zelfde dagboek als verkoopfacturen', 'bros-webshop-connector-for-octopus' ),
				'chooseJournal' => __( '- Kies een verkoopdagboek -', 'bros-webshop-connector-for-octopus' ),
				'stillToSave'   => __( 'Nog opslaan', 'bros-webshop-connector-for-octopus' ),
			)
		);
	}
}
