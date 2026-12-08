<?php

namespace Bros\OctopusWooFree\Admin;

use Bros\OctopusWooFree\Config\InstallationState;
use Bros\OctopusWooFree\Config\Settings;
use Bros\OctopusWooFree\Config\DossierProfileStore;
use Bros\OctopusWooFree\Config\LanguagePreference;
use Bros\OctopusWooFree\Domain\Mapping\MappingProposalService;
use Bros\OctopusWooFree\Domain\Invoice\InvoicePreflightService;
use Bros\OctopusWooFree\Domain\Documents\DocumentNamingPolicy;
use Bros\OctopusWooFree\Domain\Runtime\TestDossierPolicy;
use Bros\OctopusWooFree\Domain\Tax\SalesVatMatrix;
use Bros\OctopusWooFree\Logging\Logger;
use Bros\OctopusWooFree\Octopus\Connection\ConnectionService;
use Bros\OctopusWooFree\Octopus\Security\EphemeralTokenStore;
use Bros\OctopusWooFree\Octopus\Security\AuthenticationManager;
use Bros\OctopusWooFree\Support\SupportCode;
use Bros\OctopusWooFree\Woo\TaxProfile;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WizardController {
	const CAPABILITY                      = 'manage_bros_connector_free';
	const FLOW_VERSION                    = '0.2.4';
	const DOSSIER_SESSION_DISPLAY_SECONDS = 600;

	/** @var InstallationState */
	private $state;

	/** @var Logger */
	private $logger;

	/** @var ConnectionService */
	private $connection;

	/** @var EphemeralTokenStore */
	private $tokens;

	/** @var AuthenticationManager */
	private $auth;

	/** @var TaxProfile */
	private $tax_profile;

	/** @var MappingProposalService */
	private $mapping_proposals;

	/** @var InvoicePreflightService */
	private $invoice_preflight;

	/** @var DocumentNamingPolicy */
	private $document_naming;

	/** @var Settings */
	private $settings;

	/** @var DossierProfileStore */
	private $dossier_profiles;

	public function __construct( InstallationState $state, Logger $logger, ConnectionService $connection, EphemeralTokenStore $tokens, AuthenticationManager $auth, TaxProfile $tax_profile, MappingProposalService $mapping_proposals, InvoicePreflightService $invoice_preflight, DocumentNamingPolicy $document_naming, Settings $settings, DossierProfileStore $dossier_profiles ) {
		$this->state             = $state;
		$this->logger            = $logger;
		$this->connection        = $connection;
		$this->tokens            = $tokens;
		$this->auth              = $auth;
		$this->tax_profile       = $tax_profile;
		$this->mapping_proposals = $mapping_proposals;
		$this->invoice_preflight = $invoice_preflight;
		$this->document_naming   = $document_naming;
		$this->settings          = $settings;
		$this->dossier_profiles  = $dossier_profiles;
	}

	public function register_actions() {
		add_action( 'admin_post_bros_octopus_free_start_installation', array( $this, 'handle_start' ) );
		add_action( 'admin_post_bros_octopus_free_choose_dossier', array( $this, 'handle_choose_dossier' ) );
		add_action( 'admin_post_bros_octopus_free_reset_connection', array( $this, 'handle_reset_connection' ) );
		add_action( 'admin_post_bros_octopus_free_continue_to_accounting_setup', array( $this, 'handle_continue_to_accounting_setup' ) );
		add_action( 'admin_post_bros_octopus_free_save_accounting_selection', array( $this, 'handle_save_accounting_selection' ) );
		add_action( 'admin_post_bros_octopus_free_refresh_journals', array( $this, 'handle_refresh_journals' ) );
		add_action( 'admin_post_bros_octopus_free_save_document_naming', array( $this, 'handle_save_document_naming' ) );
		add_action( 'admin_post_bros_octopus_free_finish_installation', array( $this, 'handle_finish_installation' ) );
		add_action( 'admin_post_bros_octopus_free_navigate', array( $this, 'handle_navigate' ) );
		/*
		 * Phase 2D cleanup: the following admin_post actions were removed here
		 * because they are provably unreachable from any current Free UI -
		 * confirmed by an exhaustive grep of the entire build tree (admin
		 * views, JS, CSS) finding zero forms/links/scripts that ever submit to
		 * them: bros_octopus_free_change_dossier, _continue_to_system_check,
		 * _choose_bookyear, _choose_journal, _reset_accounting_selection,
		 * _continue_to_mapping, _save_mapping, _reset_mapping,
		 * _refresh_accounts, _continue_to_invoice_preflight (all belonged to
		 * the old manual "mapping_setup" wizard step, which
		 * handle_navigate()'s own step whitelist already excluded before this
		 * phase - see the removed step is not one of welcome/octopus_connect/
		 * system_check/accounting_setup/invoice_preflight rendered by
		 * admin/views/wizard.php), plus bros_octopus_free_save_delivery_mode
		 * and _save_vat_check (see handle_save_delivery_mode()/
		 * handle_save_vat_check() removal notes further down this file).
		 * Their handler methods were removed together with this registration.
		 */
	}

	public function handle_start() {
		$this->guard_capability();
		check_admin_referer( 'bros_octopus_free_start_installation', 'bros_octopus_free_nonce' );

		// Phase 2D cleanup: the "vat_check_choice_present" branch that used to
		// live here was dead - admin/views/wizard.php's "welcome" step never
		// posts that field (confirmed by a tree-wide grep), so this could
		// never actually run. Removed together with the "ingebouwde B.R.O.S.
		// VAT Check" setting itself (see handle_save_vat_check() removal
		// note).
		$this->state->mark_completed( 'welcome' );
		$this->state->set_current_step( 'octopus_connect' );
		$this->clear_error();
		$this->clear_config_error();
		$this->logger->info( 'Installation wizard continued from welcome.', array( 'step' => 'octopus_connect', 'real_octopus_read_only' => true ) );

		$this->redirect_to_wizard();
	}

	public function handle_choose_dossier() {
		$this->guard_capability();
		check_admin_referer( 'bros_octopus_free_choose_dossier', 'bros_octopus_free_nonce' );

		if ( 'octopus_connect' !== $this->state->current_step() ) {
			$this->redirect_to_wizard();
		}

		$state      = $this->state->get();
		$dossiers   = isset( $state['meta']['octopus_dossiers'] ) && is_array( $state['meta']['octopus_dossiers'] ) ? $state['meta']['octopus_dossiers'] : array();
		$dossier_id = isset( $_POST['octopus_dossier_id'] ) ? absint( wp_unslash( $_POST['octopus_dossier_id'] ) ) : 0;
		$selected   = $this->find_dossier( $dossiers, $dossier_id );

		$this->clear_error();
		$this->clear_config_error();

		if ( ! $selected ) {
			$this->set_error( SupportCode::DOSSIER_SELECTION_INVALID, __( 'Kies een geldige administratie uit de lijst die Octopus heeft teruggegeven.', 'bros-webshop-connector-for-octopus' ) );
			$this->redirect_to_wizard();
		}

		$current_dossier_id = isset( $state['meta']['octopus_selected_dossier_id'] ) ? absint( $state['meta']['octopus_selected_dossier_id'] ) : 0;
		if ( $current_dossier_id > 0 && $current_dossier_id === $dossier_id ) {
			/*
			 * Page 2 always shows the current administration in the same selector.
			 * Reconfirming that same choice must never erase bookyear, journal or
			 * mappings. It is a no-op from an accounting point of view.
			 */
			$this->state->set_meta( 'octopus_selected_dossier_label', $selected['label'] );
			$this->state->set_meta( 'octopus_selected_dossier_vat', $selected['vat_nr'] );
			$this->state->set_meta( 'octopus_selected_dossier_city', $selected['city'] );
			$this->state->mark_completed( 'octopus_account_dossier' );
			$advanced = $this->advance_from_system_check_if_ready();
			$this->logger->info( 'Existing Octopus administration reconfirmed without resetting downstream settings; wizard advanced automatically past the system check.', array( 'dossier_id' => $dossier_id, 'octopus_write' => false, 'system_check_passed' => $advanced ) );
			$this->redirect_to_wizard();
		}

		$auth_token = $this->auth->access_token();
		if ( '' === $auth_token ) {
			// Use the same fail-closed recovery as an explicit HTTP 401 from
			// ConnectToDossier. A missing/failed account token must never leave
			// stale dossier/session state behind or keep the administration chooser
			// visible as if the account were still authenticated. Saved per-dossier
			// profiles are intentionally preserved by clear_connection_state().
			$this->fall_back_to_account_login( __( 'De veilige Octopus-verbinding moet opnieuw worden bevestigd. Je opgeslagen instellingen blijven bewaard en je gaat daarna verder waar je was.', 'bros-webshop-connector-for-octopus' ), 0 );
		}

		$connect_result = $this->connection->connect_dossier( $dossier_id, $auth_token, 1 );
		if ( empty( $connect_result['ok'] ) && isset( $connect_result['status'] ) && 401 === (int) $connect_result['status'] && $this->auth->has_oauth_connection() ) {
			$auth_token = $this->auth->access_token( true );
			if ( '' !== $auth_token ) {
				$connect_result = $this->connection->connect_dossier( $dossier_id, $auth_token, 1 );
			}
		}
		if ( empty( $connect_result['ok'] ) ) {
			if ( 401 === (int) $connect_result['status'] ) {
				// Octopus rejected the account session while OPENING the dossier.
				// A locally present token is never proof of a valid session; the
				// 401 is authoritative. Reset the temporary auth state and offer a
				// clean re-login instead of leaving the wizard stuck on
				// "login geslaagd / kies administratie" (the v0.3.9 dead-end).
				//
				// BROS FIX (v0.4.3): veilige 401-diagnose loggen. Alleen aantallen,
				// geen cookienamen/-waarden, en de keys bevatten bewust niet het
				// woord "cookie" (anders redigeert Redactor ze). Zo is bij de
				// volgende test zichtbaar of er sessiestatus meegestuurd/bewaard
				// was toen de 401 optrad.
				$session_debug = isset( $connect_result['session_state_debug'] ) && is_array( $connect_result['session_state_debug'] ) ? $connect_result['session_state_debug'] : array();
				$this->logger->warning(
					'Octopus returned HTTP 401 while opening dossier; session state diagnostics (counts only).',
					array(
						'dossier_id'                 => $dossier_id,
						'support_code'               => SupportCode::AUTH_SESSION_EXPIRED,
						'session_state_sent_count'   => isset( $session_debug['session_state_sent_count'] ) ? (int) $session_debug['session_state_sent_count'] : 0,
						'session_state_stored_count' => isset( $session_debug['session_state_stored_count'] ) ? (int) $session_debug['session_state_stored_count'] : 0,
					)
				);
				$this->fall_back_to_account_login( __( 'De veilige Octopus-verbinding moet opnieuw worden bevestigd. Je opgeslagen instellingen blijven bewaard en je gaat daarna verder waar je was.', 'bros-webshop-connector-for-octopus' ), 401 );
			}
			/* translators: 1: Octopus dossier ID, 2: HTTP status code. */
			$message = sprintf( __( 'Octopus kon dossier %1$d niet openen (HTTP %2$d).', 'bros-webshop-connector-for-octopus' ), $dossier_id, (int) $connect_result['status'] );
			if ( ! empty( $connect_result['message'] ) ) {
				$message .= ' ' . sanitize_text_field( $connect_result['message'] );
			}
			$this->set_error( SupportCode::DOSSIER_CONNECT_FAILED, $message );
			$this->logger->warning( 'Octopus dossier connection failed.', array( 'dossier_id' => $dossier_id, 'status' => (int) $connect_result['status'], 'support_code' => SupportCode::DOSSIER_CONNECT_FAILED ) );
			$this->redirect_to_wizard();
		}

		if ( ! $this->tokens->put_dossier_token( $connect_result['dossier_token'] ) ) {
			$this->set_error( SupportCode::DOSSIER_TOKEN_STORAGE_FAILED, __( 'Het dossier is geopend, maar de tijdelijke beveiligde dossiersessie kon niet lokaal worden bewaard.', 'bros-webshop-connector-for-octopus' ) );
			$this->logger->error( 'Encrypted transient storage for dossier token failed.', array( 'dossier_id' => $dossier_id, 'support_code' => SupportCode::DOSSIER_TOKEN_STORAGE_FAILED ) );
			$this->redirect_to_wizard();
		}

		$bookyears_result = $this->connection->get_bookyears( $dossier_id, $connect_result['dossier_token'] );
		if ( empty( $bookyears_result['ok'] ) ) {
			if ( 401 === (int) $bookyears_result['status'] ) {
				// Session expired between opening the dossier and reading its
				// bookyears: treat it as an authentication reset, not a bookyear
				// read error, so the user is never stuck without a login form.
				$this->fall_back_to_account_login( __( 'De veilige Octopus-verbinding moet opnieuw worden bevestigd. Je opgeslagen instellingen blijven bewaard en je gaat daarna verder waar je was.', 'bros-webshop-connector-for-octopus' ), 401 );
			}
			$this->tokens->clear_dossier_token();
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$message = sprintf( __( 'De administratie is geopend, maar de boekjaren konden niet veilig worden gecontroleerd (HTTP %d).', 'bros-webshop-connector-for-octopus' ), (int) $bookyears_result['status'] );
			if ( ! empty( $bookyears_result['message'] ) ) {
				$message .= ' ' . sanitize_text_field( $bookyears_result['message'] );
			}
			$this->set_error( SupportCode::BOOKYEARS_READ_FAILED, $message );
			$this->logger->warning( 'Octopus bookyears read failed after dossier connection.', array( 'dossier_id' => $dossier_id, 'status' => (int) $bookyears_result['status'], 'support_code' => SupportCode::BOOKYEARS_READ_FAILED ) );
			$this->redirect_to_wizard();
		}

		$this->state->set_meta( 'octopus_selected_dossier_id', $dossier_id );
		// Selecting/reconnecting a dossier never implicitly arms writes. The
		// administrator must deliberately re-enable the controlled runtime
		// for this exact dossier in Step 6.
		$this->disable_test_runtime_settings();
		$this->state->set_meta( 'octopus_selected_dossier_label', $selected['label'] );
		$this->state->set_meta( 'octopus_selected_dossier_vat', $selected['vat_nr'] );
		$this->state->set_meta( 'octopus_selected_dossier_city', $selected['city'] );
		$this->state->set_meta( 'octopus_previous_dossier_id', $dossier_id );
		$this->state->set_meta( 'octopus_previous_dossier_label', $selected['label'] );
		$this->state->set_meta( 'octopus_previous_dossier_vat', $selected['vat_nr'] );
		$this->state->set_meta( 'octopus_previous_dossier_city', $selected['city'] );
		$this->state->set_meta( 'octopus_bookyears', $bookyears_result['bookyears'] );
		$this->state->set_meta( 'octopus_selected_bookyear_id', 0 );
		$this->state->set_meta( 'octopus_selected_bookyear_label', '' );
		$this->state->set_meta( 'octopus_pending_bookyear_id', 0 );
		$this->state->set_meta( 'octopus_journals', array() );
		$this->state->set_meta( 'octopus_journals_by_bookyear', array() );
		$this->state->set_meta( 'octopus_selected_journal_key', '' );
		$this->state->set_meta( 'octopus_selected_journal_name', '' );
		$this->state->set_meta( 'octopus_selected_credit_journal_key', '' );
		$this->state->set_meta( 'octopus_selected_credit_journal_name', '' );
		$this->state->set_meta( 'octopus_credit_journal_same_as_sales', true );
		$session_started_at = time();
		$this->state->set_meta( 'octopus_connected_at', current_time( 'mysql', true ) );
		$this->state->set_meta( 'octopus_dossier_session_started_at', $session_started_at );
		$this->state->set_meta( 'octopus_dossier_session_expires_at', $session_started_at + self::DOSSIER_SESSION_DISPLAY_SECONDS );
		$this->state->set_meta( 'octopus_dossier_session_refreshed_at', '' );
		$profile_restored = $this->restore_dossier_profile( $dossier_id, $bookyears_result['bookyears'], $connect_result['dossier_token'] );
		if ( 'auth_expired' === $profile_restored ) {
			// The session expired while restoring the saved dossier context. Reset
			// auth cleanly; the saved per-dossier profile stays intact for the next
			// successful login.
			$this->fall_back_to_account_login( __( 'De veilige Octopus-verbinding moet opnieuw worden bevestigd. Je opgeslagen instellingen blijven bewaard en je gaat daarna verder waar je was.', 'bros-webshop-connector-for-octopus' ), 401 );
		}
		$this->state->mark_completed( 'octopus_account_dossier' );
		$advanced = $this->advance_from_system_check_if_ready();
		$this->logger->info( 'Real Octopus dossier connected and bookyears read; wizard advanced automatically past the system check.', array( 'dossier_id' => $dossier_id, 'bookyear_count' => count( $bookyears_result['bookyears'] ), 'read_only' => true, 'profile_restored' => ! empty( $profile_restored ), 'system_check_passed' => $advanced ) );

		$this->redirect_to_wizard();
	}

	public function handle_reset_connection() {
		$this->guard_capability();
		check_admin_referer( 'bros_octopus_free_reset_connection', 'bros_octopus_free_nonce' );

		/*
		 * Remember the last confirmed administration as a non-secret hint. After
		 * the customer signs in again, Step 2 can immediately recognise and
		 * preselect that administration when the new Octopus connection still has
		 * access to it. This is not authentication data and it never proves which
		 * Octopus user signed in.
		 */
		$state = $this->state->get();
		$meta  = isset( $state['meta'] ) && is_array( $state['meta'] ) ? $state['meta'] : array();
		$previous_dossier_id = isset( $meta['octopus_selected_dossier_id'] ) ? absint( $meta['octopus_selected_dossier_id'] ) : 0;
		if ( $previous_dossier_id > 0 ) {
			$this->state->set_meta( 'octopus_previous_dossier_id', $previous_dossier_id );
			$this->state->set_meta( 'octopus_previous_dossier_label', isset( $meta['octopus_selected_dossier_label'] ) ? sanitize_text_field( (string) $meta['octopus_selected_dossier_label'] ) : '' );
			$this->state->set_meta( 'octopus_previous_dossier_vat', isset( $meta['octopus_selected_dossier_vat'] ) ? sanitize_text_field( (string) $meta['octopus_selected_dossier_vat'] ) : '' );
			$this->state->set_meta( 'octopus_previous_dossier_city', isset( $meta['octopus_selected_dossier_city'] ) ? sanitize_text_field( (string) $meta['octopus_selected_dossier_city'] ) : '' );
		}

		$this->auth->clear_all();
		// Do not erase the administrator's explicit v0.3.5 test toggles here.
		// With no selected dossier RuntimeGate blocks writes anyway; selecting a
		// non-development dossier still disables test processing below.
		$this->clear_connection_state();
		$this->clear_error();
		$this->clear_config_error();
		$this->state->set_current_step( 'octopus_connect' );
		$this->logger->info( 'Octopus connection reset; previous administration kept only as a recognition hint.', array( 'previous_dossier_id' => $previous_dossier_id, 'credentials_stored' => false ) );
		$this->redirect_to_wizard();
	}

	// Phase 2D cleanup: handle_change_dossier() (admin_post action
	// bros_octopus_free_change_dossier) was removed here - a tree-wide grep
	// confirmed no admin view, script or stylesheet ever submits to that
	// action, so it was unreachable dead code.

	private function fall_back_to_account_login( $message, $status ) {
		/*
		 * A genuinely expired OAuth connection may require a fresh login, but it
		 * must never punish a customer who took time to read the wizard. Keep the
		 * selected administration and all confirmed bookkeeping choices. Only the
		 * authentication/session layer is cleared. The OAuth callback preserves the
		 * current wizard step and the next Octopus read reopens the dossier.
		 */
		$current_step = $this->state->current_step();
		$this->auth->clear_all();
		$this->state->set_meta( 'octopus_authenticated', false );
		$this->state->set_meta( 'octopus_auth_method', '' );
		$this->state->set_meta( 'octopus_dossiers', array() );
		$this->state->set_meta( 'octopus_dossier_session_started_at', 0 );
		$this->state->set_meta( 'octopus_dossier_session_expires_at', 0 );
		$this->state->set_meta( 'octopus_dossier_session_refreshed_at', '' );
		$this->state->set_meta( 'oauth_resume_step', $current_step );
		$this->set_error( SupportCode::AUTH_SESSION_EXPIRED, $message );

		// Step 4 and Step 5 have their own customer-facing recovery panels. Mirror
		// the authentication problem there as well so a full OAuth re-login can be
		// started without sending the customer back to Step 2.
		if ( 'accounting_setup' === $current_step ) {
			$this->set_config_error( SupportCode::DOSSIER_SESSION_EXPIRED, $message );
		} elseif ( 'mapping_setup' === $current_step ) {
			$this->set_mapping_error( SupportCode::MAPPING_SESSION_EXPIRED, $message );
		}

		$this->logger->info( 'Octopus account session invalid; authentication cleared while wizard choices and current step were preserved.', array( 'status' => (int) $status, 'resume_step' => $current_step ) );
		$this->redirect_to_wizard();
	}


	/**
	 * Ensure Step 2 has a fresh administration list whenever a valid OAuth
	 * connection already exists but the list is missing from installation state.
	 *
	 * The OAuth callback normally stores this list. This recovery path is needed
	 * for upgrade/re-entry states where the encrypted OAuth connection survives
	 * while the transient wizard dossier list does not. Existing dossier,
	 * bookyear, journal and mapping choices are intentionally preserved.
	 */
	private function ensure_step2_dossiers() {
		$state    = $this->state->get();
		$dossiers = isset( $state['meta']['octopus_dossiers'] ) && is_array( $state['meta']['octopus_dossiers'] ) ? $state['meta']['octopus_dossiers'] : array();

		if ( ! empty( $dossiers ) ) {
			return;
		}

		$auth_token = $this->auth->access_token();
		if ( '' === $auth_token ) {
			$this->fall_back_to_account_login(
				__( 'De veilige Octopus-verbinding moet opnieuw worden bevestigd. Je opgeslagen instellingen blijven bewaard en daarna kun je hier verder met je administratiekeuze.', 'bros-webshop-connector-for-octopus' ),
				0
			);
		}

		$dossier_result = $this->connection->list_dossiers( $auth_token );

		if (
			( empty( $dossier_result['ok'] ) || empty( $dossier_result['dossiers'] ) )
			&& isset( $dossier_result['status'] )
			&& 401 === (int) $dossier_result['status']
			&& $this->auth->has_oauth_connection()
		) {
			$auth_token = $this->auth->access_token( true );
			if ( '' !== $auth_token ) {
				$dossier_result = $this->connection->list_dossiers( $auth_token );
			}
		}

		if ( empty( $dossier_result['ok'] ) || empty( $dossier_result['dossiers'] ) ) {
			$status = isset( $dossier_result['status'] ) ? (int) $dossier_result['status'] : 0;
			$this->fall_back_to_account_login(
				__( 'De veilige Octopus-verbinding moet opnieuw worden bevestigd. Je opgeslagen instellingen blijven bewaard en daarna kun je hier verder met je administratiekeuze.', 'bros-webshop-connector-for-octopus' ),
				$status
			);
		}

		$this->state->set_meta( 'octopus_authenticated', true );
		$this->state->set_meta( 'octopus_dossiers', $dossier_result['dossiers'] );
		$this->state->set_meta( 'octopus_connection_error', array() );

		$this->logger->info(
			'Step 2 administration list restored from existing OAuth connection.',
			array(
				'dossier_count'      => count( $dossier_result['dossiers'] ),
				'credentials_stored' => false,
				'octopus_write'      => false,
			)
		);
	}

	// Phase 2D cleanup: reset_dossier_selection_keep_auth() was removed here -
	// its only caller was the dead handle_change_dossier() removed above.

	private function disable_test_runtime_settings() {
		$this->settings->set( 'test_order_processing_enabled', false );
		$this->settings->set( 'test_bookthrough_enabled', false );
		$this->settings->set( 'test_b2c_delivery_enabled', false );
		$this->settings->set( 'test_peppol_delivery_enabled', false );
		$this->settings->set( 'test_write_dossier_id', 0 );
	}

	// Phase 2D cleanup: handle_continue_to_system_check() was removed here -
	// handle_choose_dossier() already calls advance_from_system_check_if_ready()
	// directly, so the wizard reaches/leaves 'system_check' automatically and
	// no admin view ever submits to bros_octopus_free_continue_to_system_check
	// (confirmed by a tree-wide grep).

	public function handle_continue_to_accounting_setup() {
		$this->guard_capability();
		check_admin_referer( 'bros_octopus_free_continue_to_accounting_setup', 'bros_octopus_free_nonce' );

		$state = $this->state->get();
		if ( empty( $state['meta']['octopus_selected_dossier_id'] ) ) {
			$this->set_error( SupportCode::DOSSIER_SELECTION_INVALID, __( 'Kies en open eerst een Octopus-dossier.', 'bros-webshop-connector-for-octopus' ) );
			$this->state->set_current_step( 'octopus_connect' );
			$this->redirect_to_wizard();
		}

		$advanced = $this->advance_from_system_check_if_ready();
		$this->logger->info( 'Wizard advanced past the automatic system check to bookyear/journal setup.', array( 'step' => 'accounting_setup', 'dossier_id' => absint( $state['meta']['octopus_selected_dossier_id'] ), 'system_check_passed' => $advanced ) );

		$this->redirect_to_wizard();
	}

	/**
	 * The technical system check (PHP/WooCommerce version, HTTPS, background
	 * tasks, ...) is never its own interactive Free wizard step. It always runs
	 * automatically as part of the flow: on success the wizard moves straight
	 * into bookyear/journal setup, on failure it stops with a clear message and
	 * the administrator stays on the (non-interactive) system-check screen
	 * until every blocking point is resolved.
	 */
	private function advance_from_system_check_if_ready() {
		if ( ! SystemStatus::requirements_pass() ) {
			$this->state->set_current_step( 'system_check' );
			return false;
		}

		$this->clear_config_error();
		$this->state->set_current_step( 'accounting_setup' );

		/*
		 * Unambiguous choices may be preselected, but the customer still sees
		 * the bookyear/journal step and confirms the result before the
		 * automatic BE-21% mapping is resolved.
		 */
		$this->prepare_accounting_choices();
		$this->try_auto_bookyear_and_journal();

		return true;
	}

	/**
	 * Step 4 is deliberately a single customer screen: bookyear and sales
	 * journal are chosen together. Octopus reads happen in the background.
	 */
	public function handle_save_accounting_selection() {
		$this->guard_capability();
		check_admin_referer( 'bros_octopus_free_save_accounting_selection', 'bros_octopus_free_nonce' );

		if ( 'accounting_setup' !== $this->state->current_step() ) {
			$this->redirect_to_wizard();
		}

		$this->clear_config_error();
		$state       = $this->state->get();
		$bookyears   = isset( $state['meta']['octopus_bookyears'] ) && is_array( $state['meta']['octopus_bookyears'] ) ? $state['meta']['octopus_bookyears'] : array();
		$bookyear_id = isset( $_POST['octopus_bookyear_id'] ) ? absint( wp_unslash( $_POST['octopus_bookyear_id'] ) ) : 0;
		$journal_key = isset( $_POST['octopus_journal_key'] ) ? sanitize_text_field( wp_unslash( $_POST['octopus_journal_key'] ) ) : '';
		$credit_choice = isset( $_POST['octopus_credit_journal_key'] ) ? sanitize_text_field( wp_unslash( $_POST['octopus_credit_journal_key'] ) ) : '__same__';
		$bookyear    = $this->find_bookyear( $bookyears, $bookyear_id );

		if ( ! $bookyear || ! empty( $bookyear['closed'] ) ) {
			$this->set_config_error( SupportCode::BOOKYEAR_SELECTION_INVALID, __( 'Kies een open boekjaar uit de lijst.', 'bros-webshop-connector-for-octopus' ) );
			$this->redirect_to_wizard();
		}

		$choices = isset( $state['meta']['octopus_journals_by_bookyear'] ) && is_array( $state['meta']['octopus_journals_by_bookyear'] ) ? $state['meta']['octopus_journals_by_bookyear'] : array();
		if ( empty( $choices[ $bookyear_id ] ) ) {
			$this->prepare_accounting_choices( true );
			$state   = $this->state->get();
			$choices = isset( $state['meta']['octopus_journals_by_bookyear'] ) && is_array( $state['meta']['octopus_journals_by_bookyear'] ) ? $state['meta']['octopus_journals_by_bookyear'] : array();
		}

		$journals = isset( $choices[ $bookyear_id ] ) && is_array( $choices[ $bookyear_id ] ) ? $choices[ $bookyear_id ] : array();
		$journal  = $this->find_journal( $journals, $journal_key );
		$credit_same_as_sales = '__same__' === $credit_choice || '' === $credit_choice;
		$credit_journal = $credit_same_as_sales ? $journal : $this->find_journal( $journals, $credit_choice );

		// Free has a fixed single-sales-journal + single-credit-journal design:
		// there is no batch book-through across multiple journals like Paid, so
		// the "Decimalen eenheidsprijs" and "gebundeld doorboeken" one-time Paid
		// safety confirmations do not apply here and are silently pre-satisfied
		// instead of being shown to the merchant as checkboxes.
		$unit_price_confirmed = true;
		$batch_scope_confirmed = true;

		if ( ! $journal || empty( $journal['eligible'] ) ) {
			$this->set_config_error( SupportCode::JOURNAL_SELECTION_INVALID, __( 'Kies een open verkoopdagboek uit de lijst.', 'bros-webshop-connector-for-octopus' ) );
			$this->redirect_to_wizard();
		}
		if ( ! $credit_journal || empty( $credit_journal['eligible'] ) ) {
			$this->set_config_error( SupportCode::JOURNAL_SELECTION_INVALID, __( 'Kies voor creditnota’s hetzelfde verkoopdagboek of een ander open verkoopdagboek dat Octopus heeft teruggegeven.', 'bros-webshop-connector-for-octopus' ) );
			$this->redirect_to_wizard();
		}

		$old_bookyear = isset( $state['meta']['octopus_selected_bookyear_id'] ) ? absint( $state['meta']['octopus_selected_bookyear_id'] ) : 0;
		$old_journal  = isset( $state['meta']['octopus_selected_journal_key'] ) ? sanitize_text_field( (string) $state['meta']['octopus_selected_journal_key'] ) : '';
		$changed      = $old_bookyear !== $bookyear_id || $old_journal !== (string) $journal['key'];

		if ( $changed ) {
			$this->clear_mapping_state();
		}
		$this->state->set_meta( 'octopus_selected_bookyear_id', $bookyear_id );
		$this->state->set_meta( 'octopus_selected_bookyear_label', $this->bookyear_label( $bookyear ) );
		$this->state->set_meta( 'octopus_pending_bookyear_id', 0 );
		$this->state->set_meta( 'octopus_journals', $journals );
		$this->state->set_meta( 'octopus_bookyear_auto_selected', false );
		$this->store_selected_journal( $journal, false, false );
		$this->state->set_meta( 'octopus_selected_credit_journal_key', strtoupper( sanitize_text_field( (string) $credit_journal['key'] ) ) );
		$this->state->set_meta( 'octopus_selected_credit_journal_name', isset( $credit_journal['name'] ) ? sanitize_text_field( (string) $credit_journal['name'] ) : '' );
		$this->state->set_meta( 'octopus_credit_journal_same_as_sales', (bool) $credit_same_as_sales );
		$this->state->set_meta( 'octopus_unit_price_4dp_confirmed', $unit_price_confirmed );
		$this->state->set_meta( 'octopus_batch_journal_scope_confirmed', $batch_scope_confirmed );
		$this->state->set_meta( 'octopus_journal_safety_confirmed_at', current_time( 'mysql', true ) );
		$this->save_current_dossier_profile();

		// No mapping_setup screen in Free: resolve the BE-21% accounting mapping
		// automatically. If it cannot be determined safely, the wizard genuinely
		// stops here (stays on this step, nothing saved beyond the journal
		// choice above, Finish stays unreachable) instead of continuing.
		if ( ! $this->resolve_automatic_mapping() ) {
			$this->logger->warning( 'Automatic BE 21% mapping could not be resolved safely; wizard stopped on the bookyear/journal step.', array( 'bookyear_id' => $bookyear_id, 'journal_key' => (string) $journal['key'], 'credit_journal_key' => (string) $credit_journal['key'], 'credit_same_as_sales' => $credit_same_as_sales, 'octopus_write' => false ) );
			$this->redirect_to_wizard();
		}

		$this->refresh_selected_journal_numbering();
		$this->state->set_current_step( 'invoice_preflight' );
		$this->logger->info( 'Bookyear, sales journal and credit-note journal confirmed; automatic BE 21% mapping resolved without a separate screen.', array( 'bookyear_id' => $bookyear_id, 'journal_key' => (string) $journal['key'], 'credit_journal_key' => (string) $credit_journal['key'], 'credit_same_as_sales' => $credit_same_as_sales, 'changed' => $changed, 'octopus_write' => false ) );
		$this->redirect_to_wizard();
	}

	/**
	 * Resolve the Free BE-21% accounting mapping automatically, with no wizard
	 * screen and no manual btw-code/rekening choice. Free only ever supports a
	 * single clean 21% Belgian rate (see Phase 2A's
	 * InvoiceLineBuilder::validate_free_single_rate() runtime guard). If Octopus
	 * does not expose an unambiguous, existing 21% sales VAT code with a linked
	 * sales account for the WooCommerce base tax rate, this is a genuine stop:
	 * nothing is saved and the wizard cannot reach Finish.
	 */
	private function resolve_automatic_mapping() {
		if ( ! $this->ensure_mapping_data() ) {
			$state = $this->state->get();
			$error = isset( $state['meta']['octopus_mapping_error'] ) && is_array( $state['meta']['octopus_mapping_error'] ) ? $state['meta']['octopus_mapping_error'] : array();
			$this->set_config_error(
				isset( $error['code'] ) ? $error['code'] : SupportCode::MAPPING_SELECTION_INVALID,
				isset( $error['message'] ) && '' !== $error['message'] ? $error['message'] : __( 'De boekhoudinstellingen konden niet automatisch worden bepaald.', 'bros-webshop-connector-for-octopus' )
			);
			return false;
		}

		$state     = $this->state->get();
		$profiles  = isset( $state['meta']['woo_tax_profiles'] ) && is_array( $state['meta']['woo_tax_profiles'] ) ? $state['meta']['woo_tax_profiles'] : array();
		$vat_codes = isset( $state['meta']['octopus_vat_codes'] ) && is_array( $state['meta']['octopus_vat_codes'] ) ? $state['meta']['octopus_vat_codes'] : array();
		$accounts  = isset( $state['meta']['octopus_accounts'] ) && is_array( $state['meta']['octopus_accounts'] ) ? $state['meta']['octopus_accounts'] : array();
		$proposals = isset( $state['meta']['mapping_proposals'] ) && is_array( $state['meta']['mapping_proposals'] ) ? $state['meta']['mapping_proposals'] : $this->mapping_proposals->propose( $profiles, $vat_codes, $accounts );

		/*
		 * Free is Belgium-only (see InvoiceLineBuilder::validate_free_single_rate()
		 * and the resolve_order_country() runtime guard in PaidOrderProcessor),
		 * so the automatic mapping must check the Belgian (BE) WooCommerce
		 * Standard rate specifically -- not "whichever rate happens to match
		 * this store's configured base location" (TaxProfile::is_base_rate).
		 * Those two usually coincide, but they are not the same question, and
		 * diverge for a store whose WooCommerce base location isn't literally
		 * set to Belgium even though a correct BE Standard rate exists. Free
		 * has no use for other countries' Standard rates (DE, GB, NL, ...)
		 * appearing in the same tax table -- their presence must never block
		 * this check. TaxProfile.php itself, and its is_base_rate meaning for
		 * any other caller, is intentionally left untouched.
		 */
		$base_profiles = array_values(
			array_filter(
				$profiles,
				static function ( $profile ) {
					return is_array( $profile )
						&& isset( $profile['class_slug'] ) && '' === $profile['class_slug']
						&& isset( $profile['countries'] ) && is_array( $profile['countries'] )
						&& in_array( 'BE', $profile['countries'], true );
				}
			)
		);

		if ( empty( $base_profiles ) ) {
			$this->set_config_error( SupportCode::MAPPING_SELECTION_INVALID, __( 'Controleer je Belgische btw-instelling. De connector verwerkt uitsluitend Belgische verkopen met 21% btw. Ga naar WooCommerce → Instellingen → Belasting → Standaardtarieven en controleer of er een regel bestaat met landcode BE en tarief 21,0000%. Andere landtarieven hoef je niet te verwijderen.', 'bros-webshop-connector-for-octopus' ) );
			return false;
		}

		$saved = array();
		foreach ( $base_profiles as $profile ) {
			$rate = isset( $profile['rate'] ) ? (float) $profile['rate'] : 0.0;
			if ( abs( $rate - 21.0 ) > 0.01 ) {
				// Free only supports the Belgian 21% standard rate.
				$this->set_config_error( SupportCode::MAPPING_SELECTION_INVALID, __( 'Je Belgische (BE) WooCommerce-standaard-btw-tarief staat niet op 21%. De connector verwerkt uitsluitend Belgische verkopen met 21% btw. Ga naar WooCommerce → Instellingen → Belasting → Standaardtarieven en pas het BE-tarief aan naar 21,0000%.', 'bros-webshop-connector-for-octopus' ) );
				return false;
			}

			$id       = sanitize_key( (string) $profile['id'] );
			$proposal = isset( $proposals[ $id ] ) && is_array( $proposals[ $id ] ) ? $proposals[ $id ] : array();
			if ( empty( $proposal['safe'] ) || empty( $proposal['vat_code'] ) || empty( $proposal['account_number'] ) ) {
				$this->set_config_error( SupportCode::MAPPING_SELECTION_INVALID, __( 'B.R.O.S. kon in Octopus geen eenduidige, bestaande 21%-verkoop-btw-code met gekoppelde verkooprekening vinden. Vraag je boekhouder/accountant dit dossier te controleren en probeer daarna opnieuw.', 'bros-webshop-connector-for-octopus' ) );
				return false;
			}

			$saved[ $id ] = array(
				'profile_id'            => $id,
				'class_slug'            => isset( $profile['class_slug'] ) ? sanitize_title( (string) $profile['class_slug'] ) : '',
				'class_label'           => isset( $profile['class_label'] ) ? sanitize_text_field( (string) $profile['class_label'] ) : '',
				'rate'                  => $rate,
				'vat_code'              => (string) $proposal['vat_code'],
				'account_number'        => absint( $proposal['account_number'] ),
				'nl_b2c_account_number' => 0,
				'is_base_rate'          => true,
				'countries'             => isset( $profile['countries'] ) && is_array( $profile['countries'] ) ? array_values( array_filter( array_map( 'sanitize_text_field', $profile['countries'] ) ) ) : array(),
			);
		}

		$this->state->set_meta( 'accounting_mapping', $saved );
		$this->state->set_meta( 'mapping_edit_draft', array() );
		$this->state->set_meta( 'eu_b2c_account_rules', array() );
		$this->state->set_meta( 'eu_b2c_oss_rules', array() );
		$this->state->set_meta( 'non_eu_export_account_rules', array() );
		$this->state->set_meta( 'nl_b2c_mode', 'be_threshold' );
		$this->state->set_meta( 'nl_b2b_service_vat_code', '' );
		$this->state->set_meta( 'non_eu_export_vat_code', '' );
		$this->state->set_meta( 'non_eu_export_account_number', 0 );
		$this->state->set_meta( 'sales_vat_matrix_status', SalesVatMatrix::inspect( $vat_codes, $accounts ) );
		$this->state->set_meta( 'accounting_mapping_confirmed_at', current_time( 'mysql', true ) );
		$this->clear_config_error();
		$this->state->mark_completed( 'accounting_mapping' );
		$this->save_current_dossier_profile();
		$this->logger->info( 'Automatic BE 21% accounting mapping resolved without a wizard screen.', array( 'mapping_rows' => count( $saved ), 'octopus_write' => false ) );
		return true;
	}


	/**
	 * Refresh the current Octopus bookyears and sales journals read-only.
	 *
	 * RC25: Step 4 used to refresh only journals while reusing the permanently
	 * stored bookyear snapshot. That meant bookyears created or changed later in
	 * Octopus never appeared until the dossier was re-opened. Refresh the source
	 * list first, preserve a still-valid selection, and then rebuild the journal
	 * choices from that fresh list.
	 */
	public function handle_refresh_journals() {
		$this->guard_capability();
		check_admin_referer( 'bros_octopus_free_refresh_journals', 'bros_octopus_free_nonce' );
		if ( 'accounting_setup' !== $this->state->current_step() ) {
			$this->redirect_to_wizard();
		}

		$this->clear_config_error();
		$state      = $this->state->get();
		$dossier_id = isset( $state['meta']['octopus_selected_dossier_id'] ) ? absint( $state['meta']['octopus_selected_dossier_id'] ) : 0;
		if ( $dossier_id <= 0 ) {
			$this->set_config_error( SupportCode::DOSSIER_SELECTION_INVALID, __( 'Kies en open eerst een Octopus-dossier voordat je boekjaren en dagboeken vernieuwt.', 'bros-webshop-connector-for-octopus' ) );
			$this->redirect_to_wizard();
		}

		$bookyears_result = $this->read_with_dossier_session(
			$dossier_id,
			function ( $dossier_token ) use ( $dossier_id ) {
				return $this->connection->get_bookyears( $dossier_id, $dossier_token );
			}
		);
		if ( empty( $bookyears_result['ok'] ) ) {
			$status = isset( $bookyears_result['status'] ) ? (int) $bookyears_result['status'] : 0;
			if ( ! empty( $bookyears_result['auth_required'] ) || 401 === $status ) {
				$this->set_config_error( SupportCode::DOSSIER_SESSION_EXPIRED, __( 'De veilige Octopus-verbinding kon niet automatisch worden vernieuwd. Je keuzes blijven bewaard. Vernieuw de verbinding en probeer daarna opnieuw.', 'bros-webshop-connector-for-octopus' ) );
			} else {
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				$message = sprintf( __( 'De Octopus-boekjaren konden niet opnieuw veilig worden opgehaald (HTTP %d).', 'bros-webshop-connector-for-octopus' ), $status );
				if ( ! empty( $bookyears_result['message'] ) ) {
					$message .= ' ' . sanitize_text_field( (string) $bookyears_result['message'] );
				}
				$this->set_config_error( SupportCode::BOOKYEARS_READ_FAILED, $message );
			}
			$this->logger->warning( 'Octopus bookyears refresh failed from accounting setup.', array( 'dossier_id' => $dossier_id, 'status' => $status, 'support_code' => SupportCode::BOOKYEARS_READ_FAILED, 'octopus_write' => false ) );
			$this->redirect_to_wizard();
		}

		$bookyears = isset( $bookyears_result['bookyears'] ) && is_array( $bookyears_result['bookyears'] ) ? $bookyears_result['bookyears'] : array();
		$selected_bookyear_id = isset( $state['meta']['octopus_selected_bookyear_id'] ) ? absint( $state['meta']['octopus_selected_bookyear_id'] ) : 0;
		$selected_bookyear    = $selected_bookyear_id > 0 ? $this->find_bookyear( $bookyears, $selected_bookyear_id ) : null;

		$this->state->set_meta( 'octopus_bookyears', $bookyears );
		$this->state->set_meta( 'octopus_journals_by_bookyear', array() );

		if ( $selected_bookyear_id > 0 && ( ! $selected_bookyear || ! empty( $selected_bookyear['closed'] ) ) ) {
			// Never silently keep a selection that Octopus no longer exposes as an
			// open bookyear. Preserve unrelated dossier/OAuth/licence settings, but
			// force Step 4 to be confirmed again.
			$this->state->set_meta( 'octopus_selected_bookyear_id', 0 );
			$this->state->set_meta( 'octopus_selected_bookyear_label', '' );
			$this->state->set_meta( 'octopus_pending_bookyear_id', 0 );
			$this->state->set_meta( 'octopus_journals', array() );
			$this->state->set_meta( 'octopus_selected_journal_key', '' );
			$this->state->set_meta( 'octopus_selected_journal_name', '' );
			$this->state->set_meta( 'octopus_selected_credit_journal_key', '' );
			$this->state->set_meta( 'octopus_selected_credit_journal_name', '' );
			$this->state->set_meta( 'octopus_credit_journal_same_as_sales', true );
			$this->clear_mapping_state();
			$this->set_config_error( SupportCode::BOOKYEAR_SELECTION_INVALID, __( 'De eerder gekozen boekjaarselectie is niet meer als open boekjaar beschikbaar in Octopus. Kies opnieuw een boekjaar en dagboek.', 'bros-webshop-connector-for-octopus' ) );
		} elseif ( $selected_bookyear ) {
			$this->state->set_meta( 'octopus_selected_bookyear_label', $this->bookyear_label( $selected_bookyear ) );
		}

		$this->prepare_accounting_choices( true );
		$this->logger->info(
			'Octopus bookyears and sales journals refreshed read-only from the accounting setup screen.',
			array(
				'dossier_id'     => $dossier_id,
				'bookyear_count' => count( $bookyears ),
				'octopus_write'  => false,
			)
		);
		$this->redirect_to_wizard();
	}

	// Phase 2D cleanup: handle_choose_bookyear(), handle_choose_journal(),
	// handle_reset_accounting_selection(), handle_continue_to_mapping(),
	// handle_refresh_accounts(), handle_save_mapping() and handle_reset_mapping()
	// were removed here (~490 lines). All belonged to the old manual
	// "mapping_setup" wizard step, which handle_navigate()'s own step
	// whitelist already excluded and which admin/views/wizard.php never
	// renders (only welcome/octopus_connect/system_check/accounting_setup/
	// invoice_preflight exist there). A tree-wide grep of every admin view,
	// script and stylesheet confirmed zero forms/links ever submit to any of
	// their admin_post actions (bros_octopus_free_choose_bookyear,
	// _choose_journal, _reset_accounting_selection, _continue_to_mapping,
	// _refresh_accounts, _save_mapping, _reset_mapping). handle_continue_to_
	// invoice_preflight() was removed for the same proven-unreachable reason
	// (its action is not submitted anywhere either). The live, currently-used
	// flow is handle_save_accounting_selection() -> resolve_automatic_mapping()
	// (above), which computes the automatic BE-21% mapping via
	// MappingProposalService, calls store_selected_journal() itself, and sets
	// the 'invoice_preflight' step directly - it does not depend on anything
	// that was removed here.

	public function handle_save_document_naming() {
		$this->guard_capability();
		check_admin_referer( 'bros_octopus_free_save_document_naming', 'bros_octopus_free_nonce' );

		$return_to_settings = isset( $_POST['return_to_settings'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['return_to_settings'] ) );
		if ( 'invoice_preflight' !== $this->state->current_step() && ! $return_to_settings ) {
			$this->redirect_to_wizard();
		}

		$enabled = isset( $_POST['bros_document_naming_enabled'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['bros_document_naming_enabled'] ) );
		$summary = $this->document_naming->validation_summary();

		$party_name = isset( $_POST['document_party_name'] ) ? sanitize_text_field( wp_unslash( $_POST['document_party_name'] ) ) : '';
		if ( '' === $party_name ) {
			$party_name = sanitize_text_field( (string) get_bloginfo( 'name' ) );
		}

		$webshop_code = isset( $_POST['webshop_code'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['webshop_code'] ) ) ) : '';
		$webshop_code = preg_replace( '/[^A-Z0-9-]+/', '-', remove_accents( $webshop_code ) );
		$webshop_code = trim( (string) $webshop_code, '-' );
		if ( '' === $webshop_code ) {
			$this->settings->set( 'document_party_name', $party_name );
			$webshop_code = $this->settings->webshop_code();
		}

		$this->settings->set( 'document_party_name', substr( $party_name, 0, 120 ) );
		$this->settings->set( 'webshop_code', substr( $webshop_code, 0, 24 ) );

		$this->state->set_meta( 'bros_document_naming_enabled', $enabled );
		$this->state->set_meta( 'bros_document_naming_pattern', DocumentNamingPolicy::PATTERN_KEY );
		$this->state->set_meta( 'bros_document_naming_saved_at', current_time( 'mysql', true ) );
		$this->state->set_meta( 'bros_document_naming_valid', ! empty( $summary['valid'] ) );
		$this->save_current_dossier_profile();

		$this->logger->info(
			'Structured document naming preference updated.',
			array(
				'enabled'       => $enabled,
				'structure_ok'  => ! empty( $summary['valid'] ),
				'octopus_write' => false,
			)
		);

		if ( $return_to_settings ) {
			$url = add_query_arg( 'settings_notice', 'document_naming_saved', admin_url( 'admin.php?page=bros-octopus-free-settings' ) );
			wp_safe_redirect( $url . '#documenten' );
			exit;
		}
		$this->redirect_to_wizard();
	}


	// Phase 2D cleanup: handle_save_vat_check() (admin_post action
	// bros_octopus_free_save_vat_check) and handle_save_delivery_mode()
	// (bros_octopus_free_save_delivery_mode) were removed here, together with
	// their admin_post registrations and the "BTW/VAT-controle in je
	// checkout" / "Factuurverzending" toggle forms in
	// admin/views/settings-overview.php. Reasons:
	// - The "ingebouwde B.R.O.S. VAT Check" the vat_check handler toggled was
	//   never actually wired to any checkout behaviour: its JS/CSS assets
	//   (vat-check-checkout.js, vat-check-admin-order.js, vat-check.css) are
	//   never enqueued anywhere in this build (Phase 2A removed the engine
	//   classes - ViesValidator/CheckoutVatEngine/CheckoutVatInterop - but
	//   left this dead settings toggle behind). Toggling it only flipped an
	//   inert `vat_check_enabled` option that nothing else reads.
	// - handle_save_delivery_mode() was the loophole Phase 2B's report
	//   explicitly flagged: it let an administrator flip
	//   `test_peppol_delivery_enabled` back to false (manual) after Finish,
	//   even though handle_finish_installation() below always arms automatic
	//   delivery and the Free specification has no manual/automatic choice.
	//   Removing the handler (not just the form) closes that loophole for
	//   good - there is no remaining code path in Free that can set delivery
	//   back to manual.

	/**
	 * Refresh only the temporary dossier-level Octopus session used by the
	 * controlled connector module. Existing mappings, dossier profile and runtime choices
	 * stay untouched. If the account-level Octopus session is no longer accepted,
	 * fall back to the normal login flow; credentials are never stored.
	 */
	public function handle_finish_installation() {
		$this->guard_capability();
		check_admin_referer( 'bros_octopus_free_finish_installation', 'bros_octopus_free_nonce' );

		if ( 'invoice_preflight' !== $this->state->current_step() ) {
			$this->redirect_to_wizard();
		}

		$state = $this->state->get();
		$meta  = isset( $state['meta'] ) && is_array( $state['meta'] ) ? $state['meta'] : array();
		$preflight = $this->invoice_preflight->evaluate( $meta, SystemStatus::requirements_pass() );
		if ( empty( $preflight['ready'] ) ) {
			$this->set_config_error( SupportCode::TEST_RUNTIME_BLOCKED, __( 'De installatie kan nog niet worden afgerond zolang de eindcontrole niet volledig groen is.', 'bros-webshop-connector-for-octopus' ) );
			$this->redirect_to_wizard();
		}

		$dossier_id = isset( $meta['octopus_selected_dossier_id'] ) ? absint( $meta['octopus_selected_dossier_id'] ) : 0;
		if ( $dossier_id <= 0 ) {
			$this->set_config_error( SupportCode::TEST_RUNTIME_BLOCKED, __( 'De installatie kan niet worden afgerond omdat er geen Octopus-administratie geselecteerd is.', 'bros-webshop-connector-for-octopus' ) );
			$this->redirect_to_wizard();
		}

		// Free has no delivery-mode toggle: automatic Octopus delivery is always
		// the default and is armed here together with order processing, exactly
		// like every other Finish setting. There is no manual/automatic choice
		// and no separate confirmation checkbox to show the merchant.
		$automatic_delivery = true;
		$this->state->set_meta( 'outbound_delivery_mode_draft', 'octopus_auto' );

		$this->dossier_profiles->save_runtime_preferences( $dossier_id, true, true, true, $automatic_delivery );
		$this->settings->set( 'test_write_dossier_id', $dossier_id );
		$this->settings->set( 'test_order_processing_enabled', true );
		$this->settings->set( 'test_bookthrough_enabled', true );
		$this->settings->set( 'test_b2c_delivery_enabled', true );
		$this->settings->set( 'test_peppol_delivery_enabled', $automatic_delivery );
		$this->state->set_meta( 'outbound_delivery_mode', $automatic_delivery ? 'octopus_auto' : 'manual_review' );
		$this->state->set_meta( 'outbound_delivery_mode_saved_at', current_time( 'mysql', true ) );
		$this->state->set_meta( 'outbound_delivery_mode_draft', '' );

		$finished_at = current_time( 'mysql', true );
		$first_finished_at = isset( $meta['installation_first_finished_at'] ) ? sanitize_text_field( (string) $meta['installation_first_finished_at'] ) : '';
		$intro_shown_at = isset( $meta['post_install_intro_shown_at'] ) ? sanitize_text_field( (string) $meta['post_install_intro_shown_at'] ) : '';

		$this->state->set_meta( 'installation_finished_at', $finished_at );
		if ( '' === $first_finished_at ) {
			$this->state->set_meta( 'installation_first_finished_at', $finished_at );
		}
		// The final wizard screen now contains the B.R.O.S. introduction itself.
		// Do not repeat a promotional block on Start after completion.
		$this->state->set_meta( 'post_install_intro_pending', false );
		if ( '' === $intro_shown_at ) {
			$this->state->set_meta( 'post_install_intro_shown_at', $finished_at );
		}
		$this->save_current_dossier_profile();
		$this->logger->info( 'Installation wizard completed; controlled runtime activated for the selected dossier.', array( 'dossier_id' => $dossier_id, 'order_processing' => true, 'bookthrough' => true, 'local_invoice_delivery' => true, 'peppol_delivery' => $automatic_delivery ) );

		$orders_url = admin_url( 'edit.php?post_type=shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) && function_exists( 'wc_get_container' ) ) {
			$orders_url = admin_url( 'admin.php?page=wc-orders' );
		}
		wp_safe_redirect( $orders_url );
		exit;
	}


	public function handle_navigate() {
		$this->guard_capability();
		check_admin_referer( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' );
		$target = isset( $_POST['target_step'] ) ? sanitize_key( wp_unslash( $_POST['target_step'] ) ) : '';
		$state  = $this->state->get();

		// mapping_setup no longer exists as a separate Free wizard screen: the
		// BE-21% mapping is now resolved automatically from accounting_setup.
		if ( ! in_array( $target, array( 'welcome', 'octopus_connect', 'system_check', 'accounting_setup', 'invoice_preflight' ), true ) ) {
			$this->redirect_to_wizard();
		}

		if ( 'system_check' === $target && empty( $state['meta']['octopus_selected_dossier_id'] ) ) {
			$this->state->set_current_step( 'octopus_connect' );
			$this->redirect_to_wizard();
		}

		if ( 'accounting_setup' === $target ) {
			if ( empty( $state['meta']['octopus_selected_dossier_id'] ) ) {
				$this->state->set_current_step( 'octopus_connect' );
				$this->redirect_to_wizard();
			}
			if ( ! SystemStatus::requirements_pass() ) {
				$this->state->set_current_step( 'system_check' );
				$this->redirect_to_wizard();
			}
		}

		if ( 'invoice_preflight' === $target && empty( $state['meta']['accounting_mapping'] ) ) {
			$this->state->set_current_step( 'accounting_setup' );
			$this->redirect_to_wizard();
		}

		if ( 'invoice_preflight' === $target ) {
			$this->refresh_selected_journal_numbering();
		}

		$this->state->set_current_step( $target );
		$this->logger->info( 'Wizard navigation used.', array( 'target_step' => $target ) );
		$this->redirect_to_wizard();
	}

	/**
	 * Render the customer-facing Start page. Start is deliberately Step 1,
	 * never the operational dashboard or the last remembered wizard step.
	 * Existing dossier, bookyear, journal, mapping and runtime choices remain
	 * untouched; only the current navigation position returns to Welcome.
	 */
	public function render_start() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten om deze pagina te bekijken.', 'bros-webshop-connector-for-octopus' ) );
		}

		$this->state->set_current_step( 'welcome' );
		$_GET['mode'] = 'wizard';
		$this->render();
	}

	public function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten om deze pagina te bekijken.', 'bros-webshop-connector-for-octopus' ) );
		}

		$state = $this->state->get();
		$current_flow_version = isset( $state['meta']['flow_version'] ) ? sanitize_text_field( (string) $state['meta']['flow_version'] ) : '';
		if ( self::FLOW_VERSION !== $current_flow_version ) {
			/*
			 * v0.7.24 UPDATE-SAFETY:
			 * Een ontbrekende of oudere wizard-flow is nooit voldoende reden om een
			 * bestaande installatie te wissen. Normaliseer de flow-marker in place.
			 * OAuth-tokens, dossierkeuze, boekjaar, dagboeken, mappings, runtime,
			 * wachtrij en historiek blijven onaangeroerd.
			 */
			$this->state->set_meta( 'flow_version', self::FLOW_VERSION );
			if ( in_array( $current_flow_version, array( '0.2.2', '0.2.3' ), true ) ) {
				// Alleen deze oude cache is flow-gebonden en mag veilig opnieuw worden opgebouwd.
				$this->state->set_meta( 'octopus_journals_by_bookyear', array() );
			}
			$this->state->set_meta( 'flow_migrated_from', '' !== $current_flow_version ? $current_flow_version : 'missing' );
			$this->state->set_meta( 'flow_migrated_at', current_time( 'mysql', true ) );
			$state = $this->state->get();
		}

		/*
		 * v0.5.15 backfill for installations already completed in v0.5.14. Keep a
		 * permanent first-completion marker so later settings edits do not make the
		 * one-time post-install B.R.O.S. introduction appear again.
		 */
		if ( ! empty( $state['meta']['installation_finished_at'] ) && empty( $state['meta']['installation_first_finished_at'] ) ) {
			$legacy_finished_at = sanitize_text_field( (string) $state['meta']['installation_finished_at'] );
			$this->state->set_meta( 'installation_first_finished_at', $legacy_finished_at );
			if ( empty( $state['meta']['post_install_intro_pending'] ) && empty( $state['meta']['post_install_intro_shown_at'] ) ) {
				$this->state->set_meta( 'post_install_intro_shown_at', $legacy_finished_at );
			}
			$state = $this->state->get();
		}

		$step = $this->state->current_step();

		$checks = SystemStatus::all();

		if ( 'system_check' === $step && SystemStatus::requirements_pass() ) {
			$this->state->mark_completed( 'system_requirements' );
			$this->state->mark_completed( 'woocommerce_check' );
			// The system check is never its own interactive Free step: as soon as
			// the requirements pass, move straight into bookyear/journal setup
			// instead of rendering a screen the merchant would have to click
			// through.
			$this->advance_from_system_check_if_ready();
			$step = $this->state->current_step();
		}

		$state                    = $this->state->get();

		// Upgrade-safe v0.2.4+ behavior: when an administrator lands directly on
		// Step 6 from an earlier v0.2.3 state, perform the missing detailed
		// sell-journal read once. Do not repeat automatically after a failed
		// attempt; the user can reconnect/navigate and retry deliberately.
		if ( 'invoice_preflight' === $step ) {
			$known_next = isset( $state['meta']['octopus_selected_journal_next_document_number'] ) ? (int) $state['meta']['octopus_selected_journal_next_document_number'] : 0;
			$numbering_error = isset( $state['meta']['octopus_numbering_check_error'] ) && is_array( $state['meta']['octopus_numbering_check_error'] ) ? $state['meta']['octopus_numbering_check_error'] : array();
			if ( $known_next <= 0 && empty( $numbering_error ) ) {
				$this->refresh_selected_journal_numbering();
				$state = $this->state->get();
			}
		}

		if ( 'accounting_setup' === $step ) {
			$known_choices = isset( $state['meta']['octopus_journals_by_bookyear'] ) && is_array( $state['meta']['octopus_journals_by_bookyear'] ) ? $state['meta']['octopus_journals_by_bookyear'] : array();
			if ( empty( $known_choices ) ) {
				$this->prepare_accounting_choices();
				$state = $this->state->get();
			}
		}

		if ( 'octopus_connect' === $step && $this->auth->has_oauth_connection() ) {
			$this->ensure_step2_dossiers();
			$state = $this->state->get();
		}

		// Tokens of another site URL (domain change, clone) do not count: connect again.
		$authenticated            = ! empty( $state['meta']['octopus_authenticated'] ) && $this->auth->has_oauth_connection();
		$dossiers                 = isset( $state['meta']['octopus_dossiers'] ) && is_array( $state['meta']['octopus_dossiers'] ) ? $state['meta']['octopus_dossiers'] : array();
		$selected_id              = isset( $state['meta']['octopus_selected_dossier_id'] ) ? absint( $state['meta']['octopus_selected_dossier_id'] ) : 0;
		$selected_label           = isset( $state['meta']['octopus_selected_dossier_label'] ) ? sanitize_text_field( $state['meta']['octopus_selected_dossier_label'] ) : '';
		$previous_dossier_id      = isset( $state['meta']['octopus_previous_dossier_id'] ) ? absint( $state['meta']['octopus_previous_dossier_id'] ) : 0;
		$previous_dossier_found   = false;
		$suggested_dossier_id     = $selected_id;
		if ( 0 === $selected_id && ! empty( $dossiers ) ) {
			if ( $previous_dossier_id > 0 && $this->find_dossier( $dossiers, $previous_dossier_id ) ) {
				$suggested_dossier_id   = $previous_dossier_id;
				$previous_dossier_found = true;
			} elseif ( 1 === count( $dossiers ) && isset( $dossiers[0]['id'] ) ) {
				$suggested_dossier_id = absint( $dossiers[0]['id'] );
			}
		}
		$dossier_count            = count( $dossiers );
		$bookyears                = isset( $state['meta']['octopus_bookyears'] ) && is_array( $state['meta']['octopus_bookyears'] ) ? $state['meta']['octopus_bookyears'] : array();
		$selected_bookyear_id     = isset( $state['meta']['octopus_selected_bookyear_id'] ) ? absint( $state['meta']['octopus_selected_bookyear_id'] ) : 0;
		$pending_bookyear_id      = isset( $state['meta']['octopus_pending_bookyear_id'] ) ? absint( $state['meta']['octopus_pending_bookyear_id'] ) : 0;
		$selected_bookyear_label  = isset( $state['meta']['octopus_selected_bookyear_label'] ) ? sanitize_text_field( $state['meta']['octopus_selected_bookyear_label'] ) : '';
		$journals                 = isset( $state['meta']['octopus_journals'] ) && is_array( $state['meta']['octopus_journals'] ) ? $state['meta']['octopus_journals'] : array();
		$journals_by_bookyear     = isset( $state['meta']['octopus_journals_by_bookyear'] ) && is_array( $state['meta']['octopus_journals_by_bookyear'] ) ? $state['meta']['octopus_journals_by_bookyear'] : array();
		$selected_journal_key     = isset( $state['meta']['octopus_selected_journal_key'] ) ? sanitize_text_field( $state['meta']['octopus_selected_journal_key'] ) : '';
		$selected_journal_name    = isset( $state['meta']['octopus_selected_journal_name'] ) ? sanitize_text_field( $state['meta']['octopus_selected_journal_name'] ) : '';
		$connection_error         = isset( $state['meta']['octopus_connection_error'] ) && is_array( $state['meta']['octopus_connection_error'] ) ? $state['meta']['octopus_connection_error'] : array();
		$config_error             = isset( $state['meta']['octopus_config_error'] ) && is_array( $state['meta']['octopus_config_error'] ) ? $state['meta']['octopus_config_error'] : array();
		$mapping_error            = isset( $state['meta']['octopus_mapping_error'] ) && is_array( $state['meta']['octopus_mapping_error'] ) ? $state['meta']['octopus_mapping_error'] : array();
		$accounts                 = isset( $state['meta']['octopus_accounts'] ) && is_array( $state['meta']['octopus_accounts'] ) ? $state['meta']['octopus_accounts'] : array();
		$vat_codes                = isset( $state['meta']['octopus_vat_codes'] ) && is_array( $state['meta']['octopus_vat_codes'] ) ? $state['meta']['octopus_vat_codes'] : array();
		$tax_profiles             = isset( $state['meta']['woo_tax_profiles'] ) && is_array( $state['meta']['woo_tax_profiles'] ) ? $state['meta']['woo_tax_profiles'] : array();
		$mapping_proposals        = isset( $state['meta']['mapping_proposals'] ) && is_array( $state['meta']['mapping_proposals'] ) ? $state['meta']['mapping_proposals'] : array();
		$sales_vat_matrix_status  = SalesVatMatrix::inspect( $vat_codes, $accounts );
		$saved_mapping            = isset( $state['meta']['accounting_mapping'] ) && is_array( $state['meta']['accounting_mapping'] ) ? $state['meta']['accounting_mapping'] : array();
		$mapping_edit_draft       = isset( $state['meta']['mapping_edit_draft'] ) && is_array( $state['meta']['mapping_edit_draft'] ) ? $state['meta']['mapping_edit_draft'] : array();
		$mapping_prefill = ! empty( $saved_mapping ) ? $saved_mapping : $mapping_edit_draft;
		if ( ! empty( $mapping_prefill ) ) {
			foreach ( $mapping_prefill as $draft_id => $draft_row ) {
				if ( ! is_array( $draft_row ) ) {
					continue;
				}
				$key = sanitize_key( (string) $draft_id );
				$base = isset( $mapping_proposals[ $key ] ) && is_array( $mapping_proposals[ $key ] ) ? $mapping_proposals[ $key ] : array();
				$mapping_proposals[ $key ] = array_merge( $base, $draft_row, array( 'safe' => true ) );
			}
		}
		/*
		 * Phase 2D cleanup: this block used to also compute
		 * $eu_b2c_account_rules, $eu_b2c_oss_rules, $eu_country_options,
		 * $non_eu_export_account_rules, $non_eu_country_options, a local
		 * $nl_b2c_mode, $nl_b2b_service_vat_code (with a VCMD autofill from
		 * the now-removed $eu_services_route), $non_eu_export_vat_code,
		 * $non_eu_export_account_number and $nl_vcmd_available. All of these
		 * fed the old manual OSS/EU-B2B/non-EU-export mapping screens; a
		 * tree-wide grep confirmed admin/views/wizard.php never reads any of
		 * them (only leftover @var doc-comments referenced their names, with
		 * zero actual output), so they were removed as dead template
		 * variables. The corresponding doc-comments in wizard.php were
		 * removed too. Free's automatic BE-21% mapping is unaffected: it is
		 * computed by resolve_automatic_mapping() via MappingProposalService,
		 * not by this render() method.
		 */
		$mapping_loaded_at        = isset( $state['meta']['mapping_loaded_at'] ) ? sanitize_text_field( $state['meta']['mapping_loaded_at'] ) : '';
		$accounts_refreshed_at   = isset( $state['meta']['octopus_accounts_refreshed_at'] ) ? sanitize_text_field( $state['meta']['octopus_accounts_refreshed_at'] ) : '';
		$numbering_check_error    = isset( $state['meta']['octopus_numbering_check_error'] ) && is_array( $state['meta']['octopus_numbering_check_error'] ) ? $state['meta']['octopus_numbering_check_error'] : array();
		$preflight                 = $this->invoice_preflight->evaluate( $state['meta'], SystemStatus::requirements_pass() );
		$preflight_ready           = ! empty( $preflight['ready'] );
		$preflight_checks          = isset( $preflight['checks'] ) && is_array( $preflight['checks'] ) ? $preflight['checks'] : array();

		$document_naming_enabled  = ! array_key_exists( 'bros_document_naming_enabled', $state['meta'] ) || ! empty( $state['meta']['bros_document_naming_enabled'] );
		$document_naming_saved_at = isset( $state['meta']['bros_document_naming_saved_at'] ) ? sanitize_text_field( (string) $state['meta']['bros_document_naming_saved_at'] ) : '';
		$document_naming_preview  = $this->document_naming->preview();
		$document_naming_format   = $this->document_naming->format_label();
		$document_naming_summary  = $this->document_naming->validation_summary();
		$document_party_name      = $this->settings->document_party_name();
		$webshop_code             = $this->settings->webshop_code();
		$order_reference_preview  = 'WC-' . $webshop_code . '-47585';
		$document_filename_preview = $this->document_naming->build_filename( array( 'date' => '2026-09-04', 'party' => $document_party_name, 'document_type' => 'FAC', 'document_number' => 'V2-2', 'amount' => '19.95EUR' ) );

		$test_runtime_enabled     = (bool) $this->settings->get( 'test_order_processing_enabled', false );
		$test_bookthrough_enabled = (bool) $this->settings->get( 'test_bookthrough_enabled', false );
		$test_b2c_delivery_enabled = (bool) $this->settings->get( 'test_b2c_delivery_enabled', false );
		$test_peppol_delivery_enabled = (bool) $this->settings->get( 'test_peppol_delivery_enabled', false );
		$delivery_mode_draft         = isset( $state['meta']['outbound_delivery_mode_draft'] ) ? sanitize_key( (string) $state['meta']['outbound_delivery_mode_draft'] ) : '';
		$wizard_delivery_automatic   = in_array( $delivery_mode_draft, array( 'octopus_auto', 'manual_review' ), true )
			? 'octopus_auto' === $delivery_mode_draft
			: $test_peppol_delivery_enabled;
		$preferred_language       = LanguagePreference::current_key();
		$language_options         = LanguagePreference::allowed();
		$auth_method              = $this->auth->has_oauth_connection() ? 'oauth' : 'none';
		$oauth_connected          = $this->auth->has_oauth_connection();
		$oauth_redirect_uri       = esc_url_raw( rest_url( 'bros-octopus-free/v1/oauth/callback' ) );
		// v0.5.19 FIX: a clean install uses the central B.R.O.S. OAuth service.
		// No locally cached Software House ID is required before the customer can connect.
		$oauth_server             = defined( 'BROS_OCTOPUS_FREE_OAUTH_SERVER' ) ? (string) BROS_OCTOPUS_FREE_OAUTH_SERVER : '';
		$oauth_ready              = 'https' === wp_parse_url( $oauth_server, PHP_URL_SCHEME ) && 'https' === wp_parse_url( $oauth_redirect_uri, PHP_URL_SCHEME );
		$profile_restored_at      = isset( $state['meta']['dossier_profile_restored_at'] ) ? sanitize_text_field( (string) $state['meta']['dossier_profile_restored_at'] ) : '';
		$installation_finished_at = isset( $state['meta']['installation_finished_at'] ) ? sanitize_text_field( (string) $state['meta']['installation_finished_at'] ) : '';

		$dossier_session_started_at = isset( $state['meta']['octopus_dossier_session_started_at'] ) ? absint( $state['meta']['octopus_dossier_session_started_at'] ) : 0;
		if ( $dossier_session_started_at <= 0 && ! empty( $state['meta']['octopus_connected_at'] ) ) {
			$legacy_connected_at = strtotime( (string) $state['meta']['octopus_connected_at'] . ' UTC' );
			$dossier_session_started_at = $legacy_connected_at ? (int) $legacy_connected_at : 0;
		}
		$dossier_session_expires_at = isset( $state['meta']['octopus_dossier_session_expires_at'] ) ? absint( $state['meta']['octopus_dossier_session_expires_at'] ) : 0;
		if ( $dossier_session_expires_at <= 0 && $dossier_session_started_at > 0 ) {
			$dossier_session_expires_at = $dossier_session_started_at + self::DOSSIER_SESSION_DISPLAY_SECONDS;
		}
		$dossier_session_has_token = '' !== $this->tokens->get_dossier_token();
		$dossier_session_remaining = $dossier_session_has_token && $dossier_session_expires_at > 0 ? max( 0, $dossier_session_expires_at - time() ) : 0;
		$dossier_session_refreshed_at = isset( $state['meta']['octopus_dossier_session_refreshed_at'] ) ? sanitize_text_field( (string) $state['meta']['octopus_dossier_session_refreshed_at'] ) : '';

		$test_dossier_selected      = TestDossierPolicy::can_be_bound( $selected_id );
		$test_runtime_allowed       = false;
		$test_runtime_dossier_id    = $selected_id;
		$test_runtime_mode          = TestDossierPolicy::mode( $selected_id );
		$test_runtime_label         = TestDossierPolicy::label( $selected_id );
		$test_runtime_is_acceptance = TestDossierPolicy::is_acceptance( $selected_id );
		$test_runtime_is_real       = $test_dossier_selected && ! TestDossierPolicy::is_demo( $selected_id );
		$test_runtime_preferences  = $this->dossier_profiles->runtime_preferences( $selected_id );
		$test_runtime_write_authorized = ! empty( $test_runtime_preferences['write_authorized'] );
		$test_runtime_confirmation_required = $test_runtime_is_real && ! $test_runtime_write_authorized;


		if ( 'invoice_preflight' === $step && $preflight_ready ) {
			$this->state->mark_completed( 'invoice_preflight' );
			$this->state->set_meta( 'invoice_preflight_completed_at', current_time( 'mysql', true ) );
		}

		$progress                 = $this->user_facing_progress( $step, $selected_id, $selected_journal_key, ! empty( $saved_mapping ), $preflight_ready );
		$navigation               = $this->navigation_state( $step, $selected_id, $selected_journal_key, ! empty( $saved_mapping ) );

		$mode = isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : '';
		if ( '' !== $installation_finished_at && 'wizard' !== $mode ) {
			include BROS_OCTOPUS_FREE_DIR . 'admin/views/settings-overview.php';
			return;
		}

		include BROS_OCTOPUS_FREE_DIR . 'admin/views/wizard.php';
	}


	private function save_current_dossier_profile() {
		$state = $this->state->get();
		$meta  = isset( $state['meta'] ) && is_array( $state['meta'] ) ? $state['meta'] : array();
		$dossier_id = isset( $meta['octopus_selected_dossier_id'] ) ? absint( $meta['octopus_selected_dossier_id'] ) : 0;
		if ( $dossier_id > 0 ) {
			$this->dossier_profiles->save_from_meta( $dossier_id, $meta );
		}
	}

	/**
	 * Restore previously confirmed, non-secret choices for the same dossier.
	 * A fresh dossier token is still required; credentials are never restored.
	 */
	private function restore_dossier_profile( $dossier_id, array $bookyears, $dossier_token ) {
		$profile = $this->dossier_profiles->get( $dossier_id );
		if ( empty( $profile ) ) {
			$this->state->set_meta( 'dossier_profile_restored_at', '' );
			return false;
		}

		$bookyear_id = isset( $profile['bookyear_id'] ) ? absint( $profile['bookyear_id'] ) : 0;
		$journal_key = isset( $profile['journal_key'] ) ? strtoupper( sanitize_text_field( (string) $profile['journal_key'] ) ) : '';
		$credit_journal_key = isset( $profile['credit_journal_key'] ) ? strtoupper( sanitize_text_field( (string) $profile['credit_journal_key'] ) ) : $journal_key;
		$bookyear     = $this->find_bookyear( $bookyears, $bookyear_id );
		if ( ! $bookyear || $bookyear_id <= 0 || '' === $journal_key ) {
			$this->state->set_meta( 'dossier_profile_restored_at', '' );
			return false;
		}

		$journal_result = $this->connection->get_journals( $dossier_id, $bookyear_id, $dossier_token );
		if ( empty( $journal_result['ok'] ) ) {
			// Session expired while restoring the saved dossier context: signal the
			// caller so it can perform a clean auth reset. Saved profiles are kept.
			if ( 401 === (int) ( isset( $journal_result['status'] ) ? $journal_result['status'] : 0 ) ) {
				return 'auth_expired';
			}
			$this->state->set_meta( 'dossier_profile_restored_at', '' );
			return false;
		}
		if ( empty( $journal_result['journals'] ) ) {
			$this->state->set_meta( 'dossier_profile_restored_at', '' );
			return false;
		}

		$selected_journal = $this->find_journal( $journal_result['journals'], $journal_key );
		$selected_credit_journal = $this->find_journal( $journal_result['journals'], $credit_journal_key );
		if ( ! $selected_journal || empty( $selected_journal['eligible'] ) || ! $selected_credit_journal || empty( $selected_credit_journal['eligible'] ) ) {
			$this->state->set_meta( 'dossier_profile_restored_at', '' );
			return false;
		}

		$this->state->set_meta( 'octopus_selected_bookyear_id', $bookyear_id );
		$this->state->set_meta( 'octopus_selected_bookyear_label', $this->bookyear_label( $bookyear ) );
		$this->state->set_meta( 'octopus_journals', $journal_result['journals'] );
		$this->state->set_meta( 'octopus_selected_journal_key', $selected_journal['key'] );
		$this->state->set_meta( 'octopus_selected_journal_name', isset( $selected_journal['name'] ) ? $selected_journal['name'] : '' );
		$this->state->set_meta( 'octopus_selected_journal_insertion_type', isset( $selected_journal['insertion_type'] ) ? (int) $selected_journal['insertion_type'] : ( isset( $profile['journal_insertion_type'] ) ? (int) $profile['journal_insertion_type'] : 0 ) );
		$this->state->set_meta( 'octopus_selected_journal_currency', isset( $selected_journal['currency_code'] ) ? $selected_journal['currency_code'] : ( isset( $profile['journal_currency'] ) ? $profile['journal_currency'] : '' ) );
		$this->state->set_meta( 'octopus_selected_credit_journal_key', isset( $selected_credit_journal['key'] ) ? strtoupper( sanitize_text_field( (string) $selected_credit_journal['key'] ) ) : $journal_key );
		$this->state->set_meta( 'octopus_selected_credit_journal_name', isset( $selected_credit_journal['name'] ) ? sanitize_text_field( (string) $selected_credit_journal['name'] ) : '' );
		$this->state->set_meta( 'octopus_credit_journal_same_as_sales', array_key_exists( 'credit_journal_same_as_sales', $profile ) ? ! empty( $profile['credit_journal_same_as_sales'] ) : ( $credit_journal_key === $journal_key ) );
		$this->state->set_meta( 'octopus_unit_price_4dp_confirmed', ! empty( $profile['unit_price_4dp_confirmed'] ) );
		$this->state->set_meta( 'octopus_batch_journal_scope_confirmed', ! empty( $profile['batch_journal_scope_confirmed'] ) );
		$this->state->set_meta( 'octopus_selected_journal_next_document_number', 0 );
		$this->state->set_meta( 'octopus_numbering_check_error', array() );

		// Rebuild current Woo tax-profile context from retained Octopus caches, or
		// from the fresh session when the cache is not available. A saved mapping is
		// restored only when every current Woo tax profile still points to a valid
		// Octopus sales VAT code and account. Remembering settings must never bypass
		// the accounting safety checks.
		$mapping_context_ready = $this->ensure_mapping_data();
		$mapping = isset( $profile['accounting_mapping'] ) && is_array( $profile['accounting_mapping'] ) ? $profile['accounting_mapping'] : array();
		$mapping_restored = $mapping_context_ready && $this->saved_mapping_still_valid( $mapping );
		if ( $mapping_restored ) {
			$this->state->set_meta( 'accounting_mapping', $mapping );
			$this->state->set_meta( 'accounting_mapping_confirmed_at', current_time( 'mysql', true ) );
			$this->state->mark_completed( 'accounting_mapping' );
			$this->state->set_meta( 'invoice_preflight_completed_at', current_time( 'mysql', true ) );
		} else {
			$this->state->set_meta( 'accounting_mapping', array() );
			$this->state->set_meta( 'accounting_mapping_confirmed_at', '' );
			$this->state->set_meta( 'invoice_preflight_completed_at', '' );
		}

		$profile_mode = isset( $profile['nl_b2c_mode'] ) ? sanitize_key( (string) $profile['nl_b2c_mode'] ) : '';
		$restored_nl_mode = in_array( $profile_mode, array( 'be_threshold', 'oss_destination' ), true ) ? $profile_mode : 'be_threshold';
		$restored_nl_vat  = isset( $profile['nl_b2b_service_vat_code'] ) ? strtoupper( sanitize_text_field( (string) $profile['nl_b2b_service_vat_code'] ) ) : '';
		$current_vat_codes = isset( $this->state->get()['meta']['octopus_vat_codes'] ) && is_array( $this->state->get()['meta']['octopus_vat_codes'] ) ? $this->state->get()['meta']['octopus_vat_codes'] : array();
		if ( '' !== $restored_nl_vat && ! $this->valid_sell_vat_code( $current_vat_codes, $restored_nl_vat ) ) {
			$restored_nl_vat = '';
		}
		if ( '' === $restored_nl_vat && $this->valid_sell_vat_code( $current_vat_codes, 'VCMD' ) ) {
			$restored_nl_vat = 'VCMD';
		}
		$this->state->set_meta( 'nl_b2c_mode', $restored_nl_mode );
		$this->state->set_meta( 'nl_b2b_service_vat_code', $restored_nl_vat );
		$this->state->set_meta( 'eu_b2c_account_rules', array() );

		$restored_oss_rules = isset( $profile['eu_b2c_oss_rules'] ) && is_array( $profile['eu_b2c_oss_rules'] ) ? $profile['eu_b2c_oss_rules'] : array();
		$valid_oss_rules = array();
		$allowed_eu = array_keys( $this->eu_country_options() );
		$current_accounts = isset( $this->state->get()['meta']['octopus_accounts'] ) && is_array( $this->state->get()['meta']['octopus_accounts'] ) ? $this->state->get()['meta']['octopus_accounts'] : array();
		foreach ( $restored_oss_rules as $rule ) {
			$country = is_array( $rule ) && isset( $rule['country'] ) ? strtoupper( sanitize_text_field( (string) $rule['country'] ) ) : '';
			$vat_code = is_array( $rule ) && isset( $rule['vat_code'] ) ? strtoupper( sanitize_text_field( (string) $rule['vat_code'] ) ) : '';
			$rule_account = is_array( $rule ) && isset( $rule['account_number'] ) ? absint( $rule['account_number'] ) : 0;
			$rate = $this->sell_vat_code_rate( $current_vat_codes, $vat_code );
			if ( 'BE' !== $country && in_array( $country, $allowed_eu, true ) && null !== $rate && $rule_account > 0 && $this->valid_account_number( $current_accounts, $rule_account ) ) {
				$valid_oss_rules[] = array( 'country' => $country, 'vat_code' => $vat_code, 'account_number' => $rule_account, 'rate' => (float) $rate );
			}
		}
		$this->state->set_meta( 'eu_b2c_oss_rules', $valid_oss_rules );

		$restored_non_eu_rules = isset( $profile['non_eu_export_account_rules'] ) && is_array( $profile['non_eu_export_account_rules'] ) ? $profile['non_eu_export_account_rules'] : array();
		$valid_non_eu_rules = array();
		$allowed_non_eu = array_keys( $this->non_eu_country_options() );
		foreach ( $restored_non_eu_rules as $rule ) {
			$country = is_array( $rule ) && isset( $rule['country'] ) ? strtoupper( sanitize_text_field( (string) $rule['country'] ) ) : '';
			$rule_account = is_array( $rule ) && isset( $rule['account_number'] ) ? absint( $rule['account_number'] ) : 0;
			if ( in_array( $country, $allowed_non_eu, true ) && $rule_account > 0 && $this->valid_account_number( $current_accounts, $rule_account ) ) {
				$valid_non_eu_rules[] = array( 'country' => $country, 'route' => SalesVatMatrix::NON_EU_EXPORT, 'vat_code' => 'EX', 'account_number' => $rule_account );
			}
		}
		$this->state->set_meta( 'non_eu_export_account_rules', $valid_non_eu_rules );

		// Non-EU export fallback (BROS-OCT-MAP-201): re-validated against the
		// dossier's CURRENT vat codes/accounts, exactly like $restored_nl_vat
		// above -- a value that was valid for a previous dossier connection is
		// never trusted blindly after reconnecting or switching dossiers.
		$restored_non_eu_vat_code       = isset( $profile['non_eu_export_vat_code'] ) ? strtoupper( sanitize_text_field( (string) $profile['non_eu_export_vat_code'] ) ) : '';
		$restored_non_eu_account_number = isset( $profile['non_eu_export_account_number'] ) ? absint( $profile['non_eu_export_account_number'] ) : 0;
		if (
			'' === $restored_non_eu_vat_code
			|| $restored_non_eu_account_number <= 0
			|| ! $this->valid_sell_vat_code( $current_vat_codes, $restored_non_eu_vat_code )
			|| ! $this->valid_account_number( $current_accounts, $restored_non_eu_account_number )
		) {
			$restored_non_eu_vat_code       = '';
			$restored_non_eu_account_number = 0;
		}
		$this->state->set_meta( 'non_eu_export_vat_code', $restored_non_eu_vat_code );
		$this->state->set_meta( 'non_eu_export_account_number', $restored_non_eu_account_number );

		$this->state->set_meta( 'bros_document_naming_enabled', ! empty( $profile['document_naming'] ) );
		if ( ! empty( $profile['document_pattern'] ) ) {
			$this->state->set_meta( 'bros_document_naming_pattern', sanitize_text_field( (string) $profile['document_pattern'] ) );
		}
		$this->state->set_meta( 'bros_document_naming_saved_at', current_time( 'mysql', true ) );

		// v0.5.6: A/B/C are persistent per explicitly bound dossier. Reconnecting
		// or switching back to a previously confirmed dossier restores its choices.
		// RuntimeGate still requires that exact dossier to be selected and armed.
		$runtime = $this->dossier_profiles->runtime_preferences( $dossier_id );
		if ( ! empty( $runtime['order_processing'] ) && ( TestDossierPolicy::is_preapproved( $dossier_id ) || ! empty( $runtime['write_authorized'] ) ) ) {
			$this->settings->set( 'test_write_dossier_id', absint( $dossier_id ) );
			$this->settings->set( 'test_order_processing_enabled', true );
			$this->settings->set( 'test_bookthrough_enabled', ! empty( $runtime['bookthrough'] ) );
			$this->settings->set( 'test_b2c_delivery_enabled', ! empty( $runtime['b2c_delivery'] ) && ! empty( $runtime['bookthrough'] ) );
			$this->settings->set( 'test_peppol_delivery_enabled', ! empty( $runtime['peppol_delivery'] ) && ! empty( $runtime['bookthrough'] ) );
		} else {
			$this->disable_test_runtime_settings();
		}

		$this->state->mark_completed( 'bookyear_journal' );
		$this->state->set_meta( 'dossier_profile_restored_at', current_time( 'mysql', true ) );
		$this->logger->info( 'Saved dossier profile restored after fresh Octopus connection.', array( 'dossier_id' => absint( $dossier_id ), 'bookyear_id' => $bookyear_id, 'journal_key' => $journal_key, 'mapping_rows' => $mapping_restored ? count( $mapping ) : 0, 'mapping_revalidated' => (bool) $mapping_restored, 'credentials_restored' => false ) );
		return true;
	}

	private function find_dossier( array $dossiers, $dossier_id ) {
		foreach ( $dossiers as $dossier ) {
			if ( is_array( $dossier ) && isset( $dossier['id'] ) && absint( $dossier['id'] ) === absint( $dossier_id ) ) {
				return $dossier;
			}
		}
		return null;
	}

	private function find_bookyear( array $bookyears, $bookyear_id ) {
		foreach ( $bookyears as $bookyear ) {
			if ( is_array( $bookyear ) && isset( $bookyear['id'] ) && absint( $bookyear['id'] ) === absint( $bookyear_id ) ) {
				return $bookyear;
			}
		}
		return null;
	}

	private function find_journal( array $journals, $journal_key ) {
		foreach ( $journals as $journal ) {
			if ( is_array( $journal ) && isset( $journal['key'] ) && (string) $journal['key'] === (string) $journal_key ) {
				return $journal;
			}
		}
		return null;
	}

	private function bookyear_label( array $bookyear ) {
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$label = ! empty( $bookyear['description'] ) ? (string) $bookyear['description'] : sprintf( __( 'Boekjaar %d', 'bros-webshop-connector-for-octopus' ), absint( $bookyear['id'] ) );
		if ( ! empty( $bookyear['start_date'] ) && ! empty( $bookyear['end_date'] ) ) {
			$label .= ' - ' . $this->format_date( $bookyear['start_date'] ) . ' t/m ' . $this->format_date( $bookyear['end_date'] );
		}
		return sanitize_text_field( $label );
	}

	private function format_date( $date ) {
		$timestamp = strtotime( (string) $date );
		return $timestamp ? wp_date( 'd/m/Y', $timestamp ) : sanitize_text_field( (string) $date );
	}

	private function set_error( $code, $message ) {
		$this->state->set_meta( 'octopus_connection_error', array( 'code' => sanitize_text_field( $code ), 'message' => sanitize_text_field( $message ) ) );
	}

	private function clear_error() {
		$this->state->set_meta( 'octopus_connection_error', array() );
	}

	private function set_config_error( $code, $message ) {
		$this->state->set_meta( 'octopus_config_error', array( 'code' => sanitize_text_field( $code ), 'message' => sanitize_text_field( $message ) ) );
	}

	private function clear_config_error() {
		$this->state->set_meta( 'octopus_config_error', array() );
	}

	private function clear_connection_state() {
		$this->state->set_meta( 'octopus_authenticated', false );
		$this->state->set_meta( 'octopus_auth_method', '' );
		$this->state->set_meta( 'octopus_account_label', '' );
		$this->state->set_meta( 'octopus_account_label_source', '' );
		$this->state->set_meta( 'octopus_dossiers', array() );
		$this->state->set_meta( 'octopus_selected_dossier_id', 0 );
		$this->state->set_meta( 'octopus_selected_dossier_label', '' );
		$this->state->set_meta( 'octopus_selected_dossier_vat', '' );
		$this->state->set_meta( 'octopus_selected_dossier_city', '' );
		$this->state->set_meta( 'octopus_dossier_session_started_at', 0 );
		$this->state->set_meta( 'octopus_dossier_session_expires_at', 0 );
		$this->state->set_meta( 'octopus_dossier_session_refreshed_at', '' );
		$this->state->set_meta( 'octopus_bookyears', array() );
		$this->state->set_meta( 'octopus_selected_bookyear_id', 0 );
		$this->state->set_meta( 'octopus_selected_bookyear_label', '' );
		$this->state->set_meta( 'octopus_pending_bookyear_id', 0 );
		$this->state->set_meta( 'octopus_journals', array() );
		$this->state->set_meta( 'octopus_journals_by_bookyear', array() );
		$this->state->set_meta( 'octopus_selected_journal_key', '' );
		$this->state->set_meta( 'octopus_selected_journal_name', '' );
		$this->state->set_meta( 'octopus_selected_credit_journal_key', '' );
		$this->state->set_meta( 'octopus_selected_credit_journal_name', '' );
		$this->state->set_meta( 'octopus_credit_journal_same_as_sales', true );
		$this->state->set_meta( 'octopus_selected_journal_insertion_type', 0 );
		$this->state->set_meta( 'octopus_selected_journal_currency', '' );
		$this->clear_mapping_state( false );
		$this->state->set_meta( 'octopus_connection_error', array() );
		$this->state->set_meta( 'octopus_config_error', array() );
	}


	/**
	 * Keep the wizard independent from Octopus' short dossier session.
	 *
	 * A visitor may read a screen for as long as needed. When the temporary
	 * dossier token is gone or Octopus returns HTTP 401, the connector reopens
	 * the already selected dossier with the OAuth access/refresh token and
	 * retries the read once. No password is stored or requested.
	 */
	private function read_with_dossier_session( $dossier_id, callable $reader ) {
		$dossier_id = absint( $dossier_id );
		if ( $dossier_id <= 0 ) {
			return array( 'ok' => false, 'status' => 0, 'auth_required' => true );
		}

		$dossier_token = $this->tokens->get_dossier_token();
		if ( '' === $dossier_token ) {
			$dossier_token = $this->restore_wizard_dossier_session( $dossier_id );
		}
		if ( '' === $dossier_token ) {
			return array( 'ok' => false, 'status' => 401, 'auth_required' => true );
		}

		$result = call_user_func( $reader, $dossier_token );
		$status = is_array( $result ) && isset( $result['status'] ) ? (int) $result['status'] : 0;
		if ( is_array( $result ) && ! empty( $result['ok'] ) ) {
			return $result;
		}
		if ( 401 !== $status ) {
			return is_array( $result ) ? $result : array( 'ok' => false, 'status' => $status );
		}

		$this->tokens->clear_dossier_token();
		$dossier_token = $this->restore_wizard_dossier_session( $dossier_id, true );
		if ( '' === $dossier_token ) {
			return array( 'ok' => false, 'status' => 401, 'auth_required' => true );
		}

		$result = call_user_func( $reader, $dossier_token );
		if ( is_array( $result ) && ! empty( $result['ok'] ) ) {
			$this->logger->info( 'Wizard Octopus read succeeded after automatic dossier-session recovery.', array( 'dossier_id' => $dossier_id, 'octopus_write' => false ) );
			return $result;
		}
		if ( is_array( $result ) && 401 === (int) ( isset( $result['status'] ) ? $result['status'] : 0 ) ) {
			$result['auth_required'] = true;
		}
		return is_array( $result ) ? $result : array( 'ok' => false, 'status' => 0 );
	}

	private function restore_wizard_dossier_session( $dossier_id, $force_oauth_refresh = false ) {
		$dossier_id = absint( $dossier_id );
		if ( $dossier_id <= 0 ) {
			return '';
		}

		$auth_token = $this->auth->access_token( (bool) $force_oauth_refresh );
		if ( '' === $auth_token ) {
			return '';
		}

		$result = $this->connection->connect_dossier( $dossier_id, $auth_token, 1 );
		if ( empty( $result['ok'] ) && 401 === (int) ( isset( $result['status'] ) ? $result['status'] : 0 ) && $this->auth->has_oauth_connection() && ! $force_oauth_refresh ) {
			$auth_token = $this->auth->access_token( true );
			if ( '' !== $auth_token ) {
				$result = $this->connection->connect_dossier( $dossier_id, $auth_token, 1 );
			}
		}
		if ( empty( $result['ok'] ) || empty( $result['dossier_token'] ) ) {
			$this->logger->warning( 'Wizard could not automatically restore Octopus dossier session.', array( 'dossier_id' => $dossier_id, 'status' => isset( $result['status'] ) ? (int) $result['status'] : 0, 'auth_mode' => $this->auth->method() ) );
			return '';
		}
		if ( ! $this->tokens->put_dossier_token( $result['dossier_token'] ) ) {
			return '';
		}

		$now = time();
		$this->state->set_meta( 'octopus_dossier_session_started_at', $now );
		$this->state->set_meta( 'octopus_dossier_session_expires_at', $now + self::DOSSIER_SESSION_DISPLAY_SECONDS );
		$this->state->set_meta( 'octopus_dossier_session_refreshed_at', current_time( 'mysql', true ) );
		$this->logger->info( 'Wizard automatically restored Octopus dossier session.', array( 'dossier_id' => $dossier_id, 'octopus_write' => false ) );
		return (string) $result['dossier_token'];
	}

	private function eu_country_options() {
		$codes = array(
			'AT' => 'Oostenrijk', 'BG' => 'Bulgarije', 'HR' => 'Kroatië', 'CY' => 'Cyprus', 'CZ' => 'Tsjechië',
			'DK' => 'Denemarken', 'EE' => 'Estland', 'FI' => 'Finland', 'FR' => 'Frankrijk', 'DE' => 'Duitsland',
			'GR' => 'Griekenland', 'HU' => 'Hongarije', 'IE' => 'Ierland', 'IT' => 'Italië', 'LV' => 'Letland',
			'LT' => 'Litouwen', 'LU' => 'Luxemburg', 'MT' => 'Malta', 'NL' => 'Nederland', 'PL' => 'Polen',
			'PT' => 'Portugal', 'RO' => 'Roemenië', 'SK' => 'Slowakije', 'SI' => 'Slovenië', 'ES' => 'Spanje',
			'SE' => 'Zweden',
		);
		return $codes;
	}

	private function non_eu_country_options() {
		$all = array();
		if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) && is_object( WC()->countries ) && method_exists( WC()->countries, 'get_countries' ) ) {
			$all = WC()->countries->get_countries();
		}
		if ( empty( $all ) ) {
			$all = array(
				'GB' => 'Verenigd Koninkrijk', 'CH' => 'Zwitserland', 'NO' => 'Noorwegen', 'US' => 'Verenigde Staten',
				'CA' => 'Canada', 'AU' => 'Australië', 'NZ' => 'Nieuw-Zeeland', 'JP' => 'Japan',
			);
		}
		$eu = array_merge( array( 'BE' ), array_keys( $this->eu_country_options() ) );
		$result = array();
		foreach ( $all as $code => $name ) {
			$code = strtoupper( sanitize_text_field( (string) $code ) );
			if ( '' === $code || in_array( $code, $eu, true ) ) {
				continue;
			}
			$result[ $code ] = sanitize_text_field( (string) $name );
		}
		asort( $result, SORT_NATURAL | SORT_FLAG_CASE );
		return $result;
	}

	/**
	 * Preload the eligible sales journals for every open Octopus bookyear. This
	 * allows Step 4 to remain one screen with two selectors instead of sending a
	 * customer through a separate technical fetch step.
	 */
	private function prepare_accounting_choices( $force = false ) {
		$state      = $this->state->get();
		$dossier_id = isset( $state['meta']['octopus_selected_dossier_id'] ) ? absint( $state['meta']['octopus_selected_dossier_id'] ) : 0;
		$bookyears  = isset( $state['meta']['octopus_bookyears'] ) && is_array( $state['meta']['octopus_bookyears'] ) ? $state['meta']['octopus_bookyears'] : array();
		$existing   = isset( $state['meta']['octopus_journals_by_bookyear'] ) && is_array( $state['meta']['octopus_journals_by_bookyear'] ) ? $state['meta']['octopus_journals_by_bookyear'] : array();

		if ( $dossier_id <= 0 || empty( $bookyears ) ) {
			return false;
		}
		if ( ! $force && ! empty( $existing ) ) {
			return true;
		}

		$choices = array();
		foreach ( $bookyears as $bookyear ) {
			if ( ! is_array( $bookyear ) || empty( $bookyear['id'] ) || ! empty( $bookyear['closed'] ) ) {
				continue;
			}
			$bookyear_id = absint( $bookyear['id'] );
			$result = $this->read_with_dossier_session(
				$dossier_id,
				function ( $dossier_token ) use ( $dossier_id, $bookyear_id ) {
					return $this->connection->get_journals( $dossier_id, $bookyear_id, $dossier_token );
				}
			);
			if ( empty( $result['ok'] ) ) {
				$status = isset( $result['status'] ) ? (int) $result['status'] : 0;
				if ( ! empty( $result['auth_required'] ) || 401 === $status ) {
					$this->set_config_error( SupportCode::DOSSIER_SESSION_EXPIRED, __( 'De veilige Octopus-verbinding kon niet automatisch worden vernieuwd. Je keuzes blijven bewaard. Vernieuw de verbinding en ga daarna hier verder.', 'bros-webshop-connector-for-octopus' ) );
					return false;
				}
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				$this->set_config_error( SupportCode::JOURNALS_READ_FAILED, sprintf( __( 'De verkoopdagboeken van een open boekjaar konden niet worden opgehaald (HTTP %d). Probeer opnieuw.', 'bros-webshop-connector-for-octopus' ), $status ) );
				continue;
			}
			$choices[ $bookyear_id ] = isset( $result['journals'] ) && is_array( $result['journals'] ) ? $result['journals'] : array();
		}

		$this->state->set_meta( 'octopus_journals_by_bookyear', $choices );
		$selected_bookyear_id = isset( $state['meta']['octopus_selected_bookyear_id'] ) ? absint( $state['meta']['octopus_selected_bookyear_id'] ) : 0;
		if ( $selected_bookyear_id > 0 && isset( $choices[ $selected_bookyear_id ] ) ) {
			$this->state->set_meta( 'octopus_journals', $choices[ $selected_bookyear_id ] );
		}
		$this->logger->info( 'Sales-journal choices preloaded read-only for customer-facing Step 4.', array( 'dossier_id' => $dossier_id, 'bookyears_with_journals' => count( $choices ), 'octopus_write' => false ) );
		return ! empty( $choices );
	}

	private function try_auto_bookyear_and_journal() {
		$state = $this->state->get();
		if ( ! empty( $state['meta']['octopus_selected_bookyear_id'] ) && ! empty( $state['meta']['octopus_selected_journal_key'] ) ) {
			return true;
		}

		$bookyears  = isset( $state['meta']['octopus_bookyears'] ) && is_array( $state['meta']['octopus_bookyears'] ) ? $state['meta']['octopus_bookyears'] : array();
		$selected   = $this->safe_auto_bookyear( $bookyears );
		if ( ! $selected ) {
			return false;
		}

		$bookyear_id = absint( $selected['id'] );
		$choices = isset( $state['meta']['octopus_journals_by_bookyear'] ) && is_array( $state['meta']['octopus_journals_by_bookyear'] ) ? $state['meta']['octopus_journals_by_bookyear'] : array();
		if ( empty( $choices[ $bookyear_id ] ) ) {
			$this->prepare_accounting_choices();
			$state   = $this->state->get();
			$choices = isset( $state['meta']['octopus_journals_by_bookyear'] ) && is_array( $state['meta']['octopus_journals_by_bookyear'] ) ? $state['meta']['octopus_journals_by_bookyear'] : array();
		}
		$journals = isset( $choices[ $bookyear_id ] ) && is_array( $choices[ $bookyear_id ] ) ? $choices[ $bookyear_id ] : array();

		$this->state->set_meta( 'octopus_selected_bookyear_id', $bookyear_id );
		$this->state->set_meta( 'octopus_selected_bookyear_label', $this->bookyear_label( $selected ) );
		$this->state->set_meta( 'octopus_bookyear_auto_selected', true );
		$this->state->set_meta( 'octopus_journals', $journals );

		$eligible = $this->eligible_journals( $journals );
		if ( 1 !== count( $eligible ) ) {
			$this->state->set_meta( 'octopus_selected_journal_key', '' );
			$this->state->set_meta( 'octopus_selected_journal_name', '' );
			return false;
		}

		$this->store_selected_journal( reset( $eligible ), true, false );
		$this->logger->info( 'Bookyear and sales journal preselected because both choices were unambiguous; customer confirmation is still required.', array( 'bookyear_id' => $bookyear_id, 'journal_key' => reset( $eligible )['key'], 'octopus_write' => false ) );
		return true;
	}


	/**
	 * Refresh the next invoice/document number from the specific Octopus sell
	 * journal endpoint. This is read-only and exists because the generic journal
	 * list does not expose nextDocumentNumber in JournalServiceData.
	 */
	private function refresh_selected_journal_numbering() {
		$state       = $this->state->get();
		$dossier_id  = isset( $state['meta']['octopus_selected_dossier_id'] ) ? absint( $state['meta']['octopus_selected_dossier_id'] ) : 0;
		$bookyear_id = isset( $state['meta']['octopus_selected_bookyear_id'] ) ? absint( $state['meta']['octopus_selected_bookyear_id'] ) : 0;
		$journal_key = isset( $state['meta']['octopus_selected_journal_key'] ) ? sanitize_text_field( (string) $state['meta']['octopus_selected_journal_key'] ) : '';
		$current     = isset( $state['meta']['octopus_selected_journal_next_document_number'] ) ? (int) $state['meta']['octopus_selected_journal_next_document_number'] : 0;

		$this->state->set_meta( 'octopus_numbering_check_error', array() );

		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal_key ) {
			return false;
		}

		// A fresh value already obtained in this wizard session can be reused.
		if ( $current > 0 && ! empty( $state['meta']['octopus_numbering_checked_at'] ) ) {
			return true;
		}

		$result = $this->read_with_dossier_session(
			$dossier_id,
			function ( $dossier_token ) use ( $dossier_id, $bookyear_id, $journal_key ) {
				return $this->connection->get_sell_journal_detail( $dossier_id, $bookyear_id, $journal_key, $dossier_token );
			}
		);
		if ( ! empty( $result['auth_required'] ) ) {
			$this->state->set_meta(
				'octopus_numbering_check_error',
				array(
					'code'    => SupportCode::DOSSIER_SESSION_EXPIRED,
					'message' => __( 'De veilige Octopus-verbinding kon niet automatisch worden vernieuwd. Je instellingen blijven bewaard. Vernieuw de verbinding om de factuurnummering opnieuw te controleren.', 'bros-webshop-connector-for-octopus' ),
				)
			);
			return false;
		}
		if ( empty( $result['ok'] ) ) {
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$message = sprintf( __( 'Het gekozen verkoopdagboek kon niet volledig worden gecontroleerd (HTTP %d).', 'bros-webshop-connector-for-octopus' ), (int) $result['status'] );
			if ( ! empty( $result['message'] ) ) {
				$message .= ' ' . sanitize_text_field( $result['message'] );
			}
			$this->state->set_meta( 'octopus_numbering_check_error', array( 'code' => SupportCode::JOURNAL_DETAIL_READ_FAILED, 'message' => $message ) );
			$this->logger->warning( 'Selected Octopus sell journal detail read failed.', array( 'journal_key' => $journal_key, 'status' => (int) $result['status'], 'support_code' => SupportCode::JOURNAL_DETAIL_READ_FAILED ) );
			return false;
		}

		$next = isset( $result['next_document_number'] ) ? (int) $result['next_document_number'] : 0;
		if ( $next <= 0 ) {
			$this->state->set_meta(
				'octopus_numbering_check_error',
				array(
					'code'    => SupportCode::JOURNAL_NUMBER_UNAVAILABLE,
					'message' => __( 'Octopus heeft het verkoopdagboek gelezen, maar gaf geen bruikbaar volgend documentnummer terug. De connector wijzigt de nummering niet automatisch.', 'bros-webshop-connector-for-octopus' ),
				)
			);
			return false;
		}

		$this->state->set_meta( 'octopus_selected_journal_next_document_number', $next );
		$this->state->set_meta( 'octopus_numbering_checked_at', current_time( 'mysql', true ) );
		$this->state->set_meta( 'octopus_numbering_check_error', array() );
		$this->logger->info( 'Selected Octopus sell journal next document number refreshed read-only.', array( 'journal_key' => $journal_key, 'next_document_number' => $next, 'octopus_write' => false ) );
		return true;
	}

	private function safe_auto_bookyear( array $bookyears ) {
		$open = array_values( array_filter( $bookyears, static function ( $item ) { return is_array( $item ) && ! empty( $item['id'] ) && empty( $item['closed'] ); } ) );
		if ( empty( $open ) ) {
			return null;
		}

		$today   = current_time( 'Y-m-d' );
		$current = array();
		foreach ( $open as $bookyear ) {
			$from = isset( $bookyear['start_date'] ) ? substr( (string) $bookyear['start_date'], 0, 10 ) : '';
			$to   = isset( $bookyear['end_date'] ) ? substr( (string) $bookyear['end_date'], 0, 10 ) : '';
			if ( '' !== $from && '' !== $to && $today >= $from && $today <= $to ) {
				$current[] = $bookyear;
			}
		}

		if ( 1 === count( $current ) ) {
			return reset( $current );
		}
		if ( 1 === count( $open ) ) {
			return reset( $open );
		}
		return null;
	}

	private function eligible_journals( array $journals ) {
		return array_values( array_filter( $journals, static function ( $journal ) { return is_array( $journal ) && ! empty( $journal['eligible'] ); } ) );
	}

	private function store_selected_journal( array $selected, $automatic, $clear_mapping = true ) {
		if ( $clear_mapping ) {
			$this->clear_mapping_state();
		}
		$this->state->set_meta( 'octopus_selected_journal_key', $selected['key'] );
		$this->state->set_meta( 'octopus_selected_journal_name', $selected['name'] );
		$this->state->set_meta( 'octopus_selected_journal_insertion_type', (int) $selected['insertion_type'] );
		$this->state->set_meta( 'octopus_selected_journal_currency', $selected['currency_code'] );
		$current_state = $this->state->get();
		$current_meta  = isset( $current_state['meta'] ) && is_array( $current_state['meta'] ) ? $current_state['meta'] : array();
		$credit_same   = ! array_key_exists( 'octopus_credit_journal_same_as_sales', $current_meta ) || ! empty( $current_meta['octopus_credit_journal_same_as_sales'] );
		if ( $credit_same || empty( $current_meta['octopus_selected_credit_journal_key'] ) ) {
			$this->state->set_meta( 'octopus_selected_credit_journal_key', strtoupper( sanitize_text_field( (string) $selected['key'] ) ) );
			$this->state->set_meta( 'octopus_selected_credit_journal_name', isset( $selected['name'] ) ? sanitize_text_field( (string) $selected['name'] ) : '' );
			$this->state->set_meta( 'octopus_credit_journal_same_as_sales', true );
		}
		$this->state->set_meta( 'octopus_selected_journal_next_document_number', isset( $selected['next_document_number'] ) ? (int) $selected['next_document_number'] : 0 );
		$this->state->set_meta( 'octopus_selected_journal_last_document_number', isset( $selected['last_document_number'] ) ? (int) $selected['last_document_number'] : 0 );
		$this->state->set_meta( 'octopus_numbering_checked_at', '' );
		$this->state->set_meta( 'octopus_numbering_check_error', array() );
		$this->state->set_meta( 'octopus_journal_auto_selected', (bool) $automatic );
		$this->state->mark_completed( 'bookyear_journal' );
		$this->save_current_dossier_profile();
		$this->logger->info( 'Octopus bookyear and sales journal confirmed locally.', array( 'journal_key' => $selected['key'], 'automatic' => (bool) $automatic, 'octopus_write' => false ) );
	}

	private function ensure_mapping_data() {
		$state       = $this->state->get();
		$dossier_id  = isset( $state['meta']['octopus_selected_dossier_id'] ) ? absint( $state['meta']['octopus_selected_dossier_id'] ) : 0;
		$bookyear_id = isset( $state['meta']['octopus_selected_bookyear_id'] ) ? absint( $state['meta']['octopus_selected_bookyear_id'] ) : 0;
		$account_key = $dossier_id . ':' . $bookyear_id;
		$vat_key     = (string) $dossier_id;
		$account_cache = isset( $state['meta']['octopus_accounts_cache'] ) && is_array( $state['meta']['octopus_accounts_cache'] ) ? $state['meta']['octopus_accounts_cache'] : array();
		$vat_cache     = isset( $state['meta']['octopus_vat_codes_cache'] ) && is_array( $state['meta']['octopus_vat_codes_cache'] ) ? $state['meta']['octopus_vat_codes_cache'] : array();

		$this->clear_mapping_error();

		$accounts = isset( $account_cache[ $account_key ]['data'] ) && is_array( $account_cache[ $account_key ]['data'] ) ? $account_cache[ $account_key ]['data'] : array();
		$vat_codes = isset( $vat_cache[ $vat_key ]['data'] ) && is_array( $vat_cache[ $vat_key ]['data'] ) ? $vat_cache[ $vat_key ]['data'] : array();

		if ( empty( $accounts ) || empty( $vat_codes ) ) {
			if ( empty( $accounts ) ) {
				$accounts_result = $this->read_with_dossier_session(
					$dossier_id,
					function ( $dossier_token ) use ( $dossier_id, $bookyear_id ) {
						return $this->connection->get_accounts( $dossier_id, $bookyear_id, $dossier_token );
					}
				);
				if ( empty( $accounts_result['ok'] ) ) {
					if ( ! empty( $accounts_result['auth_required'] ) || 401 === (int) ( isset( $accounts_result['status'] ) ? $accounts_result['status'] : 0 ) ) {
						$this->set_mapping_error( SupportCode::MAPPING_SESSION_EXPIRED, __( 'De veilige Octopus-verbinding kon niet automatisch worden vernieuwd. Je instellingen blijven bewaard. Vernieuw de verbinding en open deze stap opnieuw.', 'bros-webshop-connector-for-octopus' ) );
						return false;
					}
					/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
					$message = sprintf( __( 'De Octopus-rekeningen konden niet veilig worden opgehaald (HTTP %d).', 'bros-webshop-connector-for-octopus' ), (int) $accounts_result['status'] );
					if ( ! empty( $accounts_result['message'] ) ) {
						$message .= ' ' . sanitize_text_field( $accounts_result['message'] );
					}
					$this->set_mapping_error( SupportCode::ACCOUNTS_READ_FAILED, $message );
					return false;
				}
				$accounts = $accounts_result['accounts'];
				$account_cache[ $account_key ] = array( 'data' => $accounts, 'loaded_at' => current_time( 'mysql', true ) );
				$this->state->set_meta( 'octopus_accounts_cache', $account_cache );
			}

			if ( empty( $vat_codes ) ) {
				$vat_result = $this->read_with_dossier_session(
					$dossier_id,
					function ( $dossier_token ) use ( $dossier_id ) {
						return $this->connection->get_vat_codes( $dossier_id, $dossier_token );
					}
				);
				if ( empty( $vat_result['ok'] ) ) {
					if ( ! empty( $vat_result['auth_required'] ) || 401 === (int) ( isset( $vat_result['status'] ) ? $vat_result['status'] : 0 ) ) {
						$this->set_mapping_error( SupportCode::MAPPING_SESSION_EXPIRED, __( 'De veilige Octopus-verbinding kon niet automatisch worden vernieuwd. Je instellingen blijven bewaard. Vernieuw de verbinding en open deze stap opnieuw.', 'bros-webshop-connector-for-octopus' ) );
						return false;
					}
					/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
					$message = sprintf( __( 'De Octopus-btw-codes konden niet veilig worden opgehaald (HTTP %d).', 'bros-webshop-connector-for-octopus' ), (int) $vat_result['status'] );
					if ( ! empty( $vat_result['message'] ) ) {
						$message .= ' ' . sanitize_text_field( $vat_result['message'] );
					}
					$this->set_mapping_error( SupportCode::VAT_CODES_READ_FAILED, $message );
					return false;
				}
				$vat_codes = $vat_result['vat_codes'];
				$vat_cache[ $vat_key ] = array( 'data' => $vat_codes, 'loaded_at' => current_time( 'mysql', true ) );
				$this->state->set_meta( 'octopus_vat_codes_cache', $vat_cache );
			}
		}

		$tax_data  = $this->tax_profile->discover();
		$profiles  = isset( $tax_data['profiles'] ) && is_array( $tax_data['profiles'] ) ? $tax_data['profiles'] : array();
		$proposals = $this->mapping_proposals->propose( $profiles, $vat_codes, $accounts );
		$sales_vat_matrix_status = SalesVatMatrix::inspect( $vat_codes, $accounts );

		$this->state->set_meta( 'octopus_accounts', $accounts );
		$this->state->set_meta( 'octopus_vat_codes', $vat_codes );
		$this->state->set_meta( 'woo_tax_profiles', $profiles );
		$this->state->set_meta( 'woo_taxes_enabled', ! empty( $tax_data['taxes_enabled'] ) );
		$this->state->set_meta( 'mapping_proposals', $proposals );
		$this->state->set_meta( 'sales_vat_matrix_status', $sales_vat_matrix_status );
		$this->state->set_meta( 'mapping_source_dossier_id', $dossier_id );
		$this->state->set_meta( 'mapping_source_bookyear_id', $bookyear_id );
		$this->state->set_meta( 'mapping_loaded_at', current_time( 'mysql', true ) );
		$this->logger->info( 'Step 5 mapping source data loaded read-only; Octopus source data is cached to protect low daily rate limits.', array( 'accounts' => count( $accounts ), 'vat_codes' => count( $vat_codes ), 'woo_tax_profiles' => count( $profiles ), 'octopus_write' => false ) );
		return true;
	}

	private function saved_mapping_still_valid( array $mapping ) {
		if ( empty( $mapping ) ) {
			return false;
		}

		$state      = $this->state->get();
		$profiles   = isset( $state['meta']['woo_tax_profiles'] ) && is_array( $state['meta']['woo_tax_profiles'] ) ? $state['meta']['woo_tax_profiles'] : array();
		$vat_codes  = isset( $state['meta']['octopus_vat_codes'] ) && is_array( $state['meta']['octopus_vat_codes'] ) ? $state['meta']['octopus_vat_codes'] : array();
		$accounts   = isset( $state['meta']['octopus_accounts'] ) && is_array( $state['meta']['octopus_accounts'] ) ? $state['meta']['octopus_accounts'] : array();

		$base_profiles = array_values( array_filter( $profiles, static function ( $profile ) { return is_array( $profile ) && ! empty( $profile['is_base_rate'] ); } ) );
		if ( empty( $base_profiles ) || count( $mapping ) !== count( $base_profiles ) ) {
			return false;
		}

		foreach ( $base_profiles as $profile ) {
			if ( ! is_array( $profile ) || empty( $profile['id'] ) || empty( $profile['is_base_rate'] ) ) {
				return false;
			}
			$id = sanitize_key( (string) $profile['id'] );
			if ( empty( $mapping[ $id ] ) || ! is_array( $mapping[ $id ] ) ) {
				return false;
			}
			$row = $mapping[ $id ];
			$vat = isset( $row['vat_code'] ) ? sanitize_text_field( (string) $row['vat_code'] ) : '';
			$account = isset( $row['account_number'] ) ? absint( $row['account_number'] ) : 0;
			if ( ! $this->valid_sell_vat_code( $vat_codes, $vat ) || ! $this->valid_account_number( $accounts, $account ) ) {
				return false;
			}
		}

		return true;
	}

	private function valid_sell_vat_code( array $vat_codes, $code ) {
		foreach ( $vat_codes as $vat_code ) {
			if ( is_array( $vat_code ) && isset( $vat_code['code'], $vat_code['type'] ) && (string) $vat_code['code'] === (string) $code && 2 === (int) $vat_code['type'] ) {
				return true;
			}
		}
		return false;
	}

	private function sell_vat_code_rate( array $vat_codes, $code ) {
		$code = strtoupper( sanitize_text_field( (string) $code ) );
		if ( '' === $code ) {
			return null;
		}
		foreach ( $vat_codes as $vat_code ) {
			if ( ! is_array( $vat_code ) || ! isset( $vat_code['code'], $vat_code['type'] ) || 2 !== (int) $vat_code['type'] ) {
				continue;
			}
			if ( strtoupper( (string) $vat_code['code'] ) === $code ) {
				return isset( $vat_code['base_percentage'] ) ? (float) $vat_code['base_percentage'] : 0.0;
			}
		}
		return null;
	}

	private function valid_account_number( array $accounts, $number ) {
		foreach ( $accounts as $account ) {
			if ( is_array( $account ) && isset( $account['number'] ) && (int) $account['number'] === (int) $number ) {
				return true;
			}
		}
		return false;
	}

	private function set_mapping_error( $code, $message ) {
		$this->state->set_meta( 'octopus_mapping_error', array( 'code' => sanitize_text_field( $code ), 'message' => sanitize_text_field( $message ) ) );
	}

	private function clear_mapping_error() {
		$this->state->set_meta( 'octopus_mapping_error', array() );
	}

	private function clear_mapping_state( $clear_source_cache = false ) {
		$this->state->set_meta( 'installation_finished_at', '' );
		foreach ( array( 'octopus_accounts', 'octopus_vat_codes', 'woo_tax_profiles', 'mapping_proposals', 'mapping_loaded_at', 'mapping_source_dossier_id', 'mapping_source_bookyear_id', 'accounting_mapping', 'mapping_edit_draft', 'accounting_mapping_confirmed_at', 'eu_b2c_account_rules', 'eu_b2c_oss_rules', 'non_eu_export_account_rules', 'nl_b2c_mode', 'nl_b2b_service_vat_code', 'non_eu_export_vat_code', 'non_eu_export_account_number', 'octopus_mapping_error', 'sales_vat_matrix_status' ) as $key ) {
			if ( 'nl_b2c_mode' === $key ) {
				$value = 'be_threshold';
			} elseif ( in_array( $key, array( 'mapping_loaded_at', 'accounting_mapping_confirmed_at', 'nl_b2b_service_vat_code', 'non_eu_export_vat_code' ), true ) ) {
				$value = '';
			} elseif ( in_array( $key, array( 'mapping_source_dossier_id', 'mapping_source_bookyear_id', 'non_eu_export_account_number' ), true ) ) {
				$value = 0;
			} else {
				$value = array();
			}
			$this->state->set_meta( $key, $value );
		}
		if ( $clear_source_cache ) {
			$this->state->set_meta( 'octopus_accounts_cache', array() );
			$this->state->set_meta( 'octopus_vat_codes_cache', array() );
		}
	}

	/**
	 * Capability check that precedes every wizard action. Since 1.0.6 each handler
	 * verifies its own nonce directly after this call with check_admin_referer().
	 */
	private function guard_capability() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten voor deze actie.', 'bros-webshop-connector-for-octopus' ), esc_html( SupportCode::WIZARD_CAPABILITY_FAILED ), array( 'response' => 403 ) );
		}
	}

	private function redirect_to_wizard() {
		// v0.6.4: the six-step guided flow belongs to Start. Keep every wizard
		// action on the same menu item instead of bouncing between Start and
		// Instellingen.
		wp_safe_redirect( admin_url( 'admin.php?page=bros-octopus-free-connector&mode=wizard' ) );
		exit;
	}

	private function user_facing_progress( $step, $selected_dossier_id, $selected_journal_key, $mapping_confirmed, $preflight_ready ) {
		switch ( $step ) {
			case 'welcome':
				return 0;
			case 'octopus_connect':
				return $selected_dossier_id ? 33 : 17;
			case 'system_check':
				// Not an interactive step; only shown when the check is blocking.
				return 33;
			case 'accounting_setup':
				return $mapping_confirmed ? 83 : ( '' !== (string) $selected_journal_key ? 60 : 50 );
			case 'invoice_preflight':
				return $preflight_ready ? 100 : 83;
			default:
				return 0;
		}
	}

	private function navigation_state( $step, $selected_dossier_id, $selected_journal_key, $mapping_confirmed ) {
		return array(
			array( 'key' => 'welcome', 'label' => __( '1. Welkom', 'bros-webshop-connector-for-octopus' ), 'available' => true, 'current' => 'welcome' === $step ),
			array( 'key' => 'octopus_connect', 'label' => __( '2. Octopus', 'bros-webshop-connector-for-octopus' ), 'available' => true, 'current' => 'octopus_connect' === $step ),
			array( 'key' => 'accounting_setup', 'label' => __( '3. Boekjaar & dagboeken', 'bros-webshop-connector-for-octopus' ), 'available' => (bool) $selected_dossier_id && SystemStatus::requirements_pass(), 'current' => 'accounting_setup' === $step || 'system_check' === $step ),
			array( 'key' => 'invoice_preflight', 'label' => __( '4. Klaar', 'bros-webshop-connector-for-octopus' ), 'available' => (bool) $mapping_confirmed, 'current' => 'invoice_preflight' === $step ),
		);
	}

}
