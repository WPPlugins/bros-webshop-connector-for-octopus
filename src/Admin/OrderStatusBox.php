<?php

namespace Bros\OctopusWooFree\Admin;

use Bros\OctopusWooFree\Domain\Runtime\RuntimeGate;
use Bros\OctopusWooFree\Domain\Invoice\PaidOrderProcessor;
use Bros\OctopusWooFree\Domain\Invoice\BookThroughQueue;
use Bros\OctopusWooFree\Domain\Status\OrderStatusProjector;
use Bros\OctopusWooFree\Support\SupportCode;
use Bros\OctopusWooFree\Domain\Tax\CustomerClassifier;
use Bros\OctopusWooFree\Domain\Tax\VatRegimeResolver;
use Bros\OctopusWooFree\Config\LanguagePreference;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class OrderStatusBox {
	/** @var RuntimeGate */
	private $gate;

	/** @var PaidOrderProcessor */
	private $processor;

	/** @var BookThroughQueue */
	private $bookthrough_queue;

	/** @var OrderStatusProjector */
	private $status_projector;

	public function __construct( RuntimeGate $gate, PaidOrderProcessor $processor, BookThroughQueue $bookthrough_queue, OrderStatusProjector $status_projector ) {
		$this->gate              = $gate;
		$this->processor         = $processor;
		$this->bookthrough_queue = $bookthrough_queue;
		$this->status_projector  = $status_projector;
	}

	public function register() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ) );
		add_action( 'admin_post_bros_octopus_free_repair_relation', array( $this, 'handle_relation_repair' ) );
		add_action( 'admin_post_bros_octopus_free_run_order_batch_now', array( $this, 'handle_run_batch_now' ) );
		add_action( 'admin_post_bros_octopus_free_recover_bookthrough_queue', array( $this, 'handle_bookthrough_recovery' ) );
		add_action( 'admin_post_bros_octopus_free_recover_credit_bookthrough', array( $this, 'handle_credit_bookthrough_recovery' ) );
		add_action( 'admin_post_bros_octopus_free_skip_b2c_delivery', array( $this, 'handle_skip_b2c_delivery' ) );
		add_action( 'admin_post_bros_octopus_free_retry_octopus_send', array( $this, 'handle_octopus_send_retry' ) );
		add_action( 'admin_notices', array( $this, 'render_recovery_admin_notice' ) );
		// 1.0.11-test: live status refresh. If a displayed batch is genuinely overdue,
		// the same endpoint may perform one guarded local watchdog recovery.
		add_action( 'wp_ajax_bros_octopus_free_refresh_status_panel', array( $this, 'ajax_refresh_status_panel' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/** Order screen script (classic and HPOS): recovery confirmations and the live status refresh. */
	public function enqueue_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( (string) $screen->id, $this->order_screen_ids(), true ) ) {
			return;
		}

		wp_enqueue_script( 'bros-octopus-free-order-status-box', BROS_OCTOPUS_FREE_URL . 'assets/js/order-status-box.js', array(), BROS_OCTOPUS_FREE_VERSION, true );
		wp_localize_script(
			'bros-octopus-free-order-status-box',
			'brosOctopusFreeOrderStatusBox',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'adminPostUrl' => admin_url( 'admin-post.php' ),
			)
		);
	}

	private function order_screen_ids() {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		return array_values( array_unique( array_filter( $screens ) ) );
	}

	public function add_meta_boxes() {
		foreach ( $this->order_screen_ids() as $screen ) {
			add_meta_box(
				'bros-octopus-free-order-status',
				__( 'B.R.O.S. Webshop Connector status', 'bros-webshop-connector-for-octopus' ),
				array( $this, 'render' ),
				$screen,
				'side',
				'high'
			);
		}
	}

	public function handle_relation_repair() {
		if ( ! current_user_can( 'manage_bros_connector_free' ) ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten om de Octopus-klantkoppeling te herstellen.', 'bros-webshop-connector-for-octopus' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- read only to verify the order-bound nonce directly below.
		$order_id = isset( $_GET['order_id'] )
			? absint( wp_unslash( $_GET['order_id'] ) )
			: ( isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0 );
		$nonce = isset( $_GET['bros_octopus_free_relation_nonce'] )
			? sanitize_text_field( wp_unslash( $_GET['bros_octopus_free_relation_nonce'] ) )
			: ( isset( $_POST['bros_octopus_free_relation_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['bros_octopus_free_relation_nonce'] ) ) : '' );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		if ( $order_id <= 0 || ! wp_verify_nonce( $nonce, 'bros_octopus_free_repair_relation_' . $order_id ) ) {
			wp_die( esc_html__( 'De beveiligingscontrole voor het herstellen van de klantkoppeling is mislukt.', 'bros-webshop-connector-for-octopus' ) );
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			wp_die( esc_html__( 'De WooCommerce-bestelling kon niet worden gevonden.', 'bros-webshop-connector-for-octopus' ) );
		}

		$code = (string) $order->get_meta( '_bros_octopus_free_support_code', true );
		$doc  = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		if ( SupportCode::RELATION_IDENTITY_MISMATCH !== $code || $doc > 0 ) {
			$order->add_order_note( __( 'B.R.O.S. klantkoppeling herstellen is overgeslagen: deze order staat niet meer in de veilige REL-207-herstelstatus of heeft al een Octopus-factuur.', 'bros-webshop-connector-for-octopus' ) );
			$this->redirect_to_order( $order_id );
		}

		$order->update_meta_data( '_bros_octopus_free_relation_repair_requested', 'yes' );
		$order->update_meta_data( '_bros_octopus_free_relation_repair_requested_at', current_time( 'mysql', true ) );
		$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Klantkoppeling herstellen gestart. B.R.O.S. controleert de actuele facturatie-identiteit opnieuw en overschrijft geen bestaande Octopus-relaties.', 'bros-webshop-connector-for-octopus' ) );
		$order->save();
		$order->add_order_note( __( 'B.R.O.S. self-service: beheerder heeft bevestigd dat de actuele facturatiegegevens correct zijn. Veilige relatieherstelroute gestart.', 'bros-webshop-connector-for-octopus' ) );

		$this->processor->process( $order );
		$this->redirect_to_order( $order_id );
	}



	/**
	 * 1.0.47-test: this handler used to also accept route=invoice, but no UI
	 * element ever linked that branch (confirmed by a repo-wide search: the
	 * only rendered link to this action always passes route=credit, see the
	 * "Opnieuw controleren" button in render_status_panel_body()). Removed
	 * the dead invoice branch and the route parameter entirely; this now
	 * exclusively supports the credit-note F12 recheck flow. The nonce
	 * action/field names, the capability check, JournalLock, the duplicate
	 * guard and process_bookthrough_batch() itself are all unchanged.
	 */
	public function handle_run_batch_now() {
		if ( ! current_user_can( 'manage_bros_connector_free' ) ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten om de Octopus-wachtrij handmatig te verwerken.', 'bros-webshop-connector-for-octopus' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- read only to verify the order-bound nonce directly below.
		$order_id = isset( $_GET['order_id'] )
			? absint( wp_unslash( $_GET['order_id'] ) )
			: ( isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0 );
		$nonce = isset( $_GET['bros_octopus_free_batch_nonce'] )
			? sanitize_text_field( wp_unslash( $_GET['bros_octopus_free_batch_nonce'] ) )
			: ( isset( $_POST['bros_octopus_free_batch_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['bros_octopus_free_batch_nonce'] ) ) : '' );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing

		if ( $order_id <= 0 || ! wp_verify_nonce( $nonce, 'bros_octopus_free_run_order_batch_now_' . $order_id ) ) {
			wp_die( esc_html__( 'De beveiligingscontrole voor de handmatige verwerking is mislukt.', 'bros-webshop-connector-for-octopus' ) );
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			wp_die( esc_html__( 'De WooCommerce-bestelling kon niet worden gevonden.', 'bros-webshop-connector-for-octopus' ) );
		}

		$document_label = __( 'creditnota', 'bros-webshop-connector-for-octopus' );
		$refund_id = absint( $order->get_meta( '_bros_octopus_free_last_refund_id', true ) );
		$refund    = $this->credit_refund_for_order( $order, $refund_id );
		if ( ! $refund ) {
			$order->add_order_note( __( 'B.R.O.S. handmatige creditnotabatch niet uitgevoerd: de gekoppelde WooCommerce-refund kon niet worden gevonden.', 'bros-webshop-connector-for-octopus' ) );
			$this->redirect_to_order( $order_id );
		}

		$dossier_id  = absint( $refund->get_meta( '_bros_octopus_free_credit_dossier_id', true ) );
		$bookyear_id = absint( $refund->get_meta( '_bros_octopus_free_credit_bookyear_id', true ) );
		$journal     = strtoupper( sanitize_text_field( (string) $refund->get_meta( '_bros_octopus_free_credit_journal', true ) ) );
		$document_nr = absint( $refund->get_meta( '_bros_octopus_free_credit_document_nr', true ) );
		$booked      = strtoupper( (string) $refund->get_meta( '_bros_octopus_free_credit_bookthrough_status', true ) );

		$valid_bookthrough_states = array( 'WACHT OP BATCH', 'MANUAL_BOOKTHROUGH_REQUIRED' );

		if (
			! in_array( $booked, $valid_bookthrough_states, true )
			|| $dossier_id <= 0
			|| $bookyear_id <= 0
			|| '' === $journal
			|| $document_nr <= 0
			|| ! $this->gate->can_bookthrough_dossier( $dossier_id )
		) {
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$order->add_order_note( sprintf( __( 'B.R.O.S. handmatige batch niet uitgevoerd: deze %s staat niet meer in een geldige wachtrijstatus.', 'bros-webshop-connector-for-octopus' ), $document_label ) );
			$this->redirect_to_order( $order_id );
		}

		if ( $this->bookthrough_queue->count_for( $dossier_id, $bookyear_id, $journal ) <= 0 ) {
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$order->add_order_note( sprintf( __( 'B.R.O.S. handmatige batch niet uitgevoerd: er staat voor deze %s geen document meer te wachten in het Octopus-dagboek.', 'bros-webshop-connector-for-octopus' ), $document_label ) );
			$this->redirect_to_order( $order_id );
		}

		$manual_credit_recheck = 'MANUAL_BOOKTHROUGH_REQUIRED' === $booked;
		$result = $this->processor->process_bookthrough_batch( $dossier_id, $bookyear_id, $journal );
		$status = isset( $result['status'] ) ? sanitize_key( (string) $result['status'] ) : 'error';

		if ( $manual_credit_recheck && 'ok' === $status ) {
			$order->add_order_note( __( 'B.R.O.S. self-service: “Opnieuw controleren” bevestigde de bestaande creditnota als doorgeboekt. Er is geen nieuwe creditnota aangemaakt.', 'bros-webshop-connector-for-octopus' ) );
		} elseif ( $manual_credit_recheck && ! empty( $result['manual_intervention'] ) ) {
			$order->add_order_note( __( 'B.R.O.S. self-service: de bestaande creditnota is nog niet als doorgeboekt bevestigd. Voer de creditnota in Octopus uit met F12 en gebruik daarna opnieuw “Opnieuw controleren”.', 'bros-webshop-connector-for-octopus' ) );
		} elseif ( 'ok' === $status ) {
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$order->add_order_note( sprintf( __( 'B.R.O.S. handmatige verwerking van de %s uitgevoerd via “Nu verwerken”. De normale batchcontroles en duplicate-beveiliging zijn behouden.', 'bros-webshop-connector-for-octopus' ), $document_label ) );
		} elseif ( 'empty' === $status ) {
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$order->add_order_note( sprintf( __( 'B.R.O.S. handmatige verwerking van de %s: er stond niets meer in de wachtrij.', 'bros-webshop-connector-for-octopus' ), $document_label ) );
		} else {
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$order->add_order_note( sprintf( __( 'B.R.O.S. handmatige verwerking van de %1$s kon niet volledig worden afgerond. Batchstatus: %2$s.', 'bros-webshop-connector-for-octopus' ), $document_label, strtoupper( $status ) ) );
		}

		$this->redirect_to_order( $order_id );
	}

	public function validate_bookthrough_recovery_request( $order_id, $nonce, $confirmation, $request_method = 'POST' ) {
		if ( ! current_user_can( 'manage_bros_connector_free' ) ) {
			return 'capability';
		}
		if ( 'POST' !== strtoupper( sanitize_text_field( (string) $request_method ) ) ) {
			return 'request_method';
		}
		if ( absint( $order_id ) <= 0 || ! wp_verify_nonce( (string) $nonce, 'bros_octopus_free_recover_bookthrough_' . absint( $order_id ) ) ) {
			return 'nonce';
		}
		if ( 'yes' !== sanitize_key( (string) $confirmation ) ) {
			return 'confirmation';
		}
		return '';
	}

	public function handle_bookthrough_recovery() {
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only to verify the order-bound nonce on the next lines.
		$nonce = isset( $_POST['bros_octopus_free_recovery_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['bros_octopus_free_recovery_nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only to verify the order-bound nonce on the next lines.
		if ( $order_id <= 0 || ! wp_verify_nonce( $nonce, 'bros_octopus_free_recover_bookthrough_' . $order_id ) ) {
			wp_die( esc_html__( 'De beveiligings- of rechtencontrole voor de handmatige doorboekbevestiging is mislukt. Er is niets gewijzigd.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 403 ) );
		}
		$confirmation = isset( $_POST['confirm_recovery'] ) ? sanitize_key( wp_unslash( $_POST['confirm_recovery'] ) ) : '';
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$request_error = $this->validate_bookthrough_recovery_request( $order_id, $nonce, $confirmation, $request_method );
		if ( '' !== $request_error ) {
			wp_die( esc_html__( 'De beveiligings- of rechtencontrole voor de handmatige doorboekbevestiging is mislukt. Er is niets gewijzigd.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 403 ) );
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			wp_die( esc_html__( 'De WooCommerce-bestelling kon niet worden gevonden. Er is niets gewijzigd.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 404 ) );
		}

		$result = $this->processor->recover_bookthrough_queue_entry( $order, function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0 );
		if ( empty( $result['ok'] ) ) {
			$reason = isset( $result['reason'] ) ? sanitize_key( (string) $result['reason'] ) : 'unknown';
			$order->add_order_note(
				sprintf(
					/* translators: %s: technical recovery reason. */
					__( 'B.R.O.S. audit: handmatige doorboekbevestiging veilig geweigerd. Reden: %s. Er is geen nieuwe factuur gemaakt en geen tweede doorboekopdracht verstuurd.', 'bros-webshop-connector-for-octopus' ),
					$reason
				)
			);
			$this->set_recovery_notice( 'error', $reason );
		} else {
			$this->set_recovery_notice( 'success' );
		}

		$this->redirect_to_order( $order_id );
	}

	/**
	 * 1.0.49-test: refund-scoped mirror of validate_bookthrough_recovery_request(),
	 * for the credit-note manual bookthrough recovery route.
	 */
	public function validate_credit_bookthrough_recovery_request( $order_id, $refund_id, $nonce, $confirmation, $request_method = 'POST' ) {
		if ( ! current_user_can( 'manage_bros_connector_free' ) ) {
			return 'capability';
		}
		if ( 'POST' !== strtoupper( sanitize_text_field( (string) $request_method ) ) ) {
			return 'request_method';
		}
		if ( absint( $order_id ) <= 0 || absint( $refund_id ) <= 0 || ! wp_verify_nonce( (string) $nonce, 'bros_octopus_free_recover_credit_bookthrough_' . absint( $order_id ) ) ) {
			return 'nonce';
		}
		if ( 'yes' !== sanitize_key( (string) $confirmation ) ) {
			return 'confirmation';
		}
		return '';
	}

	/**
	 * 1.0.49-test: refund-scoped mirror of handle_bookthrough_recovery(), for
	 * the credit-note manual bookthrough recovery route. credit_refund_for_order()
	 * re-verifies that refund_id genuinely belongs to order_id before anything
	 * is written -- the POST value is otherwise untrusted.
	 */
	public function handle_credit_bookthrough_recovery() {
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only to verify the order-bound nonce on the next lines.
		$nonce = isset( $_POST['bros_octopus_free_credit_recovery_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['bros_octopus_free_credit_recovery_nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only to verify the order-bound nonce on the next lines.
		if ( $order_id <= 0 || ! wp_verify_nonce( $nonce, 'bros_octopus_free_recover_credit_bookthrough_' . $order_id ) ) {
			wp_die( esc_html__( 'De beveiligings- of rechtencontrole voor de handmatige creditnota-doorboekbevestiging is mislukt. Er is niets gewijzigd.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 403 ) );
		}
		$refund_id = isset( $_POST['refund_id'] ) ? absint( wp_unslash( $_POST['refund_id'] ) ) : 0;
		$confirmation = isset( $_POST['confirm_recovery'] ) ? sanitize_key( wp_unslash( $_POST['confirm_recovery'] ) ) : '';
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$request_error = $this->validate_credit_bookthrough_recovery_request( $order_id, $refund_id, $nonce, $confirmation, $request_method );
		if ( '' !== $request_error ) {
			wp_die( esc_html__( 'De beveiligings- of rechtencontrole voor de handmatige creditnota-doorboekbevestiging is mislukt. Er is niets gewijzigd.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 403 ) );
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			wp_die( esc_html__( 'De WooCommerce-bestelling kon niet worden gevonden. Er is niets gewijzigd.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 404 ) );
		}
		$refund = $this->credit_refund_for_order( $order, $refund_id );
		if ( ! $refund ) {
			wp_die( esc_html__( 'De WooCommerce-refund kon niet worden gevonden. Er is niets gewijzigd.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 404 ) );
		}

		$result = $this->processor->recover_credit_bookthrough_queue_entry( $order, $refund, function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0 );
		if ( empty( $result['ok'] ) ) {
			$reason = isset( $result['reason'] ) ? sanitize_key( (string) $result['reason'] ) : 'unknown';
			$order->add_order_note(
				sprintf(
					/* translators: %s: technical recovery reason. */
					__( 'B.R.O.S. audit: handmatige creditnota-doorboekbevestiging veilig geweigerd. Reden: %s. Er is geen nieuwe creditnota gemaakt en geen tweede doorboekopdracht verstuurd.', 'bros-webshop-connector-for-octopus' ),
					$reason
				)
			);
			$this->set_recovery_notice( 'error', $reason );
		} else {
			$this->set_recovery_notice( 'success' );
		}

		$this->redirect_to_order( $order_id );
	}

	public function validate_b2c_delivery_skip_request( $order_id, $nonce, $confirmation, $request_method = 'POST' ) {
		if ( ! current_user_can( 'manage_bros_connector_free' ) ) {
			return 'capability';
		}
		if ( 'POST' !== strtoupper( sanitize_text_field( (string) $request_method ) ) ) {
			return 'request_method';
		}
		if ( absint( $order_id ) <= 0 || ! wp_verify_nonce( (string) $nonce, 'bros_octopus_free_skip_b2c_delivery_' . absint( $order_id ) ) ) {
			return 'nonce';
		}
		if ( 'yes' !== sanitize_key( (string) $confirmation ) ) {
			return 'confirmation';
		}
		return '';
	}

	public function handle_skip_b2c_delivery() {
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only to verify the order-bound nonce on the next lines.
		$nonce = isset( $_POST['bros_octopus_free_b2c_skip_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['bros_octopus_free_b2c_skip_nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only to verify the order-bound nonce on the next lines.
		if ( $order_id <= 0 || ! wp_verify_nonce( $nonce, 'bros_octopus_free_skip_b2c_delivery_' . $order_id ) ) {
			wp_die( esc_html__( 'The security or authorization check for the delivery recovery failed. Nothing was changed.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 403 ) );
		}
		$confirmation = isset( $_POST['confirm_b2c_skip'] ) ? sanitize_key( wp_unslash( $_POST['confirm_b2c_skip'] ) ) : '';
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$request_error = $this->validate_b2c_delivery_skip_request( $order_id, $nonce, $confirmation, $request_method );
		if ( '' !== $request_error ) {
			wp_die( esc_html__( 'The security or authorization check for the delivery recovery failed. Nothing was changed.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 403 ) );
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			wp_die( esc_html__( 'De WooCommerce-bestelling kon niet worden gevonden. Er is niets gewijzigd.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 404 ) );
		}

		$result = $this->processor->skip_b2c_delivery( $order, function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0 );
		if ( empty( $result['ok'] ) ) {
			$reason = isset( $result['reason'] ) ? sanitize_key( (string) $result['reason'] ) : 'unknown';
			$order->add_order_note(
				sprintf(
					/* translators: %s: technical recovery reason. */
					__( 'B.R.O.S. audit: manual delivery skip was refused safely. Reason: %s. Nothing was changed.', 'bros-webshop-connector-for-octopus' ),
					$reason
				)
			);
			$this->set_b2c_skip_notice( 'error', $reason );
		} else {
			$this->set_b2c_skip_notice( 'success' );
		}

		$this->redirect_to_order( $order_id );
	}

	/**
	 * Only eligible for a DEFINITIVE, non-uncertain NOT_SENT Octopus send
	 * failure (BROS-OCT-PEPPOL-202). Deliberately no eligibility on
	 * REQUEST_UNCERTAIN, SENDING, REQUESTED, WAITING_DELIVERY or any
	 * already-delivered status - see
	 * PaidOrderProcessor::octopus_send_retry_eligibility() for why.
	 */
	public function validate_octopus_send_retry_request( $order_id, $nonce, $confirmation, $request_method = 'POST' ) {
		if ( ! current_user_can( 'manage_bros_connector_free' ) ) {
			return 'capability';
		}
		if ( 'POST' !== strtoupper( sanitize_text_field( (string) $request_method ) ) ) {
			return 'request_method';
		}
		if ( absint( $order_id ) <= 0 || ! wp_verify_nonce( (string) $nonce, 'bros_octopus_free_retry_send_' . absint( $order_id ) ) ) {
			return 'nonce';
		}
		if ( 'yes' !== sanitize_key( (string) $confirmation ) ) {
			return 'confirmation';
		}
		return '';
	}

	public function handle_octopus_send_retry() {
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only to verify the order-bound nonce on the next lines.
		$nonce = isset( $_POST['bros_octopus_free_send_retry_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['bros_octopus_free_send_retry_nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only to verify the order-bound nonce on the next lines.
		if ( $order_id <= 0 || ! wp_verify_nonce( $nonce, 'bros_octopus_free_retry_send_' . $order_id ) ) {
			wp_die( esc_html__( 'The security or authorization check for the send retry failed. Nothing was sent or changed.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 403 ) );
		}
		$confirmation = isset( $_POST['confirm_send_retry'] ) ? sanitize_key( wp_unslash( $_POST['confirm_send_retry'] ) ) : '';
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$request_error = $this->validate_octopus_send_retry_request( $order_id, $nonce, $confirmation, $request_method );
		if ( '' !== $request_error ) {
			wp_die( esc_html__( 'The security or authorization check for the send retry failed. Nothing was sent or changed.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 403 ) );
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			wp_die( esc_html__( 'The WooCommerce order could not be found. Nothing was sent or changed.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 404 ) );
		}

		// Server-side re-check: never trust that the button was only shown
		// while still eligible. retry_octopus_send() re-verifies the exact
		// same condition (FAILED + PEPPOL_SEND_FAILED) itself before doing
		// anything.
		$result = $this->processor->retry_octopus_send( $order, function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0 );
		if ( empty( $result['ok'] ) ) {
			$reason = isset( $result['reason'] ) ? sanitize_key( (string) $result['reason'] ) : 'unknown';
			$order->add_order_note(
				sprintf(
					/* translators: %s: technical refusal reason. */
					__( 'B.R.O.S. audit: Octopus send retry was refused safely. Reason: %s. Nothing was sent or changed.', 'bros-webshop-connector-for-octopus' ),
					$reason
				)
			);
			$this->set_send_retry_notice( 'error', $reason );
		} elseif ( 'retried_still_failed' === ( isset( $result['reason'] ) ? sanitize_key( (string) $result['reason'] ) : '' ) ) {
			// 1.0.54-test: the retry ran, but Octopus rejected it again with the
			// exact same NOT_SENT cause -- most often the relation still is not
			// configured for electronic delivery. Distinct from both a refused
			// (not attempted) retry and a genuinely accepted one.
			$this->set_send_retry_notice( 'action_required' );
		} else {
			$this->set_send_retry_notice( 'success' );
		}

		$this->redirect_to_order( $order_id );
	}

	/**
	 * Where a recovery/relation-repair/manual-batch admin-post action should
	 * send the administrator back to. Kept separate from `wp_safe_redirect()`
	 * + `exit` so it can be unit tested directly: it must always resolve to
	 * the originating WooCommerce order screen, never a generic wp-admin
	 * fallback such as the Posts list.
	 */
	private function resolve_redirect_target( $order_id ) {
		$referer = wp_get_referer();
		if ( ! is_string( $referer ) || '' === $referer ) {
			$referer = admin_url( 'admin.php?page=wc-orders&action=edit&id=' . absint( $order_id ) );
		}
		return $referer;
	}

	private function redirect_to_order( $order_id ) {
		wp_safe_redirect( $this->resolve_redirect_target( $order_id ) );
		exit;
	}

	/**
	 * Stores a one-time, per-administrator flash notice for the batch queue
	 * recovery action, shown on whichever admin screen loads next (the order
	 * screen, per `redirect_to_order()`). Uses the same short-lived
	 * per-user transient pattern used elsewhere in this plugin.
	 */
	private function set_recovery_notice( $result, $reason = '' ) {
		$user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		if ( $user_id <= 0 ) {
			return;
		}

		set_transient(
			'bros_octopus_free_recovery_notice_' . $user_id,
			array(
				'result' => sanitize_key( (string) $result ),
				'reason' => sanitize_key( (string) $reason ),
			),
			MINUTE_IN_SECONDS
		);
	}

	private function consume_recovery_notice() {
		$user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		if ( $user_id <= 0 ) {
			return array();
		}

		$key    = 'bros_octopus_free_recovery_notice_' . $user_id;
		$notice = get_transient( $key );
		if ( false !== $notice ) {
			delete_transient( $key );
		}

		return is_array( $notice ) ? $notice : array();
	}

	public function render_recovery_admin_notice() {
		$notice = $this->consume_recovery_notice();
		if ( ! empty( $notice['result'] ) ) {
			if ( 'success' === $notice['result'] ) {
				// 1.0.50-test: this must never claim "Doorgeboekt". B.R.O.S. found
				// a matching booking record at Octopus, which is a technical
				// indication, not proof - see OrderStatusProjector::bucket().
				$class   = 'notice notice-success is-dismissible';
				$message = __( 'F12-bevestiging verwerkt: B.R.O.S. vond bij Octopus een overeenkomende boeking. Status: "Handmatig uitgevoerd - niet technisch geverifieerd". De lokale wachtrij is vrijgegeven en volgende documenten kunnen verder.', 'bros-webshop-connector-for-octopus' );
			} else {
				$class   = 'notice notice-error is-dismissible';
				$message = __( 'De handmatige doorboekbevestiging is veilig geweigerd. Er is geen nieuwe factuur gemaakt en geen tweede doorboekopdracht verstuurd.', 'bros-webshop-connector-for-octopus' );
			}

			printf( '<div class="%1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ) );
		}

		$b2c_notice = $this->consume_b2c_skip_notice();
		if ( ! empty( $b2c_notice['result'] ) ) {
			if ( 'success' === $b2c_notice['result'] ) {
				$class   = 'notice notice-success is-dismissible';
				$message = __( 'Local invoice delivery manually skipped. Later invoices in this route are no longer blocked by it.', 'bros-webshop-connector-for-octopus' );
			} else {
				$class   = 'notice notice-error is-dismissible';
				$message = __( 'Manual delivery skip was refused safely. Nothing was changed.', 'bros-webshop-connector-for-octopus' );
			}

			printf( '<div class="%1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ) );
		}

		$send_retry_notice = $this->consume_send_retry_notice();
		if ( ! empty( $send_retry_notice['result'] ) ) {
			if ( 'success' === $send_retry_notice['result'] ) {
				$class   = 'notice notice-success is-dismissible';
				$message = __( 'De factuur werd opnieuw aan Octopus aangeboden voor verzending.', 'bros-webshop-connector-for-octopus' );
			} elseif ( 'action_required' === $send_retry_notice['result'] ) {
				$class   = 'notice notice-warning is-dismissible';
				$message = __( 'De Octopus-relatie staat nog niet correct ingesteld voor elektronische verzending. Controleer de verzendingswijze documenten in Octopus voordat je opnieuw probeert.', 'bros-webshop-connector-for-octopus' );
			} else {
				$class   = 'notice notice-error is-dismissible';
				$message = __( 'De verzending kon niet opnieuw worden gestart. Er is niets verzonden of gewijzigd.', 'bros-webshop-connector-for-octopus' );
			}

			printf( '<div class="%1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ) );
		}
	}

	/**
	 * Same one-time, per-administrator flash-notice pattern as
	 * set_recovery_notice(), kept as its own transient key so the batch
	 * queue recovery notice and the local delivery skip notice can never
	 * overwrite each other.
	 */
	private function set_b2c_skip_notice( $result, $reason = '' ) {
		$user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		if ( $user_id <= 0 ) {
			return;
		}

		set_transient(
			'bros_octopus_free_b2c_skip_notice_' . $user_id,
			array(
				'result' => sanitize_key( (string) $result ),
				'reason' => sanitize_key( (string) $reason ),
			),
			MINUTE_IN_SECONDS
		);
	}

	private function consume_b2c_skip_notice() {
		$user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		if ( $user_id <= 0 ) {
			return array();
		}

		$key    = 'bros_octopus_free_b2c_skip_notice_' . $user_id;
		$notice = get_transient( $key );
		if ( false !== $notice ) {
			delete_transient( $key );
		}

		return is_array( $notice ) ? $notice : array();
	}

	/** Same one-time, per-administrator flash-notice pattern, own transient key. */
	private function set_send_retry_notice( $result, $reason = '' ) {
		$user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		if ( $user_id <= 0 ) {
			return;
		}

		set_transient(
			'bros_octopus_free_send_retry_notice_' . $user_id,
			array(
				'result' => sanitize_key( (string) $result ),
				'reason' => sanitize_key( (string) $reason ),
			),
			MINUTE_IN_SECONDS
		);
	}

	private function consume_send_retry_notice() {
		$user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		if ( $user_id <= 0 ) {
			return array();
		}

		$key    = 'bros_octopus_free_send_retry_notice_' . $user_id;
		$notice = get_transient( $key );
		if ( false !== $notice ) {
			delete_transient( $key );
		}

		return is_array( $notice ) ? $notice : array();
	}

	private function credit_refund_for_order( $order, $refund_id ) {
		$refund_id = absint( $refund_id );
		if ( $refund_id <= 0 || ! is_object( $order ) || ! method_exists( $order, 'get_refunds' ) ) {
			return false;
		}
		$refunds = $order->get_refunds();
		if ( ! is_array( $refunds ) ) {
			return false;
		}
		foreach ( $refunds as $refund ) {
			if ( is_object( $refund ) && method_exists( $refund, 'get_id' ) && absint( $refund->get_id() ) === $refund_id ) {
				return $refund;
			}
		}
		return false;
	}

	/**
	 * Renders the "Manual batch queue recovery" box for an eligible order.
	 *
	 * This box is rendered inside a meta box, which WordPress itself renders
	 * inside the order screen's own outer <form>. A second, nested <form>
	 * here is invalid HTML: browsers silently drop the nested <form> start
	 * tag and its inputs become part of the OUTER form instead, so clicking
	 * "Remove from batch queue" ended up submitting WordPress' own order-save
	 * form (landing on a generic wp-admin screen) instead of ever reaching
	 * `admin_post_bros_octopus_free_recover_bookthrough_queue`. Fixed by never
	 * emitting a <form> element here at all: the hidden fields (action,
	 * order_id, confirmation, nonce) live in a plain, un-nested container,
	 * and a small inline script builds and submits a real <form> appended
	 * directly to <body> - outside any existing form - only after the
	 * confirmation checkbox is ticked and the browser confirm() is accepted.
	 * The request still goes through the plugin's normal admin-post
	 * architecture; nothing about the server-side handling changes.
	 *
	 * 1.0.5 fix: the dormant fields here used to include a hidden input
	 * literally named "action" (value "bros_octopus_free_recover_bookthrough_queue").
	 * WordPress's own classic post-edit form ALSO has a hidden field named
	 * "action" (value "editpost"), submitted as part of the SAME outer form
	 * whenever this meta box is eligible to render - which it is precisely
	 * for orders stuck in the exact ACTION_REQUIRED/queued state this box is
	 * built for. Two same-named form fields in one submission means the
	 * later one in the HTML (this box's, since meta boxes render after the
	 * core hidden fields) silently overwrites $_POST['action'] for EVERY
	 * "Update" click on that order screen, including the completely
	 * unrelated native "Order actions" dropdown - WordPress's post.php then
	 * never recognises the resulting action, saves nothing, and falls back
	 * to a generic wp-admin screen (observed live as a Berichten/Posts
	 * redirect). Fixed by never emitting an element named "action" while
	 * dormant: the pending action is now carried in a plugin-namespaced
	 * field, and the inline script builds a real "action" input itself,
	 * only inside the dynamically created, separately submitted form.
	 */
	private function render_recovery_box( $order ) {
		$dom_id  = 'bros-octopus-free-recovery-' . absint( $order->get_id() );
		$journal = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) );
		$doc     = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		$invoice = '' !== $journal && $doc > 0 ? $journal . '/' . $doc : '-';
		?>
		<div style="margin:0 0 12px;padding:10px 11px;border:1px solid #dba617;border-radius:4px;background:#fff8e5;">
			<p style="margin:0 0 8px;font-weight:600;"><?php echo esc_html__( 'Uitvoeren (F12) bevestigen en technisch laten controleren', 'bros-webshop-connector-for-octopus' ); ?></p>
			<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
			<p class="description"><?php echo esc_html( sprintf( __( 'B.R.O.S. kon de doorboeking van bestaande factuur %s niet via de Octopus-API bevestigen. Open deze factuur in Octopus en kies Uitvoeren (F12). Bevestig hieronder alleen dat je die actie hebt uitgevoerd - B.R.O.S. controleert daarna zelf, read-only, bij Octopus of er een overeenkomende boeking bestaat, en maakt geen nieuwe factuur en verstuurt geen tweede doorboekopdracht.', 'bros-webshop-connector-for-octopus' ), $invoice ) ); ?></p>

			<div id="<?php echo esc_attr( $dom_id ); ?>-fields" style="display:none;">
				<input type="hidden" name="bros_octopus_free_pending_action" value="bros_octopus_free_recover_bookthrough_queue" />
				<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>" />
				<input type="hidden" name="confirm_recovery" value="yes" />
				<?php wp_nonce_field( 'bros_octopus_free_recover_bookthrough_' . $order->get_id(), 'bros_octopus_free_recovery_nonce' ); ?>
			</div>

			<label style="display:block;margin:0 0 8px;">
				<input type="checkbox" id="<?php echo esc_attr( $dom_id ); ?>-confirm" />
				<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
				<?php echo esc_html( sprintf( __( 'Ik heb Uitvoeren (F12) voor factuur %s in Octopus uitgevoerd.', 'bros-webshop-connector-for-octopus' ), $invoice ) ); ?>
			</label>
			<button type="button" class="button button-primary" id="<?php echo esc_attr( $dom_id ); ?>-submit" data-bros-octopus-free-recovery-action="bros_octopus_free_recover_bookthrough_queue" data-bros-octopus-free-recovery-box="<?php echo esc_attr( $dom_id ); ?>" data-bros-octopus-free-alert="<?php echo esc_attr( __( 'Vink eerst aan dat je Uitvoeren (F12) hebt uitgevoerd.', 'bros-webshop-connector-for-octopus' ) ); ?>" data-bros-octopus-free-confirm="<?php echo esc_attr( __( 'Bevestig alleen als je Uitvoeren (F12) voor deze factuur in Octopus daadwerkelijk hebt uitgevoerd. B.R.O.S. controleert dit read-only bij Octopus, maakt geen nieuwe factuur en verstuurt geen tweede doorboekopdracht.', 'bros-webshop-connector-for-octopus' ) ); ?>"><?php echo esc_html__( 'Controleren en bevestigen', 'bros-webshop-connector-for-octopus' ); ?></button>
			<p class="description" style="margin:6px 0 0;"><?php echo esc_html__( 'B.R.O.S. zet de factuur alleen op "Doorgeboekt" na een echte, geslaagde doorboek-respons van Octopus. Vindt B.R.O.S. bij deze controle wel een overeenkomende boeking, dan wordt de status "Handmatig uitgevoerd - niet technisch geverifieerd" - nooit automatisch "Doorgeboekt".', 'bros-webshop-connector-for-octopus' ); ?></p>
		</div>
		<?php
	}

	/**
	 * 1.0.49-test: refund-scoped mirror of render_recovery_box(), for the
	 * credit-note manual bookthrough recovery route. Same never-nest-a-<form>
	 * fix and the same checkbox-then-confirm()-then-dynamically-built-form
	 * pattern -- see render_recovery_box()'s docblock above for why that
	 * matters. This is the fix for the reproducible bug where "Opnieuw
	 * controleren" (a live book_through() re-check) can never itself confirm
	 * a credit note that was already posted manually in Octopus with F12:
	 * once posted outside the API's own book-through call, there is nothing
	 * left for book_through() to report, so the live re-check keeps coming
	 * back uncertain forever. This box is the explicit, separate
	 * administrator confirmation for exactly that case -- it never runs
	 * automatically and never fires from the live re-check button.
	 */
	private function render_credit_recovery_box( $order, $refund ) {
		if ( ! is_object( $refund ) || ! method_exists( $refund, 'get_id' ) ) {
			return;
		}
		$dom_id      = 'bros-octopus-free-credit-recovery-' . absint( $order->get_id() );
		$journal     = strtoupper( sanitize_text_field( (string) $refund->get_meta( '_bros_octopus_free_credit_journal', true ) ) );
		$doc         = absint( $refund->get_meta( '_bros_octopus_free_credit_document_nr', true ) );
		$credit_note = '' !== $journal && $doc > 0 ? $journal . '/' . $doc : '-';
		?>
		<label style="display:block;margin:9px 0 8px;">
			<input type="checkbox" id="<?php echo esc_attr( $dom_id ); ?>-confirm" />
			<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
			<?php echo esc_html( sprintf( __( 'Ik heb Uitvoeren (F12) voor creditnota %s in Octopus uitgevoerd.', 'bros-webshop-connector-for-octopus' ), $credit_note ) ); ?>
		</label>
		<button type="button" class="button button-primary" id="<?php echo esc_attr( $dom_id ); ?>-submit" data-bros-octopus-free-recovery-action="bros_octopus_free_recover_credit_bookthrough" data-bros-octopus-free-recovery-box="<?php echo esc_attr( $dom_id ); ?>" data-bros-octopus-free-alert="<?php echo esc_attr( __( 'Vink eerst aan dat je Uitvoeren (F12) hebt uitgevoerd.', 'bros-webshop-connector-for-octopus' ) ); ?>" data-bros-octopus-free-confirm="<?php echo esc_attr( __( 'Bevestig alleen als je Uitvoeren (F12) voor deze creditnota in Octopus daadwerkelijk hebt uitgevoerd. B.R.O.S. controleert dit read-only bij Octopus, maakt geen nieuwe creditnota en verstuurt geen tweede doorboekopdracht.', 'bros-webshop-connector-for-octopus' ) ); ?>"><?php echo esc_html__( 'Controleren en bevestigen', 'bros-webshop-connector-for-octopus' ); ?></button>
		<p class="description" style="margin:6px 0 0;"><?php echo esc_html__( 'B.R.O.S. zet de creditnota alleen op "Doorgeboekt" na een echte, geslaagde doorboek-respons van Octopus. Vindt B.R.O.S. bij deze controle wel een overeenkomende boeking, dan wordt de status "Handmatig uitgevoerd - niet technisch geverifieerd" - nooit automatisch "Doorgeboekt".', 'bros-webshop-connector-for-octopus' ); ?></p>
		<div id="<?php echo esc_attr( $dom_id ); ?>-fields" style="display:none;">
			<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>" />
			<input type="hidden" name="refund_id" value="<?php echo esc_attr( (string) $refund->get_id() ); ?>" />
			<input type="hidden" name="confirm_recovery" value="yes" />
			<?php wp_nonce_field( 'bros_octopus_free_recover_credit_bookthrough_' . $order->get_id(), 'bros_octopus_free_credit_recovery_nonce' ); ?>
		</div>
		<?php
	}

	/**
	 * Renders the "Skip local invoice delivery" recovery box for an order
	 * whose local PDF e-mail is still required but not yet SENT. Same
	 * never-nest-a-<form>-inside-the-meta-box pattern as render_recovery_box()
	 * - see that method's docblock for why, and for the 1.0.5 fix (a hidden
	 * field literally named "action" collided with WordPress's own
	 * "action=editpost" field whenever this box was eligible to render,
	 * hijacking every "Update" click on that order screen). Same fix applied
	 * here: the pending action lives in a plugin-namespaced field while
	 * dormant, and the real "action" input is created only inside the
	 * dynamically built, separately submitted form.
	 */
	private function render_b2c_delivery_skip_box( $order ) {
		$dom_id = 'bros-octopus-free-b2c-skip-' . absint( $order->get_id() );
		?>
		<div style="margin:0 0 12px;padding:10px 11px;border:1px solid #dba617;border-radius:4px;background:#fff8e5;">
			<p style="margin:0 0 8px;font-weight:600;"><?php echo esc_html__( 'Lokale factuurmail: alleen afhandelen bij een probleem', 'bros-webshop-connector-for-octopus' ); ?></p>
			<p class="description"><?php echo esc_html__( 'De connector verstuurt de PDF-factuurmail automatisch zodra de factuur beschikbaar is; wachten is normaal. Gebruik dit alleen als die mail niet kan worden verstuurd en je de factuur zelf hebt bezorgd. Deze actie verstuurt niets en wijzigt de bestelling, de Octopus-factuur en de boekhouding niet.', 'bros-webshop-connector-for-octopus' ); ?></p>

			<div id="<?php echo esc_attr( $dom_id ); ?>-fields" style="display:none;">
				<input type="hidden" name="bros_octopus_free_pending_action" value="bros_octopus_free_skip_b2c_delivery" />
				<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>" />
				<input type="hidden" name="confirm_b2c_skip" value="yes" />
				<?php wp_nonce_field( 'bros_octopus_free_skip_b2c_delivery_' . $order->get_id(), 'bros_octopus_free_b2c_skip_nonce' ); ?>
			</div>

			<label style="display:block;margin:0 0 8px;">
				<input type="checkbox" id="<?php echo esc_attr( $dom_id ); ?>-confirm" />
				<?php echo esc_html__( 'Ik bevestig dat ik deze factuur zelf heb bezorgd en dat ze latere facturen niet langer mag tegenhouden.', 'bros-webshop-connector-for-octopus' ); ?>
			</label>
			<button type="button" class="button button-secondary" id="<?php echo esc_attr( $dom_id ); ?>-submit" data-bros-octopus-free-recovery-action="bros_octopus_free_skip_b2c_delivery" data-bros-octopus-free-recovery-box="<?php echo esc_attr( $dom_id ); ?>" data-bros-octopus-free-alert="<?php echo esc_attr( __( 'Vink eerst het bevestigingsvak aan.', 'bros-webshop-connector-for-octopus' ) ); ?>" data-bros-octopus-free-confirm="<?php echo esc_attr( __( 'Bevestig dat je deze factuur zelf hebt bezorgd. Deze actie verstuurt de factuur NIET.', 'bros-webshop-connector-for-octopus' ) ); ?>"><?php echo esc_html__( 'Lokale factuurmail overslaan', 'bros-webshop-connector-for-octopus' ); ?></button>
		</div>
		<?php
	}

	/**
	 * Renders the "Octopus-verzending opnieuw proberen" recovery box
	 * (BROS-OCT-PEPPOL-202 / WooCommerce #47914 live incident). Only shown
	 * when octopus_send_retry_eligibility() confirms a DEFINITIVE
	 * NOT_SENT - never for an uncertain or in-flight send. Same
	 * never-nest-a-<form>, no-static-field-named-"action" pattern as the
	 * other two recovery boxes above.
	 */
	private function render_octopus_send_retry_box( $order ) {
		$dom_id = 'bros-octopus-free-send-retry-' . absint( $order->get_id() );
		?>
		<div style="margin:0 0 12px;padding:10px 11px;border:1px solid #dba617;border-radius:4px;background:#fff8e5;">
			<p style="margin:0 0 8px;font-weight:600;"><?php echo esc_html__( 'Octopus heeft de factuur eerder niet verzonden.', 'bros-webshop-connector-for-octopus' ); ?></p>
			<p class="description"><?php echo esc_html__( 'Gebruik deze herstelactie alleen nadat de relatie- of verzendinstellingen in Octopus zijn gecorrigeerd. Dit maakt geen nieuwe factuur, boekt niets opnieuw en wijzigt de Octopus-relatie niet.', 'bros-webshop-connector-for-octopus' ); ?></p>

			<div id="<?php echo esc_attr( $dom_id ); ?>-fields" style="display:none;">
				<input type="hidden" name="bros_octopus_free_pending_action" value="bros_octopus_free_retry_octopus_send" />
				<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>" />
				<input type="hidden" name="confirm_send_retry" value="yes" />
				<?php wp_nonce_field( 'bros_octopus_free_retry_send_' . $order->get_id(), 'bros_octopus_free_send_retry_nonce' ); ?>
			</div>

			<label style="display:block;margin:0 0 8px;">
				<input type="checkbox" id="<?php echo esc_attr( $dom_id ); ?>-confirm" />
				<?php echo esc_html__( 'Ik bevestig dat de oorzaak van de eerdere mislukte verzending is gecontroleerd en opgelost.', 'bros-webshop-connector-for-octopus' ); ?>
			</label>
			<button type="button" class="button button-secondary" id="<?php echo esc_attr( $dom_id ); ?>-submit" data-bros-octopus-free-recovery-action="bros_octopus_free_retry_octopus_send" data-bros-octopus-free-recovery-box="<?php echo esc_attr( $dom_id ); ?>" data-bros-octopus-free-alert="<?php echo esc_attr( __( 'Vink eerst het bevestigingsvak aan.', 'bros-webshop-connector-for-octopus' ) ); ?>" data-bros-octopus-free-confirm="<?php echo esc_attr( __( 'Confirm that the cause of the earlier failed send was checked and fixed in Octopus. This will be tried once.', 'bros-webshop-connector-for-octopus' ) ); ?>"><?php echo esc_html__( 'Octopus-verzending opnieuw proberen', 'bros-webshop-connector-for-octopus' ); ?></button>
		</div>
		<?php
	}

	public function render( $post_or_order ) {
		$order = false;
		if ( is_object( $post_or_order ) && is_a( $post_or_order, 'WC_Order' ) ) {
			$order = $post_or_order;
		} elseif ( is_object( $post_or_order ) && isset( $post_or_order->ID ) && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( absint( $post_or_order->ID ) );
		} elseif ( isset( $_GET['id'] ) && function_exists( 'wc_get_order' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen id.
			$order = wc_get_order( absint( wp_unslash( $_GET['id'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		if ( ! $order ) {
			echo '<p>' . esc_html__( 'Geen orderstatus beschikbaar.', 'bros-webshop-connector-for-octopus' ) . '</p>';
			return;
		}

		// TEMP TEST (2026-09-20): status panel body is now reused unchanged by the
		// AJAX auto-refresh below, so both stay in sync by construction.
		$panel = $this->render_status_panel_body( $order );
		// 1.0.6: live polling is driven by assets/js/order-status-box.js (enqueued in
		// enqueue_assets()); the panel only carries the order id and its nonce.
		$poll_attributes = '';
		if ( empty( $panel['terminal'] ) ) {
			$poll_attributes = ' data-bros-octopus-free-poll="1" data-order-id="' . esc_attr( (string) $order->get_id() ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'bros_octopus_free_status_panel_' . $order->get_id() ) ) . '"';
		}
		echo '<div id="' . esc_attr( 'bros-octopus-free-status-panel-' . $order->get_id() ) . '"' . $poll_attributes . '>' . $panel['html'] . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $poll_attributes is built from esc_attr() values; $panel['html'] is the already-escaped template output built by render_status_panel_body().
	}

	/**
	 * Read-only status panel body (TEMP TEST: live-status polling, 2026-09-20).
	 * Reused unchanged for both the initial metabox render and the AJAX
	 * auto-refresh in ajax_refresh_status_panel(), so both stay in sync by
	 * construction. Reads only existing WooCommerce/B.R.O.S. order meta and
	 * Action Scheduler's own schedule; never calls Octopus, never reprocesses
	 * the order, never writes anything.
	 */
	private function render_status_panel_body( $order ) {
		ob_start();
		$status  = strtoupper( (string) $order->get_meta( '_bros_octopus_free_status', true ) );
		$code    = (string) $order->get_meta( '_bros_octopus_free_support_code', true );
		$journal = (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true );
		$doc     = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		$pdf      = (string) $order->get_meta( '_bros_octopus_free_pdf_filename', true );
		$pdf_path = (string) $order->get_meta( '_bros_octopus_free_pdf_path', true );
		$url      = '' !== $pdf_path ? SecurePdfController::url( $order->get_id(), 'invoice' ) : '';
		$message = LanguagePreference::translate_stored_text( (string) $order->get_meta( '_bros_octopus_free_last_message', true ) );
		$booked  = (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true );
		// 1.0.48-test: the primary-status precedence decision (bucket/terminal)
		// no longer lives in this class. OrderStatusProjector::project() reads
		// the same order meta (plus the same read-only PaidOrderProcessor
		// blocker/eligibility accessors already used below) and is the single
		// place that decision is made now; see that class for the ported,
		// unchanged logic. This is a presentational-only banner as before -
		// no order meta is written here.
		$status_projection = $this->status_projector->project( $order );
		$primary_bucket = $status_projection['primary_status'];
		$primary_bucket['terminal'] = $status_projection['is_terminal'];
		// 1.0.4: a btw-situatie outside the Free route is not an error to fix in
		// the connector; the merchant books this sale manually. Label only - the
		// status bucket, colours and support code stay the same.
		if ( 'actie_nodig' === $primary_bucket['key'] && 'ACTION_REQUIRED' === $status
			&& in_array( $code, array( SupportCode::FREE_INTERNATIONAL_NOT_SUPPORTED, SupportCode::FREE_MIXED_VAT_NOT_SUPPORTED, SupportCode::FREE_VAT_RATE_NOT_SUPPORTED ), true ) ) {
			$primary_bucket['label'] = __( 'Handmatig verwerken in je boekhouding', 'bros-webshop-connector-for-octopus' );
		}
		printf(
			'<div style="margin:0 0 14px;padding:10px 12px;border-radius:4px;font-size:14px;font-weight:600;background:%1$s;color:%2$s;border:1px solid %2$s;">%3$s</div>',
			esc_attr( $primary_bucket['background'] ),
			esc_attr( $primary_bucket['color'] ),
			esc_html( $primary_bucket['label'] )
		);

		// v1.0.8: non-blocking informative notice, directly under the primary
		// banner (not in the buffered warnings section below - this is not an
		// action-required condition). Reads the same `_bros_octopus_free_tax_route`
		// diagnostic meta already stored by store_tax_policy_diagnostics().
		if ( 'NL' === strtoupper( (string) $order->get_meta( '_bros_octopus_free_tax_country', true ) )
			&& 'nl_b2b_vat_unconfirmed_charged' === sanitize_key( (string) $order->get_meta( '_bros_octopus_free_tax_route', true ) )
		) {
			?>
			<div style="margin:0 0 14px;padding:10px 12px;border-radius:4px;background:#fff8e5;border:1px solid #dba617;">
				<p style="margin:0 0 4px;font-weight:600;"><?php echo esc_html__( 'BTW-nummer niet bevestigd - btw aangerekend', 'bros-webshop-connector-for-octopus' ); ?></p>
				<p style="margin:0;"><?php echo esc_html__( 'Het opgegeven btw-nummer kon op het moment van bestelling niet via VIES worden bevestigd. Daarom werd geen automatische btw-verlegging toegepast. De factuur is verwerkt met de btw zoals berekend door WooCommerce.', 'bros-webshop-connector-for-octopus' ); ?></p>
			</div>
			<?php
		}
		$book_comment = LanguagePreference::translate_stored_text( (string) $order->get_meta( '_bros_octopus_free_bookthrough_comment', true ) );
		$api_error_code = (string) $order->get_meta( '_bros_octopus_free_api_error_code', true );
		$api_error_message = (string) $order->get_meta( '_bros_octopus_free_api_error_message', true );
		$diagnostics = $order->get_meta( '_bros_octopus_free_invoice_diagnostics', true );
		$diagnostics = is_array( $diagnostics ) ? $diagnostics : array();
		$order_reference = (string) $order->get_meta( '_bros_octopus_free_order_reference', true );
		$customer_type = strtoupper( (string) $order->get_meta( '_bros_octopus_free_customer_type', true ) );
		$delivery_type = strtoupper( (string) $order->get_meta( '_bros_octopus_free_delivery_type', true ) );
		$delivery_date = (string) $order->get_meta( '_bros_octopus_free_delivery_date', true );
		$payment_method = (string) $order->get_meta( '_bros_octopus_free_payment_method', true );
		$reconciliation = (string) $order->get_meta( '_bros_octopus_free_reconciliation_status', true );
		$b2c_email_status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_b2c_email_status', true ) );
		$b2c_email_recipient = sanitize_email( (string) $order->get_meta( '_bros_octopus_free_b2c_email_recipient', true ) );
		$b2c_email_sent_at = (string) $order->get_meta( '_bros_octopus_free_b2c_email_sent_at', true );
		$invoice_delivery_mode = sanitize_key( (string) $order->get_meta( '_bros_octopus_free_invoice_delivery_mode', true ) );
		$octopus_send_status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_octopus_send_status', true ) );
		$octopus_send_method = strtoupper( (string) $order->get_meta( '_bros_octopus_free_octopus_send_method', true ) );
		$octopus_delivery_state = strtoupper( (string) $order->get_meta( '_bros_octopus_free_delivery_state', true ) );
		$dossier_id = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		$bookyear_id = absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
		$relation_id = absint( $order->get_meta( '_bros_octopus_free_relation_id', true ) );
		$bookthrough_at = (string) $order->get_meta( '_bros_octopus_free_bookthrough_at', true );
		$order_processing_next_ts = $this->paid_order_next_scheduled_timestamp( $order->get_id() );
		$order_processing_queued_at = (string) $order->get_meta( '_bros_octopus_free_queued_at', true );
		$order_processing_queue_evidence = $order_processing_next_ts > 0 || '' !== $order_processing_queued_at;
		$order_processing_waiting_state = in_array( $status, array( 'QUEUED', 'RETRY_REQUIRED' ), true )
			|| ( '' === $status && $order_processing_queue_evidence );
		$order_processing_card_available = method_exists( $order, 'is_paid' )
			&& $order->is_paid()
			&& $doc <= 0
			&& $order_processing_waiting_state;
		$order_processing_status_label = '' === $status ? __( 'Wacht op verwerking', 'bros-webshop-connector-for-octopus' ) : '';
		$batch_next_ts  = 0;
		$batch_card_available = 'WACHT OP BATCH' === strtoupper( $booked ) && $dossier_id > 0 && $bookyear_id > 0 && '' !== $journal;
		$merge_status_into_batch_card = $batch_card_available && 'WAITING_BOOKTHROUGH_BATCH' === $status;
		if ( $batch_card_available ) {
			$batch_next_ts = $this->bookthrough_queue->next_scheduled_timestamp( $dossier_id, $bookyear_id, $journal );
		}
		$last_attempt_at = (string) $order->get_meta( '_bros_octopus_free_last_attempt_at', true );
		$duplicate_hits = absint( $order->get_meta( '_bros_octopus_free_duplicate_guard_hits', true ) );
		$duplicate_last_at = (string) $order->get_meta( '_bros_octopus_free_duplicate_guard_last_at', true );
		$refund_amount = (float) $order->get_meta( '_bros_octopus_free_refund_amount', true );
		if ( $refund_amount <= 0 ) {
			$refund_amount = (float) $order->get_meta( '_bros_octopus_free_refund_blocked_amount', true ); // legacy test meta.
		}
		$refund_id = absint( $order->get_meta( '_bros_octopus_free_last_refund_id', true ) );
		$refund_reason = (string) $order->get_meta( '_bros_octopus_free_refund_reason', true );
		$refund_payment_status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_refund_payment_status', true ) );
		$credit_status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_credit_note_status', true ) );
		$credit_journal = strtoupper( (string) $order->get_meta( '_bros_octopus_free_credit_note_journal', true ) );
		$credit_doc = absint( $order->get_meta( '_bros_octopus_free_credit_note_document_nr', true ) );
		$credit_bookthrough = strtoupper( (string) $order->get_meta( '_bros_octopus_free_credit_note_bookthrough_status', true ) );
		$credit_dms = strtoupper( (string) $order->get_meta( '_bros_octopus_free_credit_note_dms_status', true ) );
		$credit_pdf_filename = (string) $order->get_meta( '_bros_octopus_free_credit_note_pdf_filename', true );
		$credit_pdf_path = (string) $order->get_meta( '_bros_octopus_free_credit_note_pdf_path', true );
		$legacy_credit_pdf_url = (string) $order->get_meta( '_bros_octopus_free_credit_note_pdf_url', true );
		$credit_pdf_url = ( '' !== $credit_pdf_path || '' !== $legacy_credit_pdf_url || $refund_id > 0 ) ? SecurePdfController::url( $order->get_id(), 'credit' ) : '';
		$credit_expected_gross = (float) $order->get_meta( '_bros_octopus_free_credit_note_expected_gross', true );
		$credit_rounding_count = absint( $order->get_meta( '_bros_octopus_free_credit_note_rounding_adjustment_count', true ) );
		$credit_refund = $this->credit_refund_for_order( $order, $refund_id );
		$credit_dossier_id = $credit_refund ? absint( $credit_refund->get_meta( '_bros_octopus_free_credit_dossier_id', true ) ) : 0;
		$credit_bookyear_id = $credit_refund ? absint( $credit_refund->get_meta( '_bros_octopus_free_credit_bookyear_id', true ) ) : 0;
		$credit_batch_card_available = 'WACHT OP BATCH' === $credit_bookthrough && $credit_dossier_id > 0 && $credit_bookyear_id > 0 && '' !== $credit_journal && $credit_doc > 0;
		$credit_batch_next_ts = $credit_batch_card_available ? $this->bookthrough_queue->next_scheduled_timestamp( $credit_dossier_id, $credit_bookyear_id, $credit_journal ) : 0;
		$credit_manual_confirmation_required = 'MANUAL_BOOKTHROUGH_REQUIRED' === $credit_bookthrough
			|| 'CREDIT_NOTE_MANUAL_BOOKTHROUGH_REQUIRED' === $status;
		$order_amount_readback_status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_amount_readback_status', true ) );
		$order_amount_readback_expected = (float) $order->get_meta( '_bros_octopus_free_amount_readback_expected', true );
		$order_amount_readback_actual = (float) $order->get_meta( '_bros_octopus_free_amount_readback_actual', true );
		$credit_actual_gross = (float) $order->get_meta( '_bros_octopus_free_credit_note_actual_gross', true );
		$preflight = $order->get_meta( '_bros_octopus_free_order_preflight', true );
		$preflight = is_array( $preflight ) ? $preflight : array();
		$tax_country = strtoupper( (string) $order->get_meta( '_bros_octopus_free_tax_country', true ) );
		$tax_route = sanitize_key( (string) $order->get_meta( '_bros_octopus_free_tax_route', true ) );
		$tax_vat_code_override = (string) $order->get_meta( '_bros_octopus_free_tax_vat_code_override', true );
		$source_vat_route = sanitize_key( (string) $order->get_meta( '_bros_vat_route', true ) );
		$source_vat_verification = sanitize_key( (string) $order->get_meta( '_bros_vat_verification_state', true ) );
		$source_customer_type = strtoupper( sanitize_key( (string) $order->get_meta( '_bros_customer_type', true ) ) );
		$checkout_reverse_charge = (string) $order->get_meta( '_bros_octopus_free_checkout_reverse_charge', true );
		$checkout_vies_status = sanitize_key( (string) $order->get_meta( '_bros_octopus_free_checkout_vat_validation_status', true ) );
		$checkout_vies_source = sanitize_key( (string) $order->get_meta( '_bros_octopus_free_checkout_vat_validation_source', true ) );
		$checkout_vat_before = (float) $order->get_meta( '_bros_octopus_free_checkout_vat_before', true );
		$checkout_vat_after = (float) $order->get_meta( '_bros_octopus_free_checkout_vat_after', true );
		$retry_count = absint( $order->get_meta( '_bros_octopus_free_retry_count', true ) );
		$retry_at = absint( $order->get_meta( '_bros_octopus_free_retry_scheduled_at', true ) );
		$dms_attachment_status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_dms_attachment_status', true ) );
		$dms_attachment_filename = (string) $order->get_meta( '_bros_octopus_free_dms_attachment_filename', true );
		$dms_attachment_at = (string) $order->get_meta( '_bros_octopus_free_dms_attachment_at', true );
		$dms_attachment_comment = LanguagePreference::translate_stored_text( (string) $order->get_meta( '_bros_octopus_free_dms_attachment_comment', true ) );
		$dms_attachment_mode = strtoupper( (string) $order->get_meta( '_bros_octopus_free_dms_attachment_mode', true ) );
		// 1.0.48-test: pulled from the same OrderStatusProjector::project()
		// call above instead of calling these read-only PaidOrderProcessor
		// accessors a second time here. The variable names and everything
		// downstream that reads them are unchanged; only the source moved.
		$route_blocker = $status_projection['blocker']['bookthrough'];
		$recovery_eligibility = $status_projection['allowed_recovery_actions']['bookthrough_recovery'];
		$b2c_skip_eligibility = $status_projection['allowed_recovery_actions']['b2c_delivery_skip'];
		$b2c_delivery_blocker = $status_projection['blocker']['b2c_delivery'];
		$send_retry_eligibility = $status_projection['allowed_recovery_actions']['octopus_send_retry'];
		// 1.0.49-test: refund-scoped mirror of $recovery_eligibility above, for
		// the credit-note manual bookthrough recovery fix. Not routed through
		// OrderStatusProjector (which is order-scoped only) -- computed here
		// the same direct way $credit_refund itself already is, just above.
		$credit_recovery_eligibility = $credit_refund
			? $this->processor->credit_bookthrough_recovery_eligibility( $order, $credit_refund )
			: array( 'eligible' => false, 'reason' => 'invalid_order' );

		// v0.4.0: live, read-only customer classification + VAT regime for status.
		$classifier      = new CustomerClassifier();
		$classification  = $classifier->classify( $order );
		$regime          = ( new VatRegimeResolver() )->resolve( $classification );
		$customer_class  = isset( $classification['class'] ) ? (string) $classification['class'] : '';
		$vat_regime_label = isset( $regime['label'] ) ? (string) $regime['label'] : '';
		$vat_regime_reason = isset( $regime['reason'] ) ? (string) $regime['reason'] : '';

		$status_labels = array(
			'QUEUED'                       => __( 'Wacht op verwerking', 'bros-webshop-connector-for-octopus' ),
			'WAITING_CONFIGURATION'        => __( 'Wacht op connector/dossier', 'bros-webshop-connector-for-octopus' ),
			'CREATE_PENDING'               => __( 'Factuur wordt aangemaakt', 'bros-webshop-connector-for-octopus' ),
			'INVOICE_CREATED'              => __( 'Factuur aangemaakt - afronding bezig', 'bros-webshop-connector-for-octopus' ),
			'WAITING_BOOKTHROUGH_BATCH'    => __( 'Factuur klaar - wacht op batch', 'bros-webshop-connector-for-octopus' ),
			'PDF_READY'                    => __( 'Factuur klaar', 'bros-webshop-connector-for-octopus' ),
			'BOOKED'                       => __( 'Verwerkt in Octopus', 'bros-webshop-connector-for-octopus' ),
			'B2C_PDF_SENT'                 => __( 'Verwerkt en factuurmail aangeboden', 'bros-webshop-connector-for-octopus' ),
			'RETRY_REQUIRED'               => __( 'Wacht op Octopus', 'bros-webshop-connector-for-octopus' ),
			'AUTH_REQUIRED'                => __( 'Octopus opnieuw verbinden', 'bros-webshop-connector-for-octopus' ),
			'ACTION_REQUIRED'              => __( 'Actie nodig', 'bros-webshop-connector-for-octopus' ),
			'WAITING_PAYMENT'              => __( 'Wacht op betaling', 'bros-webshop-connector-for-octopus' ),
			'CREDIT_NOTE_REQUIRED'         => __( 'Creditnota vraagt controle', 'bros-webshop-connector-for-octopus' ),
			'CREDIT_NOTE_QUEUED'           => __( 'Creditnota wacht op verwerking', 'bros-webshop-connector-for-octopus' ),
			'CREDIT_NOTE_CREATED'          => __( 'Creditnota aangemaakt - afronding bezig', 'bros-webshop-connector-for-octopus' ),
			'CREDIT_NOTE_WAITING_BATCH'    => __( 'Creditnota klaar - wacht op batch', 'bros-webshop-connector-for-octopus' ),
			'CREDIT_NOTE_BOOKED'           => __( 'Creditnota verwerkt in Octopus', 'bros-webshop-connector-for-octopus' ),
			'CREDIT_NOTE_ACTION_REQUIRED'  => __( 'Creditnota vraagt actie', 'bros-webshop-connector-for-octopus' ),
			'CREDIT_NOTE_MANUAL_BOOKTHROUGH_REQUIRED' => __( 'Creditnota controleren in Octopus', 'bros-webshop-connector-for-octopus' ),
			'CREDIT_NOTE_RETRY_REQUIRED'   => __( 'Creditnota wacht op Octopus', 'bros-webshop-connector-for-octopus' ),
			'CREDIT_NOTE_AUTH_REQUIRED'    => __( 'Octopus opnieuw verbinden voor creditnota', 'bros-webshop-connector-for-octopus' ),
			'WAITING_DELIVERY_SEQUENCE'    => __( 'Wacht op eerdere factuur', 'bros-webshop-connector-for-octopus' ),
			// 1.0.50-test: root cause WooCommerce order #210 / Octopus V5/11 -
			// a manual F12 confirmation that Octopus's GET /buysellbookings only
			// found+matched (never proven) must never read as "Doorgeboekt".
			'MANUAL_CONFIRMED_UNVERIFIED'  => __( 'Handmatig uitgevoerd - niet technisch geverifieerd', 'bros-webshop-connector-for-octopus' ),
			'CREDIT_NOTE_MANUAL_CONFIRMED_UNVERIFIED' => __( 'Creditnota: handmatig uitgevoerd - niet technisch geverifieerd', 'bros-webshop-connector-for-octopus' ),
			// 1.0.58-test: credit-note delivery statuses (automatic Octopus/Peppol
			// send, added in 1.0.56-test) previously had no label here and fell
			// back to the raw internal status string.
			'CREDIT_NOTE_WAITING_DELIVERY' => __( 'Creditnota wacht op leveringsbevestiging', 'bros-webshop-connector-for-octopus' ),
			'CREDIT_NOTE_PEPPOL_SENT'      => __( 'Creditnota verzonden via Peppol', 'bros-webshop-connector-for-octopus' ),
			'CREDIT_NOTE_EMAIL_SENT'       => __( 'Creditnota verzonden via e-mail', 'bros-webshop-connector-for-octopus' ),
		);
		$status_label = isset( $status_labels[ $status ] ) ? $status_labels[ $status ] : ( '' !== $status ? $status : __( 'Nog niet verwerkt', 'bros-webshop-connector-for-octopus' ) );

		/*
		 * These internal bookthrough/DMS/e-mail status values are stored as raw
		 * uppercase codes in order meta (see PaidOrderProcessor) and compared
		 * literally elsewhere. That stored value must never change. Only the
		 * label shown to the administrator here is translated; an unmapped code
		 * still falls back to the raw stored value.
		 */
		$bookthrough_status_labels = array(
			'WACHT OP BATCH'          => __( 'Wacht op batch', 'bros-webshop-connector-for-octopus' ),
			'SCHEDULING REQUIRED'      => __( 'De automatische verwerking is niet ingepland. Actie vereist.', 'bros-webshop-connector-for-octopus' ),
			'DOORGEBOEKT'             => __( 'Doorgeboekt', 'bros-webshop-connector-for-octopus' ),
			'NIET DOORGEBOEKT'        => __( 'Niet doorgeboekt', 'bros-webshop-connector-for-octopus' ),
			'BLOKKEERD BEDRAG'        => __( 'Geblokkeerd door bedragcontrole', 'bros-webshop-connector-for-octopus' ),
			'AANGEMAAKT'              => __( 'Aangemaakt', 'bros-webshop-connector-for-octopus' ),
			'MANUAL_BOOKTHROUGH_REQUIRED' => __( 'Handmatige bevestiging nodig', 'bros-webshop-connector-for-octopus' ),
			// 1.0.50-test: shared by both the invoice ($booked) and credit-note
			// ($credit_bookthrough/$credit_status) lookups below.
			'MANUAL_CONFIRMED_UNVERIFIED' => __( 'Handmatig uitgevoerd - niet technisch geverifieerd', 'bros-webshop-connector-for-octopus' ),
			// 1.0.58-test: $credit_status ($_bros_octopus_free_credit_note_status) now
			// also carries these delivery values (see PaidOrderProcessor), so the
			// "Octopus-creditnota:" line below needs matching labels too.
			'WAITING_DELIVERY' => __( 'Wacht op leveringsbevestiging', 'bros-webshop-connector-for-octopus' ),
			'PEPPOL_SENT'       => __( 'Verzonden via Peppol', 'bros-webshop-connector-for-octopus' ),
			'EMAIL_SENT'        => __( 'Verzonden via e-mail', 'bros-webshop-connector-for-octopus' ),
		);
		$dms_status_labels = array(
			'WACHT OP BATCH'          => __( 'Wacht op batch', 'bros-webshop-connector-for-octopus' ),
			'WACHT OP BEDRAGCONTROLE' => __( 'Wacht op bedragcontrole', 'bros-webshop-connector-for-octopus' ),
			'NATIVE GEKOPPELD'        => __( 'Native gekoppeld', 'bros-webshop-connector-for-octopus' ),
			'GEKOPPELD'               => __( 'Gekoppeld', 'bros-webshop-connector-for-octopus' ),
			'NIET GEKOPPELD'          => __( 'Niet gekoppeld', 'bros-webshop-connector-for-octopus' ),
			'ONZEKER'                 => __( 'Onzeker', 'bros-webshop-connector-for-octopus' ),
			'BEZIG'                   => __( 'Bezig', 'bros-webshop-connector-for-octopus' ),
			'ONBEVESTIGD_VIA_RECONCILIATION' => __( 'Boeking bevestigd via reconciliation, DMS-koppeling niet bevestigd', 'bros-webshop-connector-for-octopus' ),
			'WACHT OP BACKFILL'       => __( 'Wacht op DMS-herstel', 'bros-webshop-connector-for-octopus' ),
		);
		$b2c_email_status_labels = array(
			'OCTOPUS_DELIVERY'    => __( 'Octopus verzorgt de aflevering', 'bros-webshop-connector-for-octopus' ),
			'WAITING_BOOKTHROUGH' => __( 'Wacht op doorboeken', 'bros-webshop-connector-for-octopus' ),
			'WAITING_PDF'         => __( 'Wacht op PDF', 'bros-webshop-connector-for-octopus' ),
			'INVALID_EMAIL'       => __( 'Ongeldig e-mailadres', 'bros-webshop-connector-for-octopus' ),
			'WAITING_SEQUENCE'    => __( 'Wacht op vorige factuur', 'bros-webshop-connector-for-octopus' ),
			'SENDING'             => __( 'Wordt verzonden', 'bros-webshop-connector-for-octopus' ),
			'FAILED'              => __( 'Mislukt', 'bros-webshop-connector-for-octopus' ),
			'SENT'                => __( 'Verzonden', 'bros-webshop-connector-for-octopus' ),
			'MANUALLY_SKIPPED'    => __( 'Handmatig afgehandeld (niet verzonden)', 'bros-webshop-connector-for-octopus' ),
		);
		$readiness_report = $this->gate->readiness_report();
		$settings_url = admin_url( 'admin.php?page=bros-octopus-free-settings' );
		$write_blocked = empty( $readiness_report['dossier_write']['ready'] );
		$configuration_blocked = false;
		foreach ( $readiness_report as $readiness_key => $condition ) {
			if ( 'dossier_write' !== $readiness_key && empty( $condition['ready'] ) ) {
				$configuration_blocked = true;
				break;
			}
		}

		$delivery_labels = array(
			'DIGITAL_DOWNLOAD' => __( 'Digitale download', 'bros-webshop-connector-for-octopus' ),
			'PHYSICAL'         => __( 'Fysieke levering', 'bros-webshop-connector-for-octopus' ),
			'MIXED'            => __( 'Gemengde levering', 'bros-webshop-connector-for-octopus' ),
			'UNKNOWN'          => __( 'Niet bepaald', 'bros-webshop-connector-for-octopus' ),
		);
		?>
		<?php if ( current_user_can( 'manage_bros_connector_free' ) ) : ?>
			<p style="margin:0 0 8px;text-align:right;">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-help&topic=order_status' ) ); ?>" style="font-size:12px;text-decoration:none;"><?php echo esc_html__( 'Help voor dit scherm', 'bros-webshop-connector-for-octopus' ); ?></a>
			</p>
		<?php endif; ?>
		<?php
		/*
		 * UI CORRECTIE (2026-09-20): warning-/handmatige-actieblokken worden hier
		 * gebufferd en pas ná de status-/batchdetails hieronder uitgevoerd, zodat
		 * ze nooit meer boven de primaire statusbanner en batchstatus kunnen
		 * verschijnen. Geen van de blokken zelf (inhoud, voorwaarden, capability-
		 * checks) is gewijzigd - alleen waar de output terechtkomt.
		 */
		ob_start();
		?>
		<?php if ( ! empty( $route_blocker ) && ! $credit_manual_confirmation_required && ! ( ! empty( $recovery_eligibility['eligible'] ) && absint( $route_blocker['order_id'] ) === absint( $order->get_id() ) ) ) : ?>
			<div style="margin:0 0 12px;padding:10px 11px;border:1px solid #b32d2e;border-radius:4px;background:#fcf0f1;">
				<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
				<p style="margin:0 0 8px;color:#b32d2e;font-weight:600;"><?php echo esc_html( sprintf( __( 'Batch blocked by order #%d', 'bros-webshop-connector-for-octopus' ), absint( $route_blocker['order_id'] ) ) ); ?></p>
				<p style="margin:0 0 4px;"><strong><?php echo esc_html__( 'Order ID:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( (string) absint( $route_blocker['order_id'] ) ); ?></p>
				<p style="margin:0 0 4px;"><strong><?php echo esc_html__( 'Document number:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( (string) absint( $route_blocker['document_nr'] ) ); ?></p>
				<p style="margin:0 0 4px;"><strong><?php echo esc_html__( 'Support code:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( '' !== (string) $route_blocker['support_code'] ? (string) $route_blocker['support_code'] : '-' ); ?></p>
				<?php if ( ! empty( $route_blocker['reason'] ) ) : ?><p style="margin:0 0 4px;"><strong><?php echo esc_html__( 'Reason:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( (string) $route_blocker['reason'] ); ?></p><?php endif; ?>
				<?php if ( ! empty( $route_blocker['last_attempt_at'] ) ) : ?><p style="margin:0;"><strong><?php echo esc_html__( 'Last attempt:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( (string) $route_blocker['last_attempt_at'] . ' UTC' ); ?></p><?php endif; ?>
				<?php if ( absint( $route_blocker['order_id'] ) !== absint( $order->get_id() ) ) : ?><p class="description" style="margin:8px 0 0;"><?php echo esc_html__( 'This order remains queued behind the blocking order. Resolve or explicitly recover that order before the route can continue.', 'bros-webshop-connector-for-octopus' ); ?></p><?php endif; ?>
			</div>
		<?php endif; ?>
		<?php if ( ! empty( $b2c_delivery_blocker ) ) : ?>
			<?php // v1.0.4: edit_url comes from PaidOrderProcessor::order_edit_url(), which delegates to WC_Order::get_edit_order_url() - correct for both HPOS and legacy storage, never assumed here. ?>
			<div style="margin:0 0 12px;padding:10px 11px;border:1px solid #b32d2e;border-radius:4px;background:#fcf0f1;">
				<p style="margin:0 0 8px;color:#b32d2e;font-weight:600;"><?php echo esc_html__( 'Waiting for earlier invoice', 'bros-webshop-connector-for-octopus' ); ?></p>
				<p style="margin:0 0 4px;">
					<?php
					printf(
						/* translators: 1: blocking order ID, 2: blocking journal, 3: blocking document number. */
						esc_html__( 'Blocked by order #%1$d - document %2$s/%3$d.', 'bros-webshop-connector-for-octopus' ),
						absint( $b2c_delivery_blocker['blocking_order_id'] ),
						esc_html( $b2c_delivery_blocker['blocking_journal'] ),
						absint( $b2c_delivery_blocker['blocking_doc'] )
					);
					?>
				</p>
				<p style="margin:0 0 4px;"><strong><?php echo esc_html__( 'Current blocker delivery status:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( isset( $b2c_email_status_labels[ $b2c_delivery_blocker['blocking_status'] ] ) ? $b2c_email_status_labels[ $b2c_delivery_blocker['blocking_status'] ] : $b2c_delivery_blocker['blocking_status'] ); ?></p>
				<?php if ( ! empty( $b2c_delivery_blocker['edit_url'] ) ) : ?>
					<p style="margin:0;"><a href="<?php echo esc_url( $b2c_delivery_blocker['edit_url'] ); ?>"><?php echo esc_html__( 'Open the blocking order', 'bros-webshop-connector-for-octopus' ); ?></a></p>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<?php if ( ! empty( $recovery_eligibility['eligible'] ) && current_user_can( 'manage_bros_connector_free' ) ) : ?>
			<?php $this->render_recovery_box( $order ); ?>
		<?php endif; ?>
		<?php if ( ! empty( $send_retry_eligibility['eligible'] ) && current_user_can( 'manage_bros_connector_free' ) ) : ?>
			<?php $this->render_octopus_send_retry_box( $order ); ?>
		<?php endif; ?>
		<?php if ( 'MANUALLY_SKIPPED' === $b2c_email_status ) : ?>
			<div style="margin:0 0 12px;padding:10px 11px;border:1px solid #2271b1;border-radius:4px;background:#f6f7f7;">
				<p style="margin:0;color:#2271b1;font-weight:600;"><?php echo esc_html__( 'Lokale factuurmail handmatig overgeslagen', 'bros-webshop-connector-for-octopus' ); ?></p>
			</div>
		<?php elseif ( ! empty( $b2c_skip_eligibility['eligible'] ) && current_user_can( 'manage_bros_connector_free' ) ) : ?>
			<?php $this->render_b2c_delivery_skip_box( $order ); ?>
		<?php endif; ?>
		<?php $warning_blocks_html = ob_get_clean(); ?>
		<?php if ( $order_processing_card_available ) : ?>
			<div style="margin:0 0 12px;padding:10px 11px;border:1px solid #dba617;border-radius:4px;background:#fcf9e8;">
				<p style="margin:0 0 8px;color:#8a6100;font-weight:600;"><strong><?php echo esc_html__( 'Status:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( '' !== $order_processing_status_label ? $order_processing_status_label : $status_label ); ?></p>
				<?php if ( $order_processing_next_ts > 0 ) : ?>
					<p style="margin:0 0 4px;"><strong><?php echo esc_html__( 'Volgende verwerking:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( $this->batch_relative_label( $order_processing_next_ts ) ); ?></p>
					<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
					<p class="description" style="margin:0 0 9px;"><?php echo esc_html( sprintf( __( 'Gepland rond %s.', 'bros-webshop-connector-for-octopus' ), wp_date( get_option( 'time_format' ), $order_processing_next_ts ) ) ); ?></p>
				<?php else : ?>
					<p style="margin:0 0 9px;color:#b32d2e;"><strong><?php echo esc_html__( 'Volgende verwerking:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html__( 'Automatische verwerking is niet ingepland. Actie nodig.', 'bros-webshop-connector-for-octopus' ); ?></p>
				<?php endif; ?>
				<p class="description" style="margin:0 0 9px;"><?php echo esc_html__( 'Deze status wordt automatisch bijgewerkt.', 'bros-webshop-connector-for-octopus' ); ?></p>
			</div>
		<?php endif; ?>
		<?php if ( $credit_batch_card_available ) : ?>
			<div style="margin:0 0 12px;padding:10px 11px;border:1px solid #2271b1;border-radius:4px;background:#f6f7f7;">
				<p style="margin:0 0 6px;color:#135e96;font-weight:600;"><strong><?php echo esc_html__( 'Creditnota klaar - wacht op batch', 'bros-webshop-connector-for-octopus' ); ?></strong></p>
				<p style="margin:0 0 6px;"><strong><?php echo esc_html__( 'Creditnota boekhouding:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( isset( $bookthrough_status_labels[ $credit_bookthrough ] ) ? $bookthrough_status_labels[ $credit_bookthrough ] : $credit_bookthrough ); ?></p>
				<?php if ( $credit_batch_next_ts > 0 ) : ?>
					<p style="margin:0 0 4px;"><strong><?php echo esc_html__( 'Volgende verwerking:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( $this->batch_relative_label( $credit_batch_next_ts ) ); ?></p>
					<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
					<p style="margin:0 0 9px;"><?php echo esc_html( sprintf( __( 'Gepland rond %s.', 'bros-webshop-connector-for-octopus' ), wp_date( get_option( 'time_format' ), $credit_batch_next_ts ) ) ); ?></p>
					<p class="description" style="margin:0 0 9px;"><?php echo esc_html__( 'Andere wachtende documenten in hetzelfde dagboek delen deze batch - dit tijdstip geldt voor de hele wachtrij, niet enkel voor deze creditnota.', 'bros-webshop-connector-for-octopus' ); ?></p>
				<?php else : ?>
					<p style="margin:0 0 9px;color:#b32d2e;"><strong><?php echo esc_html__( 'Volgende verwerking:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html__( 'Automatische batch is niet ingepland. Actie nodig.', 'bros-webshop-connector-for-octopus' ); ?></p>
				<?php endif; ?>
				<p class="description" style="margin:0 0 9px;"><?php echo esc_html__( 'Deze status wordt automatisch bijgewerkt.', 'bros-webshop-connector-for-octopus' ); ?></p>
			</div>
		<?php endif; ?>
		<?php if ( $credit_manual_confirmation_required ) : ?>
			<div style="margin:0 0 12px;padding:11px 12px;border:1px solid #dba617;border-radius:4px;background:#fff8e5;">
				<p style="margin:0 0 7px;color:#8a6100;font-weight:600;"><?php echo esc_html__( 'Creditnota controleren in Octopus', 'bros-webshop-connector-for-octopus' ); ?></p>
				<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
				<p style="margin:0 0 7px;"><?php echo esc_html( sprintf( __( 'De bestaande creditnota %1$s/%2$d is aangemaakt, maar Octopus heeft de doorboeking nog niet expliciet bevestigd.', 'bros-webshop-connector-for-octopus' ), $credit_journal, $credit_doc ) ); ?></p>
				<p style="margin:0 0 9px;"><strong><?php echo esc_html__( 'Zo los je dit op:', 'bros-webshop-connector-for-octopus' ); ?></strong><br><?php echo esc_html__( 'Open deze creditnota in Octopus en kies Uitvoeren (F12). Kom daarna terug naar deze bestelling en klik op Opnieuw controleren.', 'bros-webshop-connector-for-octopus' ); ?></p>
				<?php if ( current_user_can( 'manage_bros_connector_free' ) && $this->gate->can_bookthrough_dossier( $credit_dossier_id ) && $this->bookthrough_queue->count_for( $credit_dossier_id, $credit_bookyear_id, $credit_journal ) > 0 ) : ?>
					<?php
					$credit_recheck_url = wp_nonce_url(
						add_query_arg(
							array(
								'action'   => 'bros_octopus_free_run_order_batch_now',
								'order_id' => $order->get_id(),
								'route'    => 'credit',
							),
							admin_url( 'admin-post.php' )
						),
						'bros_octopus_free_run_order_batch_now_' . $order->get_id(),
						'bros_octopus_free_batch_nonce'
					);
					?>
					<p style="margin:0;"><a class="button button-primary" href="<?php echo esc_url( $credit_recheck_url ); ?>"><?php echo esc_html__( 'Opnieuw controleren', 'bros-webshop-connector-for-octopus' ); ?></a></p>
					<p class="description" style="margin:6px 0 0;"><?php echo esc_html__( 'B.R.O.S. gebruikt de bestaande creditnota en dezelfde veilige batchcontroles. Er wordt geen nieuwe creditnota aangemaakt.', 'bros-webshop-connector-for-octopus' ); ?></p>
				<?php endif; ?>
				<?php if ( ! empty( $credit_recovery_eligibility['eligible'] ) && current_user_can( 'manage_bros_connector_free' ) ) : ?>
					<p style="margin:9px 0 7px;"><?php echo esc_html__( 'Blijft dit staan nadat je Uitvoeren (F12) al hebt gedaan? Octopus heeft dan voor deze creditnota niets meer te melden aan "Opnieuw controleren", omdat er niets meer te boeken is. Bevestig het hieronder in plaats van nogmaals te controleren.', 'bros-webshop-connector-for-octopus' ); ?></p>
					<?php $this->render_credit_recovery_box( $order, $credit_refund ); ?>
				<?php endif; ?>
				<p class="description" style="margin:9px 0 0;"><?php echo esc_html__( 'Neem pas contact op met support als deze melding na Uitvoeren (F12) en Opnieuw controleren blijft staan.', 'bros-webshop-connector-for-octopus' ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( $merge_status_into_batch_card ) : ?>
			<div style="margin:0 0 12px;padding:10px 11px;border:1px solid #2271b1;border-radius:4px;background:#f6f7f7;">
				<p style="margin:0 0 4px;color:#2271b1;font-weight:600;"><strong><?php echo esc_html__( 'Status:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( $status_label ); ?></p>
				<p style="margin:0 0 8px;"><strong><?php echo esc_html__( 'Boekhouding:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( isset( $bookthrough_status_labels[ $booked ] ) ? $bookthrough_status_labels[ $booked ] : $booked ); ?></p>
				<?php if ( $batch_next_ts > 0 ) : ?>
					<p style="margin:0 0 4px;"><strong><?php echo esc_html__( 'Volgende verwerking:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( $this->batch_relative_label( $batch_next_ts ) ); ?></p>
					<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
					<p class="description" style="margin:0 0 9px;"><?php echo esc_html( sprintf( __( 'Gepland rond %s.', 'bros-webshop-connector-for-octopus' ), wp_date( get_option( 'time_format' ), $batch_next_ts ) ) ); ?></p>
					<p class="description" style="margin:0 0 9px;"><?php echo esc_html__( 'Andere wachtende facturen in hetzelfde dagboek delen deze batch - dit tijdstip geldt voor de hele wachtrij, niet enkel voor deze order.', 'bros-webshop-connector-for-octopus' ); ?></p>
				<?php else : ?>
					<p style="margin:0 0 9px;color:#b32d2e;"><strong><?php echo esc_html__( 'Volgende verwerking:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html__( 'De automatische verwerking is niet ingepland. Actie vereist.', 'bros-webshop-connector-for-octopus' ); ?></p>
				<?php endif; ?>
				<p class="description" style="margin:0 0 9px;"><?php echo esc_html__( 'Deze status wordt automatisch bijgewerkt.', 'bros-webshop-connector-for-octopus' ); ?></p>
			</div>
		<?php endif; ?>
		<?php if ( ! $merge_status_into_batch_card && ! $order_processing_card_available ) : ?>
			<p><strong><?php echo esc_html__( 'Status:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( $status_label ); ?></p>
		<?php endif; ?>
		<?php if ( 'WAITING_CONFIGURATION' === $status ) : ?>
			<?php $readiness_failures = array(); ?>
			<?php foreach ( $readiness_report as $condition ) : ?>
				<?php if ( empty( $condition['ready'] ) && ! empty( $condition['reason'] ) ) : ?>
					<?php $readiness_failures[] = (string) $condition['reason']; ?>
				<?php endif; ?>
			<?php endforeach; ?>
			<?php if ( ! empty( $readiness_failures ) ) : ?>
				<p><strong><?php echo esc_html__( 'Connectorcontrole:', 'bros-webshop-connector-for-octopus' ); ?></strong></p>
				<ul>
					<?php foreach ( $readiness_failures as $readiness_reason ) : ?>
						<li><?php echo esc_html( $readiness_reason ); ?></li>
					<?php endforeach; ?>
				</ul>
				<p>
					<?php if ( $configuration_blocked ) : ?>
						<a class="button button-secondary" href="<?php echo esc_url( $settings_url ); ?>"><?php echo esc_html__( 'Instellingen controleren', 'bros-webshop-connector-for-octopus' ); ?></a>
					<?php endif; ?>
				</p>
			<?php endif; ?>
		<?php endif; ?>
		<?php if ( 'RETRY_REQUIRED' === $status && $retry_at > time() ) : ?>
			<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
			<p class="description"><?php echo esc_html( sprintf( __( 'Automatische poging %1$d gepland rond %2$s.', 'bros-webshop-connector-for-octopus' ), max( 1, $retry_count ), wp_date( 'H:i:s', $retry_at ) ) ); ?></p>
		<?php endif; ?>
		<?php if ( '' !== $journal && $doc > 0 ) : ?>
			<p><strong><?php echo esc_html__( 'Octopus-factuur:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( $journal . '/' . $doc ); ?></p>
		<?php endif; ?>
		<?php if ( $dossier_id > 0 ) : ?>
			<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
			<p><strong><?php echo esc_html__( 'Dossier:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( (string) $dossier_id ); ?><?php echo $bookyear_id > 0 ? esc_html( sprintf( __( ' · boekjaar-ID %d', 'bros-webshop-connector-for-octopus' ), $bookyear_id ) ) : ''; ?></p>
		<?php endif; ?>
		<?php if ( $relation_id > 0 ) : ?>
			<p><strong><?php echo esc_html__( 'Octopus-relatie-ID:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( (string) $relation_id ); ?></p>
		<?php endif; ?>
		<?php if ( '' !== $last_attempt_at ) : ?>
			<p><strong><?php echo esc_html__( 'Laatste connectorpoging:', 'bros-webshop-connector-for-octopus' ); ?></strong><br><?php echo esc_html( $last_attempt_at . ' UTC' ); ?></p>
		<?php endif; ?>
		<?php if ( $duplicate_hits > 0 ) : ?>
			<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
			<p><strong><?php echo esc_html__( 'Duplicate guard:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( sprintf( _n( '%d bestaande-factuurcontrole', '%d bestaande-factuurcontroles', $duplicate_hits, 'bros-webshop-connector-for-octopus' ), $duplicate_hits ) ); ?><?php echo '' !== $duplicate_last_at ? esc_html( ' · ' . $duplicate_last_at . ' UTC' ) : ''; ?></p>
		<?php endif; ?>
		<?php if ( $refund_amount > 0 ) : ?>
			<hr>
			<p><strong><?php echo esc_html__( 'WooCommerce-refund:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo wp_kses_post( wc_price( $refund_amount, array( 'currency' => $order->get_currency() ) ) ); ?><?php echo $refund_id > 0 ? esc_html( ' · #' . $refund_id ) : ''; ?></p>
			<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
			<?php if ( '' !== $refund_reason ) : ?><p class="description"><?php echo esc_html( sprintf( __( 'Reden: %s', 'bros-webshop-connector-for-octopus' ), $refund_reason ) ); ?></p><?php endif; ?>
			<?php if ( '' !== $credit_status || $credit_doc > 0 ) : ?>
				<p><strong><?php echo esc_html__( 'Octopus-creditnota:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( '' !== $credit_status ? ( isset( $bookthrough_status_labels[ $credit_status ] ) ? $bookthrough_status_labels[ $credit_status ] : $credit_status ) : __( 'in verwerking', 'bros-webshop-connector-for-octopus' ) ); ?><?php echo '' !== $credit_journal && $credit_doc > 0 ? esc_html( ' · ' . $credit_journal . '/' . $credit_doc ) : ''; ?></p>
			<?php endif; ?>
			<?php if ( '' !== $credit_bookthrough && ! $credit_batch_card_available ) : ?><p><strong><?php echo esc_html__( 'Creditnota boekhouding:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( isset( $bookthrough_status_labels[ $credit_bookthrough ] ) ? $bookthrough_status_labels[ $credit_bookthrough ] : $credit_bookthrough ); ?></p><?php endif; ?>
			<?php if ( '' !== $credit_dms ) : ?><p><strong><?php echo esc_html__( 'Creditnota DMS:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( isset( $dms_status_labels[ $credit_dms ] ) ? $dms_status_labels[ $credit_dms ] : $credit_dms ); ?></p><?php endif; ?>
			<?php if ( $credit_expected_gross > 0 && $credit_actual_gross > 0 ) : ?>
				<p><strong><?php echo esc_html__( 'Centcontrole creditnota:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo wp_kses_post( wc_price( $credit_expected_gross, array( 'currency' => $order->get_currency() ) ) ); ?> → <?php echo wp_kses_post( wc_price( $credit_actual_gross, array( 'currency' => $order->get_currency() ) ) ); ?><?php if ( abs( $credit_expected_gross - $credit_actual_gross ) < 0.005 ) : ?> <span class="bros-octopus-free-badge bros-octopus-free-badge--safe"><?php echo esc_html__( 'EXACT', 'bros-webshop-connector-for-octopus' ); ?></span><?php else : ?> <span class="bros-octopus-free-badge bros-octopus-free-badge--warning"><?php echo esc_html__( 'BLOKKEERD', 'bros-webshop-connector-for-octopus' ); ?></span><?php endif; ?></p>
				<?php if ( abs( $credit_expected_gross - $credit_actual_gross ) >= 0.005 ) : ?>
					<p class="description"><?php echo esc_html__( 'Doorboeken is automatisch tegengehouden omdat het bedrag niet overeenkomt. Neem contact op met support als dit blijft aanhouden.', 'bros-webshop-connector-for-octopus' ); ?></p>
				<?php endif; ?>
			<?php elseif ( $credit_rounding_count > 0 && $credit_expected_gross > 0 ) : ?>
				<p><strong><?php echo esc_html__( 'Centcorrectie voorbereid:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo wp_kses_post( wc_price( $credit_expected_gross, array( 'currency' => $order->get_currency() ) ) ); ?><br><span class="description"><?php echo esc_html__( 'Extra unitprijs-precisie is gebruikt; de verplichte Octopus read-back bepaalt daarna pas of doorboeken is toegestaan.', 'bros-webshop-connector-for-octopus' ); ?></span></p>
			<?php endif; ?>
			<?php if ( 'MANUAL_PAYMENT_REQUIRED' === $refund_payment_status ) : ?>
				<div style="margin:10px 0;padding:10px 11px;border:1px solid #dba617;border-radius:4px;background:#fff8e5;">
					<p style="margin:0 0 4px;font-weight:600;color:#8a6100;"><?php echo esc_html__( 'Terugbetaling controleren', 'bros-webshop-connector-for-octopus' ); ?></p>
					<p class="description" style="margin:0;"><?php echo esc_html__( 'WooCommerce heeft de refund geregistreerd, maar deze betaalmethode bevestigt geen automatische terugstorting via de gateway. Controleer afzonderlijk of het bedrag effectief aan de klant is terugbetaald.', 'bros-webshop-connector-for-octopus' ); ?></p>
				</div>
			<?php elseif ( 'GATEWAY_API_CONFIRMED' === $refund_payment_status ) : ?>
				<p><strong><?php echo esc_html__( 'Geldteruggave:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html__( 'via betaalprovider aangevraagd/uitgevoerd volgens WooCommerce', 'bros-webshop-connector-for-octopus' ); ?><br><span class="description"><?php echo esc_html__( 'Dit is geen zelfstandig bewijs van banksettlement; de betaalprovider blijft de bron.', 'bros-webshop-connector-for-octopus' ); ?></span></p>
			<?php endif; ?>
			<?php if ( '' !== $credit_pdf_filename ) : ?><p><strong><?php echo esc_html__( 'Creditnota-PDF:', 'bros-webshop-connector-for-octopus' ); ?></strong><br><?php echo esc_html( $credit_pdf_filename ); ?></p><?php endif; ?>
			<?php if ( '' !== $credit_pdf_url ) : ?><p><a href="<?php echo esc_url( $credit_pdf_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Creditnota-PDF veilig openen', 'bros-webshop-connector-for-octopus' ); ?></a></p><?php endif; ?>
		<?php endif; ?>
		<?php if ( '' !== $order_reference ) : ?>
			<p><strong><?php echo esc_html__( 'Orderreferentie:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( $order_reference ); ?></p>
		<?php endif; ?>
		<?php if ( '' !== $customer_type ) : ?>
			<p><strong><?php echo esc_html__( 'Klanttype:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( $customer_type ); ?></p>
		<?php endif; ?>
		<?php if ( '' !== $customer_class ) : ?>
			<p><strong><?php echo esc_html__( 'Klantclassificatie:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( str_replace( '_', ' ', $customer_class ) ); ?></p>
		<?php endif; ?>
		<?php if ( '' !== $vat_regime_label ) : ?>
			<p><strong><?php echo esc_html__( 'Btw-regime:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( $vat_regime_label ); ?></p>
			<?php if ( '' !== $vat_regime_reason ) : ?><p class="description"><?php echo esc_html( $vat_regime_reason ); ?></p><?php endif; ?>
		<?php endif; ?>
		<?php if ( '' !== $source_vat_route ) : ?>
			<p><strong><?php echo esc_html__( 'WooCommerce fiscale bron:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( strtoupper( str_replace( '_', ' ', $source_vat_route ) ) ); ?></p>
			<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
			<p class="description"><?php echo esc_html( sprintf( __( 'Klanttype: %1$s · verificatie: %2$s. De connector verandert de checkout-btw niet achteraf.', 'bros-webshop-connector-for-octopus' ), '' !== $source_customer_type ? $source_customer_type : '-', '' !== $source_vat_verification ? strtoupper( $source_vat_verification ) : '-' ) ); ?></p>
		<?php elseif ( '' !== $checkout_vies_status || 'yes' === $checkout_reverse_charge ) : ?>
			<p><strong><?php echo esc_html__( 'Legacy checkout VAT audit:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo 'yes' === $checkout_reverse_charge ? esc_html__( 'REVERSE CHARGE ACTIEF', 'bros-webshop-connector-for-octopus' ) : esc_html__( 'geen verlegging', 'bros-webshop-connector-for-octopus' ); ?></p>
			<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
			<p class="description"><?php echo esc_html( sprintf( __( 'Status: %1$s · bron: %2$s · btw vóór: %3$s · btw na: %4$s', 'bros-webshop-connector-for-octopus' ), '' !== $checkout_vies_status ? strtoupper( $checkout_vies_status ) : '-', '' !== $checkout_vies_source ? strtoupper( $checkout_vies_source ) : '-', wp_strip_all_tags( wc_price( $checkout_vat_before, array( 'currency' => $order->get_currency() ) ) ), wp_strip_all_tags( wc_price( $checkout_vat_after, array( 'currency' => $order->get_currency() ) ) ) ) ); ?></p>
		<?php endif; ?>
		<?php
		$invoice_delivery_label = 'octopus_auto' === $invoice_delivery_mode
			? __( 'Automatisch via Octopus - Peppol indien mogelijk', 'bros-webshop-connector-for-octopus' )
			: __( 'Peppol niet automatisch verstuurd', 'bros-webshop-connector-for-octopus' );
		if ( 'PEPPOL_SENT' === $status || 'PEPPOL_SEND_OK' === $octopus_delivery_state ) {
			$invoice_delivery_label = __( 'Succesvol via Peppol verzonden', 'bros-webshop-connector-for-octopus' );
		} elseif ( 'OCTOPUS_EMAIL_SENT' === $status || in_array( $octopus_delivery_state, array( 'EMAILED', 'PRINTED_AND_EMAILED' ), true ) ) {
			$invoice_delivery_label = __( 'Verzonden via e-mail door Octopus', 'bros-webshop-connector-for-octopus' );
		} elseif ( 'octopus_auto' === $invoice_delivery_mode && 'PEPPOL_SENDING_IN_PROGRESS' === $octopus_delivery_state ) {
			$invoice_delivery_label = __( 'Peppol-verzending onderweg', 'bros-webshop-connector-for-octopus' );
		} elseif ( 'octopus_auto' === $invoice_delivery_mode && 'FAILED' === $octopus_send_status ) {
			$invoice_delivery_label = __( 'Octopus-verzending niet gelukt - controleer de order', 'bros-webshop-connector-for-octopus' );
		} elseif ( 'octopus_auto' === $invoice_delivery_mode && in_array( $octopus_send_status, array( 'SENDING', 'REQUESTED', 'WAITING_DELIVERY', 'REQUEST_UNCERTAIN' ), true ) ) {
			$invoice_delivery_label = 'MAIL' === $octopus_send_method
				? __( 'Octopus koos e-mail als aflevermethode - wacht op bevestiging', 'bros-webshop-connector-for-octopus' )
				: __( 'Automatische Octopus-verzending bezig', 'bros-webshop-connector-for-octopus' );
		}
		?>
		<p><strong><?php echo esc_html__( 'Factuurverzending:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( $invoice_delivery_label ); ?></p>
			<?php if ( '' !== $tax_country && '' !== $tax_route ) : ?>
				<p><strong><?php echo esc_html( 'NL' === $tax_country ? __( 'NL-btw-route:', 'bros-webshop-connector-for-octopus' ) : __( 'Btw-route:', 'bros-webshop-connector-for-octopus' ) ); ?></strong> <?php echo esc_html( strtoupper( str_replace( '_', ' ', $tax_route ) ) ); ?><?php echo '' !== $tax_vat_code_override ? esc_html( ' · Octopus ' . $tax_vat_code_override ) : ''; ?></p>
			<?php endif; ?>
		<?php if ( '' !== $delivery_type ) : ?>
			<p><strong><?php echo esc_html__( 'Levering:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( isset( $delivery_labels[ $delivery_type ] ) ? $delivery_labels[ $delivery_type ] : $delivery_type ); ?><?php echo '' !== $delivery_date ? esc_html( ' - ' . $delivery_date ) : ''; ?></p>
		<?php endif; ?>
		<?php if ( $order->is_paid() ) : ?>
			<p><strong><?php echo esc_html__( 'WooCommerce-betaling:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html__( 'BETAALD', 'bros-webshop-connector-for-octopus' ); ?><?php echo '' !== $payment_method ? esc_html( ' - ' . $payment_method ) : ''; ?></p>
		<?php endif; ?>
		<?php if ( '' !== $order_amount_readback_status && $order_amount_readback_expected > 0 ) : ?>
			<?php
			$readback_labels = array(
				'EXACT'    => __( 'Exact', 'bros-webshop-connector-for-octopus' ),
				'MISMATCH' => __( 'Afwijkend', 'bros-webshop-connector-for-octopus' ),
			);
			$readback_label = isset( $readback_labels[ $order_amount_readback_status ] ) ? $readback_labels[ $order_amount_readback_status ] : $order_amount_readback_status;
			?>
			<p><strong><?php echo esc_html__( 'Centcontrole factuur:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo wp_kses_post( wc_price( $order_amount_readback_expected, array( 'currency' => $order->get_currency() ) ) ); ?> → <?php echo wp_kses_post( wc_price( $order_amount_readback_actual, array( 'currency' => $order->get_currency() ) ) ); ?> <span class="bros-octopus-free-badge <?php echo 'EXACT' === $order_amount_readback_status ? 'bros-octopus-free-badge--safe' : 'bros-octopus-free-badge--warning'; ?>"><?php echo esc_html( $readback_label ); ?></span></p>
			<?php if ( 'EXACT' !== $order_amount_readback_status ) : ?>
				<p class="description"><?php echo esc_html__( 'Doorboeken is automatisch tegengehouden omdat het bedrag niet overeenkomt. Neem contact op met support als dit blijft aanhouden.', 'bros-webshop-connector-for-octopus' ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
		<?php if ( '' !== $booked && ! $batch_card_available ) : ?>
			<p><strong><?php echo esc_html__( 'Boekhouding:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( isset( $bookthrough_status_labels[ $booked ] ) ? $bookthrough_status_labels[ $booked ] : $booked ); ?></p>
		<?php endif; ?>
		<?php if ( $batch_card_available && ! $merge_status_into_batch_card ) : ?>
			<div style="margin:0 0 12px;padding:10px 11px;border:1px solid #dcdcde;border-radius:4px;background:#f6f7f7;">
				<?php if ( $merge_status_into_batch_card ) : ?>
					<p style="margin:0 0 4px;"><strong><?php echo esc_html__( 'Status:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( $status_label ); ?></p>
				<?php endif; ?>
				<p style="margin:0 0 8px;"><strong><?php echo esc_html__( 'Boekhouding:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( isset( $bookthrough_status_labels[ $booked ] ) ? $bookthrough_status_labels[ $booked ] : $booked ); ?></p>
				<?php if ( $batch_next_ts > 0 ) : ?>
					<p style="margin:0 0 4px;"><strong><?php echo esc_html__( 'Volgende verwerking:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( $this->batch_relative_label( $batch_next_ts ) ); ?></p>
					<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
					<p class="description" style="margin:0 0 9px;"><?php echo esc_html( sprintf( __( 'Gepland rond %s.', 'bros-webshop-connector-for-octopus' ), wp_date( get_option( 'time_format' ), $batch_next_ts ) ) ); ?></p>
					<p class="description" style="margin:0 0 9px;"><?php echo esc_html__( 'Andere wachtende facturen in hetzelfde dagboek delen deze batch - dit tijdstip geldt voor de hele wachtrij, niet enkel voor deze order.', 'bros-webshop-connector-for-octopus' ); ?></p>
				<?php else : ?>
					<p style="margin:0 0 9px;color:#b32d2e;"><strong><?php echo esc_html__( 'Volgende verwerking:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html__( 'De automatische verwerking is niet ingepland. Actie vereist.', 'bros-webshop-connector-for-octopus' ); ?></p>
				<?php endif; ?>
				<p class="description" style="margin:0 0 9px;"><?php echo esc_html__( 'Deze status wordt automatisch bijgewerkt.', 'bros-webshop-connector-for-octopus' ); ?></p>
			</div>
		<?php elseif ( 'DOORGEBOEKT' === strtoupper( $booked ) && '' !== $bookthrough_at ) : ?>
			<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
			<p class="description"><?php echo esc_html( sprintf( __( 'Verwerkt op %s.', 'bros-webshop-connector-for-octopus' ), get_date_from_gmt( $bookthrough_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) ); ?></p>
		<?php endif; ?>
		<?php
		// UI CORRECTIE (2026-09-20): waarschuwingen/handmatige acties (gebufferd
		// hierboven) staan hier bewust ná de primaire statusbanner en de
		// status-/batchdetails, nooit ervoor.
		echo $warning_blocks_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already-escaped template output captured verbatim from the unchanged blocks above.
		?>
		<?php if ( '' !== $book_comment ) : ?><p class="description"><?php echo esc_html( $book_comment ); ?></p><?php endif; ?>
		<?php if ( '' !== $dms_attachment_status ) : ?>
			<p><strong><?php echo esc_html__( 'DMS-factuur achter boeking:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( isset( $dms_status_labels[ $dms_attachment_status ] ) ? $dms_status_labels[ $dms_attachment_status ] : $dms_attachment_status ); ?></p>
			<?php if ( 'OCTOPUS_NATIVE_ATTACH_UBL' === $dms_attachment_mode ) : ?><p class="description"><?php echo esc_html__( 'Methode: Octopus-native attachUbl (UBL + ingesloten PDF)', 'bros-webshop-connector-for-octopus' ); ?><?php echo '' !== $dms_attachment_at ? esc_html( ' · ' . $dms_attachment_at . ' UTC' ) : ''; ?></p><?php endif; ?>
			<?php if ( 'REST_BACKFILL_PDF' === $dms_attachment_mode ) : ?><p class="description"><?php echo esc_html__( 'Methode: expliciete REST DMS-backfill', 'bros-webshop-connector-for-octopus' ); ?></p><?php endif; ?>
			<?php if ( '' !== $dms_attachment_filename ) : ?><p class="description"><?php echo esc_html( $dms_attachment_filename ); ?><?php echo '' !== $dms_attachment_at && 'OCTOPUS_NATIVE_ATTACH_UBL' !== $dms_attachment_mode ? esc_html( ' · ' . $dms_attachment_at . ' UTC' ) : ''; ?></p><?php endif; ?>
			<?php if ( '' !== $dms_attachment_comment ) : ?><p class="description"><?php echo esc_html( $dms_attachment_comment ); ?></p><?php endif; ?>
		<?php endif; ?>
		<?php if ( '' !== $reconciliation ) : ?>
			<p><strong><?php echo esc_html__( 'Financiële afpunting:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html__( 'niet automatisch uitgevoerd; Octopus/CODA blijft leidend', 'bros-webshop-connector-for-octopus' ); ?></p>
		<?php endif; ?>
		<?php if ( '' !== $b2c_email_status && 'NOT_APPLICABLE' !== $b2c_email_status ) : ?>
			<p><strong><?php echo esc_html__( 'PDF-factuurmail:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( isset( $b2c_email_status_labels[ $b2c_email_status ] ) ? $b2c_email_status_labels[ $b2c_email_status ] : $b2c_email_status ); ?><?php echo '' !== $b2c_email_recipient ? esc_html( ' - ' . $b2c_email_recipient ) : ''; ?></p>
			<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
			<?php if ( '' !== $b2c_email_sent_at ) : ?><p class="description"><?php echo esc_html( sprintf( __( 'Mailopdracht geaccepteerd op %s (geen bewijs van mailbox-aflevering).', 'bros-webshop-connector-for-octopus' ), $b2c_email_sent_at ) ); ?></p><?php endif; ?>
		<?php endif; ?>
		<?php if ( '' !== $pdf ) : ?>
			<p><strong><?php echo esc_html__( 'Lokale PDF:', 'bros-webshop-connector-for-octopus' ); ?></strong><br><?php echo esc_html( $pdf ); ?></p>
			<?php if ( '' !== $url ) : ?><p><a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'PDF veilig openen', 'bros-webshop-connector-for-octopus' ); ?></a></p><?php endif; ?>
		<?php endif; ?>
		<?php if ( '' !== $code && ! $credit_manual_confirmation_required ) : ?><p><strong><?php echo esc_html__( 'Supportcode:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( $code ); ?></p><?php endif; ?>
		<?php if ( '' !== $message && ! $credit_manual_confirmation_required ) : ?><p><?php echo esc_html( $message ); ?></p><?php endif; ?>
		<?php // Phase 2D cleanup: the former "Controleer EU-particulier"/OSS repair
		// panel here was confirmed unreachable - nothing in Free's order
		// processing pipeline (PaidOrderProcessor::process()) ever sets
		// SupportCode::VAT_REGIME_ACTION_REQUIRED anymore, since the hard
		// Belgium-only guard runs before any EU-B2C/OSS regime logic could be
		// reached. Removed rather than left as dead, OSS-referencing markup. ?>
		<?php if ( SupportCode::RELATION_IDENTITY_MISMATCH === $code && 0 === $doc && current_user_can( 'manage_bros_connector_free' ) ) : ?>
			<?php
			$repair_url = wp_nonce_url(
				add_query_arg(
					array(
						'action'   => 'bros_octopus_free_repair_relation',
						'order_id' => $order->get_id(),
					),
					admin_url( 'admin-post.php' )
				),
				'bros_octopus_free_repair_relation_' . $order->get_id(),
				'bros_octopus_free_relation_nonce'
			);
			?>
			<div style="margin:12px 0 4px;padding:12px;background:#fff8e5;border-left:4px solid #dba617;">
				<p style="margin:0 0 6px;"><strong><?php echo esc_html__( 'Actie nodig', 'bros-webshop-connector-for-octopus' ); ?></strong></p>
				<p style="margin:0 0 10px;"><?php echo esc_html__( 'De klantgegevens komen niet overeen met de gekoppelde Octopus-relatie. Zijn naam, e-mail en factuuradres in deze bestelling correct? Herstel dan de koppeling. B.R.O.S. zoekt opnieuw naar een exact passende relatie en maakt alleen indien nodig een nieuwe. Bestaande relaties en facturen worden niet overschreven.', 'bros-webshop-connector-for-octopus' ); ?></p>
				<p style="margin:0;"><a class="button button-primary" href="<?php echo esc_url( $repair_url ); ?>"><?php echo esc_html__( 'Klantkoppeling herstellen', 'bros-webshop-connector-for-octopus' ); ?></a></p>
			</div>
		<?php endif; ?>
		<?php if ( ! empty( $preflight ) ) : ?>
			<hr>
			<p><strong><?php echo esc_html__( 'WooCommerce preflight:', 'bros-webshop-connector-for-octopus' ); ?></strong></p>
			<?php
			$preflight_bits = array();
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			if ( isset( $preflight['product_lines'] ) ) { $preflight_bits[] = sprintf( __( 'producten %d', 'bros-webshop-connector-for-octopus' ), absint( $preflight['product_lines'] ) ); }
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			if ( ! empty( $preflight['shipping_lines'] ) ) { $preflight_bits[] = sprintf( __( 'verzending %d', 'bros-webshop-connector-for-octopus' ), absint( $preflight['shipping_lines'] ) ); }
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			if ( ! empty( $preflight['fee_lines'] ) ) { $preflight_bits[] = sprintf( __( 'kosten %d', 'bros-webshop-connector-for-octopus' ), absint( $preflight['fee_lines'] ) ); }
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			if ( ! empty( $preflight['vat_rates'] ) && is_array( $preflight['vat_rates'] ) ) { $preflight_bits[] = sprintf( __( 'btw %s', 'bros-webshop-connector-for-octopus' ), implode( '% / ', array_map( static function ( $rate ) { return wc_format_localized_decimal( (float) $rate ); }, $preflight['vat_rates'] ) ) . '%' ); }
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			if ( ! empty( $preflight['coupon_codes'] ) && is_array( $preflight['coupon_codes'] ) ) { $preflight_bits[] = sprintf( __( 'coupon %s', 'bros-webshop-connector-for-octopus' ), implode( ', ', array_map( 'sanitize_text_field', $preflight['coupon_codes'] ) ) ); }
			?>
			<p class="description"><?php echo esc_html( implode( ' · ', $preflight_bits ) ); ?></p>
			<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
			<p class="description"><?php echo esc_html( sprintf( __( 'Regels incl. btw: %1$s · WooCommerce totaal: %2$s.', 'bros-webshop-connector-for-octopus' ), wp_strip_all_tags( wc_price( isset( $preflight['captured_gross'] ) ? (float) $preflight['captured_gross'] : 0, array( 'currency' => $order->get_currency() ) ) ), wp_strip_all_tags( wc_price( isset( $preflight['woo_order_total'] ) ? (float) $preflight['woo_order_total'] : 0, array( 'currency' => $order->get_currency() ) ) ) ) ); ?></p>
		<?php endif; ?>
		<?php if ( '' !== $api_error_code || '' !== $api_error_message ) : ?>
			<hr>
			<p><strong><?php echo esc_html__( 'Octopus-diagnose:', 'bros-webshop-connector-for-octopus' ); ?></strong></p>
			<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
			<?php if ( '' !== $api_error_code ) : ?><p><?php echo esc_html( sprintf( __( 'API-foutcode: %s', 'bros-webshop-connector-for-octopus' ), $api_error_code ) ); ?></p><?php endif; ?>
			<?php if ( '' !== $api_error_message ) : ?><p><?php echo esc_html( $api_error_message ); ?></p><?php endif; ?>
		<?php endif; ?>
		<?php if ( ! empty( $diagnostics ) ) : ?>
			<details style="margin-top:10px">
				<summary><strong><?php echo esc_html__( 'Veilige technische details', 'bros-webshop-connector-for-octopus' ); ?></strong></summary>
				<p class="description">
					<?php
					$bits = array();
					$map = array(
						'dossier_id' => __( 'dossier', 'bros-webshop-connector-for-octopus' ),
						'bookyear_id' => __( 'boekjaar', 'bros-webshop-connector-for-octopus' ),
						'journal' => __( 'dagboek', 'bros-webshop-connector-for-octopus' ),
						'document_nr' => __( 'document', 'bros-webshop-connector-for-octopus' ),
						'period_nr' => __( 'periode', 'bros-webshop-connector-for-octopus' ),
						'document_date' => __( 'datum', 'bros-webshop-connector-for-octopus' ),
						'currency' => __( 'valuta', 'bros-webshop-connector-for-octopus' ),
						'relation_id' => __( 'relatie-ID', 'bros-webshop-connector-for-octopus' ),
						'line_count' => __( 'regels', 'bros-webshop-connector-for-octopus' ),
					);
					foreach ( $map as $key => $label ) {
						if ( isset( $diagnostics[ $key ] ) && '' !== (string) $diagnostics[ $key ] ) {
							$bits[] = $label . ': ' . (string) $diagnostics[ $key ];
						}
					}
					echo esc_html( implode( ' · ', $bits ) );
					?>
				</p>
				<?php if ( ! empty( $diagnostics['article_mapping_note'] ) ) : ?>
					<p class="description"><?php echo esc_html( LanguagePreference::translate_stored_text( (string) $diagnostics['article_mapping_note'] ) ); ?></p>
				<?php endif; ?>
				<?php if ( ! empty( $diagnostics['lines'] ) && is_array( $diagnostics['lines'] ) ) : ?>
					<?php foreach ( $diagnostics['lines'] as $index => $line ) : if ( ! is_array( $line ) ) { continue; } ?>
						<p class="description">
							<?php
							$source_bits = array();
							if ( ! empty( $line['woo_product_id'] ) ) {
								/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
								$source_bits[] = sprintf( __( 'Woo-product %d', 'bros-webshop-connector-for-octopus' ), absint( $line['woo_product_id'] ) );
							}
							if ( ! empty( $line['woo_variation_id'] ) ) {
								/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
								$source_bits[] = sprintf( __( 'variant %d', 'bros-webshop-connector-for-octopus' ), absint( $line['woo_variation_id'] ) );
							}
							if ( ! empty( $line['woo_sku'] ) ) {
								/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
								$source_bits[] = sprintf( __( 'SKU %s', 'bros-webshop-connector-for-octopus' ), sanitize_text_field( (string) $line['woo_sku'] ) );
							}
							if ( ! empty( $line['octopus_article_sent'] ) ) {
								$article_state = sprintf(
									/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
									__( 'artikel %1$s via extern nr. %2$s', 'bros-webshop-connector-for-octopus' ),
									! empty( $line['octopus_article_code'] ) ? sanitize_text_field( (string) $line['octopus_article_code'] ) : absint( $line['octopus_article_key'] ),
									! empty( $line['octopus_extern_product_nr'] ) ? sanitize_text_field( (string) $line['octopus_extern_product_nr'] ) : '-'
								);
							} elseif ( ! empty( $line['octopus_article_mapped'] ) ) {
								$article_state = sprintf(
									/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
									__( 'mapping %s actief, maar geen API-artikelreferentie verstuurd', 'bros-webshop-connector-for-octopus' ),
									! empty( $line['octopus_article_code'] ) ? sanitize_text_field( (string) $line['octopus_article_code'] ) : absint( $line['octopus_article_key'] )
								);
							} else {
								$article_state = __( 'vrije factuurlijn', 'bros-webshop-connector-for-octopus' );
							}
							echo esc_html(
								sprintf(
									/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
									__( 'Regel %1$d: %2$s · aantal %3$s · prijs %4$s · btw-code %5$s · rekening %6$s · %7$s', 'bros-webshop-connector-for-octopus' ),
									$index + 1,
									implode( ' · ', $source_bits ),
									isset( $line['count'] ) ? $line['count'] : '',
									isset( $line['unit_price'] ) ? $line['unit_price'] : '',
									isset( $line['vat_code'] ) ? $line['vat_code'] : '',
									isset( $line['account'] ) ? $line['account'] : '',
									$article_state
								)
							);
							?>
						</p>
					<?php endforeach; ?>
				<?php endif; ?>

				<?php foreach ( array( 'readback_after_create' => __( 'Octopus read-back na creatie', 'bros-webshop-connector-for-octopus' ), 'readback_after_bookthrough' => __( 'Octopus read-back na doorboeken', 'bros-webshop-connector-for-octopus' ) ) as $readback_key => $readback_label ) : ?>
					<?php if ( ! empty( $diagnostics[ $readback_key ]['lines'] ) && is_array( $diagnostics[ $readback_key ]['lines'] ) ) : ?>
						<p><strong><?php echo esc_html( $readback_label ); ?></strong></p>
						<?php foreach ( $diagnostics[ $readback_key ]['lines'] as $index => $line ) : if ( ! is_array( $line ) ) { continue; } ?>
							<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
							<p class="description"><?php echo esc_html( sprintf( __( 'Regel %1$d: omschrijving %2$s · btw %3$s · rekening %4$s · artikelref. %5$s', 'bros-webshop-connector-for-octopus' ), $index + 1, isset( $line['description'] ) ? $line['description'] : '', isset( $line['vat_code'] ) ? $line['vat_code'] : '', isset( $line['account'] ) ? $line['account'] : '', ! empty( $line['article_ref'] ) ? $line['article_ref'] : '-' ) ); ?></p>
						<?php endforeach; ?>
					<?php endif; ?>
				<?php endforeach; ?>
			</details>
		<?php endif; ?>
		<p class="description"><?php echo esc_html__( 'WooCommerce blijft de bron voor de financiële orderwaarden en initieert webshop-refunds. De connector maakt per WooCommerce-refund maximaal één aparte Octopus-creditnota en wijzigt de oorspronkelijke verkoopfactuur niet. Onveilig verdeelbare gedeeltelijke bedrag-only refunds stoppen fail-closed. Automatische Octopus-verzending is een bewuste opt-in en wordt per factuur vastgelegd. De connector verwerkt uitsluitend bestellingen met een Belgisch facturatie-/afleveradres en 21% btw; een betaalde order wordt fiscaal nooit achteraf herschreven.', 'bros-webshop-connector-for-octopus' ); ?></p>
		<?php
		$html = ob_get_clean();
		return array(
			'html'     => $html,
			'terminal' => ! empty( $primary_bucket['terminal'] ),
		);
	}

	/**
	 * 1.0.35-test: return the real Action Scheduler timestamp for the initial
	 * paid-order processing action. A boolean true means Action Scheduler sees
	 * the action as currently in progress; expose that as "elk moment" by using
	 * the current epoch without inventing a future time.
	 */
	private function paid_order_next_scheduled_timestamp( $order_id ) {
		$order_id = absint( $order_id );
		if ( $order_id <= 0 || ! function_exists( 'as_next_scheduled_action' ) ) {
			return 0;
		}

		$next = as_next_scheduled_action(
			'bros_octopus_free_process_paid_order',
			array( $order_id ),
			'bros-octopus-free'
		);

		if ( is_numeric( $next ) && (int) $next > 0 ) {
			return (int) $next;
		}
		if ( true === $next ) {
			return time();
		}
		return 0;
	}

	/**
	 * UI CORRECTIE (2026-09-20): server-side relative countdown text, computed
	 * fresh on every render (initial load AND every 20-second AJAX refresh) so
	 * it can never depend on a client-side script re-running after an
	 * innerHTML swap. Pure Unix-timestamp arithmetic (both $next_ts and time()
	 * are UTC epoch seconds), so this is timezone-agnostic by construction -
	 * no PHP server timezone, no browser timezone, nothing to keep in sync.
	 * $next_ts itself is always the real Action Scheduler timestamp for the
	 * shared route (BookThroughQueue::next_scheduled_timestamp()), never a
	 * locally recomputed "now + AUTO_DELAY_SECONDS" guess.
	 */
	private function batch_relative_label( $next_ts ) {
		$seconds_left = (int) $next_ts - time();
		if ( $seconds_left <= 0 ) {
			return __( 'elk moment', 'bros-webshop-connector-for-octopus' );
		}
		$minutes_left = (int) ceil( $seconds_left / 60 );
		$hours        = intdiv( $minutes_left, 60 );
		$mins         = $minutes_left % 60;
		return $hours > 0
			/* translators: 1: hours, 2: minutes. */
			? sprintf( __( '±%1$du %2$dm', 'bros-webshop-connector-for-octopus' ), $hours, $mins )
			/* translators: %d: minutes. */
			: sprintf( __( '±%d min', 'bros-webshop-connector-for-octopus' ), $mins );
	}

	/**
	 * 1.0.45-test: AJAX status refresh. Strictly read-only -- it renders the
	 * current status panel and never writes order meta, never touches the
	 * book-through queue, and never calls into PaidOrderProcessor's write
	 * paths. The overdue-book-through-route watchdog that used to live here
	 * (able to trigger process_bookthrough_batch() as a side effect of a
	 * browser poll) has moved to PaidOrderProcessor::reconcile_bookthrough_queue(),
	 * which already runs on every request independent of whether an admin
	 * happens to have this screen open. See that method for the recovery
	 * logic; this handler no longer has any path to it.
	 */
	public function ajax_refresh_status_panel() {
		if ( ! is_user_logged_in() || ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$nonce    = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( $order_id <= 0 || ! wp_verify_nonce( $nonce, 'bros_octopus_free_status_panel_' . $order_id ) ) {
			wp_send_json_error( array( 'message' => 'invalid_request' ), 400 );
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => 'not_found' ), 404 );
		}

		$panel = $this->render_status_panel_body( $order );
		wp_send_json_success(
			array(
				'html'     => $panel['html'],
				'terminal' => ! empty( $panel['terminal'] ),
			)
		);
	}
}
