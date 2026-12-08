<?php

namespace Bros\OctopusWooFree\Domain\Status;

use Bros\OctopusWooFree\Domain\Invoice\PaidOrderProcessor;
use Bros\OctopusWooFree\Support\SupportCode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Single, read-only source for a WooCommerce order's summarised Octopus
 * status.
 *
 * This does NOT replace or redefine the underlying state machine.
 * `_bros_octopus_free_status`, `_bros_octopus_free_bookthrough_status`, the DMS
 * status, the Octopus send status, the B2C e-mail status, the credit-note
 * status, and the book-through queue/blocker records are all still owned
 * and written exactly as before, by PaidOrderProcessor and BookThroughQueue.
 * This class only READS those already-stored values and combines them into
 * one precedence decision, so that decision exists in exactly one place
 * instead of being re-derived by every consumer. It replaces the logic that
 * used to live in OrderStatusBox::primary_status_bucket() and
 * OrderStatusBox::is_post_bookthrough_delivery_terminal() -- moved here
 * verbatim, not redesigned -- plus the four already-existing, already
 * read-only eligibility/blocker accessors on PaidOrderProcessor
 * (bookthrough_blocker_for_route(), bookthrough_recovery_eligibility(),
 * b2c_delivery_skip_eligibility(), b2c_delivery_blocker_for_order(),
 * octopus_send_retry_eligibility()), which were already the single
 * authoritative source for those decisions and are unchanged here.
 *
 * Guarantee: project() never writes order meta, never calls Octopus, never
 * schedules an Action Scheduler action, never mutates the book-through
 * queue, and never starts a recovery action. It is a pure function of the
 * order's already-stored meta (plus BookThroughQueue's already-stored
 * queue/blocker records, read only through PaidOrderProcessor's own
 * read-only accessors): the same stored order state always produces the
 * same result.
 */
final class OrderStatusProjector {
	/** @var PaidOrderProcessor */
	private $processor;

	public function __construct( PaidOrderProcessor $processor ) {
		$this->processor = $processor;
	}

	/**
	 * @return array{
	 *   severity: string,
	 *   primary_status: array{key:string,label:string,color:string,background:string,terminal:bool},
	 *   is_terminal: bool,
	 *   accounting_status: string,
	 *   dms_status: string,
	 *   delivery_status: array{octopus_send:string,b2c_email:string,in_flight:bool},
	 *   credit_status: array{status:string,journal:string,document_nr:int,bookthrough:string,dms:string},
	 *   blocker: array{bookthrough:array,b2c_delivery:array},
	 *   allowed_recovery_actions: array{bookthrough_recovery:array,b2c_delivery_skip:array,octopus_send_retry:array}
	 * }
	 */
	public function project( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return $this->empty_projection();
		}

		$status  = strtoupper( (string) $order->get_meta( '_bros_octopus_free_status', true ) );
		$code    = (string) $order->get_meta( '_bros_octopus_free_support_code', true );
		$booked  = strtoupper( (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true ) );
		$octopus_send_status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_octopus_send_status', true ) );
		$b2c_email_status    = strtoupper( (string) $order->get_meta( '_bros_octopus_free_b2c_email_status', true ) );
		$dms_status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_dms_attachment_status', true ) );

		// Verbatim port of the override that used to live inline in
		// OrderStatusBox::render_status_panel_body() immediately before its
		// primary_status_bucket() call.
		$primary_status = ( 'ACTION_REQUIRED' === $status && SupportCode::BOOKTHROUGH_UNCERTAIN === $code )
			? array( 'key' => 'actie_zelf_oplossen', 'label' => __( 'Factuur controleren in Octopus', 'bros-webshop-connector-for-octopus' ), 'color' => '#8a6100', 'background' => '#fff8e5', 'terminal' => true )
			: $this->bucket( $status, $booked, $octopus_send_status, $b2c_email_status );

		$dossier_id  = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		$bookyear_id = absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
		$journal     = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) );
		$bookthrough_blocker = ( $dossier_id > 0 && $bookyear_id > 0 && '' !== $journal )
			? $this->processor->bookthrough_blocker_for_route( $dossier_id, $bookyear_id, $journal )
			: array();

		return array(
			'severity'          => $this->severity_for_bucket_key( isset( $primary_status['key'] ) ? $primary_status['key'] : '' ),
			'primary_status'    => $primary_status,
			'is_terminal'       => ! empty( $primary_status['terminal'] ),
			'accounting_status' => $booked,
			'dms_status'        => $dms_status,
			'delivery_status'   => array(
				'octopus_send' => $octopus_send_status,
				'b2c_email'    => $b2c_email_status,
				'in_flight'    => ! $this->delivery_terminal( $octopus_send_status, $b2c_email_status ),
			),
			'credit_status'     => array(
				'status'      => strtoupper( (string) $order->get_meta( '_bros_octopus_free_credit_note_status', true ) ),
				'journal'     => strtoupper( (string) $order->get_meta( '_bros_octopus_free_credit_note_journal', true ) ),
				'document_nr' => absint( $order->get_meta( '_bros_octopus_free_credit_note_document_nr', true ) ),
				'bookthrough' => strtoupper( (string) $order->get_meta( '_bros_octopus_free_credit_note_bookthrough_status', true ) ),
				'dms'         => strtoupper( (string) $order->get_meta( '_bros_octopus_free_credit_note_dms_status', true ) ),
			),
			'blocker' => array(
				'bookthrough'  => $bookthrough_blocker,
				'b2c_delivery' => $this->processor->b2c_delivery_blocker_for_order( $order ),
			),
			'allowed_recovery_actions' => array(
				'bookthrough_recovery' => $this->processor->bookthrough_recovery_eligibility( $order ),
				'b2c_delivery_skip'    => $this->processor->b2c_delivery_skip_eligibility( $order ),
				'octopus_send_retry'   => $this->processor->octopus_send_retry_eligibility( $order ),
			),
		);
	}

	private function empty_projection() {
		return array(
			'severity'                 => 'waiting',
			'primary_status'           => array( 'key' => 'wacht_op_verwerking', 'label' => __( 'Wacht op verwerking', 'bros-webshop-connector-for-octopus' ), 'color' => '#8a6100', 'background' => '#fcf9e8', 'terminal' => false ),
			'is_terminal'              => false,
			'accounting_status'        => '',
			'dms_status'               => '',
			'delivery_status'          => array( 'octopus_send' => '', 'b2c_email' => '', 'in_flight' => false ),
			'credit_status'            => array( 'status' => '', 'journal' => '', 'document_nr' => 0, 'bookthrough' => '', 'dms' => '' ),
			'blocker'                  => array( 'bookthrough' => array(), 'b2c_delivery' => array() ),
			'allowed_recovery_actions' => array(
				'bookthrough_recovery' => array( 'eligible' => false, 'reason' => 'invalid_order' ),
				'b2c_delivery_skip'    => array( 'eligible' => false, 'reason' => 'invalid_order' ),
				'octopus_send_retry'   => array( 'eligible' => false, 'reason' => 'invalid_order' ),
			),
		);
	}

	/**
	 * New, additive-only classification on top of the ported bucket keys
	 * below -- OrderStatusBox never consumed a "severity" concept before, so
	 * this cannot regress any existing display; it exists so a caller that
	 * only needs a coarse status (not the full bucket/label/color) has one.
	 */
	private function severity_for_bucket_key( $key ) {
		switch ( $key ) {
			case 'fout':
				return 'error';
			case 'actie_nodig':
			case 'actie_zelf_oplossen':
				return 'action_required';
			case 'doorgeboekt':
				return 'ok';
			case 'handmatig_onbevestigd':
				return 'manual_unverified';
			case 'wacht_op_batch':
			case 'wacht_op_verwerking':
			default:
				return 'waiting';
		}
	}

	/**
	 * Verbatim port of OrderStatusBox::primary_status_bucket() (1.0.11-test
	 * through 1.0.47-test). Reads only the four values already passed in by
	 * project() above (themselves already-stored order meta, set elsewhere,
	 * untouched by this method) and maps them onto the 5 headline states
	 * requested for the test phase.
	 *
	 * Covers every `_bros_octopus_free_status` literal set anywhere in
	 * PaidOrderProcessor/OrderEventSource, plus the bookthrough-status codes,
	 * so a blocked/failed order can never be shown as "Wacht op verwerking"
	 * or "Doorgeboekt". "Doorgeboekt" additionally requires the post-
	 * bookthrough delivery flow (Octopus send / B2C PDF e-mail) to itself be
	 * in a final state before the panel is treated as terminal - see
	 * delivery_terminal() below.
	 */
	private function bucket( $status, $booked, $octopus_send_status = '', $b2c_email_status = '' ) {
		$status = strtoupper( (string) $status );
		$booked = strtoupper( (string) $booked );
		$octopus_send_status = strtoupper( (string) $octopus_send_status );
		$b2c_email_status    = strtoupper( (string) $b2c_email_status );

		// Hard, definitive failures: nothing will change here automatically.
		$fout_status = array( 'FAILED', 'DELIVERY_FAILED' );
		if ( in_array( $status, $fout_status, true ) || 'NIET DOORGEBOEKT' === $booked ) {
			return array( 'key' => 'fout', 'label' => __( 'Fout', 'bros-webshop-connector-for-octopus' ), 'color' => '#8a1f1f', 'background' => '#fcf0f1', 'terminal' => true );
		}

		// Blocked / needs an explicit admin decision: also nothing will change
		// here automatically, but this is not necessarily a hard failure.
		$actie_nodig_status = array(
			'ACTION_REQUIRED',
			'AUTH_REQUIRED',
			'BLOCKED',
			'BOOKTHROUGH_BLOCKED',
			'DELIVERY_BLOCKED',
			'INVOICE_CREATED_PDF_FAILED',
			'INVOICE_CREATED_PDF_STORE_FAILED',
			'QUEUE_UNAVAILABLE',
			'WAITING_CONFIGURATION',
			'CREDIT_NOTE_REQUIRED',
			'CREDIT_NOTE_ACTION_REQUIRED',
			'CREDIT_NOTE_AUTH_REQUIRED',
		);
		if ( in_array( $status, $actie_nodig_status, true ) || 'SCHEDULING REQUIRED' === $booked || 'BLOKKEERD BEDRAG' === $booked ) {
			return array( 'key' => 'actie_nodig', 'label' => __( 'Actie nodig', 'bros-webshop-connector-for-octopus' ), 'color' => '#8a1f1f', 'background' => '#fcf0f1', 'terminal' => true );
		}

		/*
		 * 1.0.11-test: a refund/credit-note lifecycle takes precedence over the
		 * already booked original invoice. Previously `_bros_octopus_free_status`
		 * could be CREDIT_NOTE_QUEUED/WAITING_BATCH while `$booked` was still
		 * DOORGEBOEKT for the original invoice. That incorrectly made the panel
		 * terminal, stopped AJAX polling and showed a misleading green banner.
		 */
		if ( 'CREDIT_NOTE_MANUAL_BOOKTHROUGH_REQUIRED' === $status ) {
			return array( 'key' => 'actie_zelf_oplossen', 'label' => __( 'Creditnota controleren in Octopus', 'bros-webshop-connector-for-octopus' ), 'color' => '#8a6100', 'background' => '#fff8e5', 'terminal' => true );
		}

		if ( 'CREDIT_NOTE_WAITING_BATCH' === $status ) {
			return array( 'key' => 'wacht_op_batch', 'label' => __( 'Creditnota klaar - wacht op batch', 'bros-webshop-connector-for-octopus' ), 'color' => '#135e96', 'background' => '#f0f6fc', 'terminal' => false );
		}
		if ( in_array( $status, array( 'CREDIT_NOTE_QUEUED', 'CREDIT_NOTE_CREATED', 'CREDIT_NOTE_RETRY_REQUIRED' ), true ) ) {
			return array( 'key' => 'wacht_op_verwerking', 'label' => __( 'Creditnota wacht op verwerking', 'bros-webshop-connector-for-octopus' ), 'color' => '#8a6100', 'background' => '#fcf9e8', 'terminal' => false );
		}
		if ( 'CREDIT_NOTE_BOOKED' === $status ) {
			return array( 'key' => 'doorgeboekt', 'label' => __( 'Creditnota doorgeboekt', 'bros-webshop-connector-for-octopus' ), 'color' => '#00450c', 'background' => '#edfaef', 'terminal' => true );
		}

		/*
		 * 1.0.58-test: credit-note equivalent of the invoice WAITING_DELIVERY/
		 * PEPPOL_SENT/OCTOPUS_EMAIL_SENT bucket further below (see $done_status
		 * + delivery_terminal()). Added together with the 1.0.56-test/1.0.58-test
		 * automatic credit-note delivery: without these, a sent-but-not-yet-
		 * confirmed credit note fell through to the generic non-terminal
		 * "wacht_op_verwerking" bucket, and a fully delivered one had no bucket
		 * at all (same fallthrough) - so the panel never showed it as done.
		 */
		if ( 'CREDIT_NOTE_WAITING_DELIVERY' === $status ) {
			return array( 'key' => 'wacht_op_verwerking', 'label' => __( 'Creditnota wacht op leveringsbevestiging', 'bros-webshop-connector-for-octopus' ), 'color' => '#8a6100', 'background' => '#fcf9e8', 'terminal' => false );
		}
		if ( in_array( $status, array( 'CREDIT_NOTE_PEPPOL_SENT', 'CREDIT_NOTE_EMAIL_SENT' ), true ) ) {
			return array( 'key' => 'doorgeboekt', 'label' => __( 'Creditnota verzonden', 'bros-webshop-connector-for-octopus' ), 'color' => '#00450c', 'background' => '#edfaef', 'terminal' => true );
		}

		/*
		 * 1.0.50-test (root cause: WooCommerce order #210 / Octopus V5/11): a
		 * manual F12 recovery confirmation (recover_bookthrough_queue_entry() /
		 * recover_credit_bookthrough_queue_entry()) that Octopus's own
		 * GET /buysellbookings found+matched is a technical indication, never
		 * proof of a real booking (that endpoint's schema has no posted-status
		 * field). It must never be shown identically to a real, book_through()
		 * -confirmed "Doorgeboekt" -- hence its own, deliberately non-terminal,
		 * amber bucket, distinct from both "actie nodig" (nothing is broken)
		 * and "doorgeboekt" (nothing is proven).
		 */
		if ( 'CREDIT_NOTE_MANUAL_CONFIRMED_UNVERIFIED' === $status ) {
			return array( 'key' => 'handmatig_onbevestigd', 'label' => __( 'Creditnota: handmatig uitgevoerd - niet technisch geverifieerd', 'bros-webshop-connector-for-octopus' ), 'color' => '#8a6100', 'background' => '#fff8e5', 'terminal' => false );
		}
		if ( 'MANUAL_CONFIRMED_UNVERIFIED' === $status || 'MANUAL_CONFIRMED_UNVERIFIED' === $booked ) {
			return array( 'key' => 'handmatig_onbevestigd', 'label' => __( 'Handmatig uitgevoerd - niet technisch geverifieerd', 'bros-webshop-connector-for-octopus' ), 'color' => '#8a6100', 'background' => '#fff8e5', 'terminal' => false );
		}

		if ( 'WAITING_BOOKTHROUGH_BATCH' === $status || 'WACHT OP BATCH' === $booked ) {
			return array( 'key' => 'wacht_op_batch', 'label' => __( 'Factuur klaar - wacht op batch', 'bros-webshop-connector-for-octopus' ), 'color' => '#135e96', 'background' => '#f0f6fc', 'terminal' => false );
		}

		// Bookthrough itself succeeded. It is terminal only once any active
		// delivery channel has also reached a final state.
		$done_status = array( 'BOOKED', 'B2C_PDF_SENT', 'OCTOPUS_EMAIL_SENT', 'PEPPOL_SENT', 'WAITING_DELIVERY' );
		if ( in_array( $status, $done_status, true ) || 'DOORGEBOEKT' === $booked ) {
			$terminal = $this->delivery_terminal( $octopus_send_status, $b2c_email_status );
			return array( 'key' => 'doorgeboekt', 'label' => __( 'Doorgeboekt', 'bros-webshop-connector-for-octopus' ), 'color' => '#00450c', 'background' => '#edfaef', 'terminal' => $terminal );
		}

		// Everything still genuinely in progress: QUEUED, CREATE_PENDING,
		// INVOICE_CREATED, PDF_READY, RETRY_REQUIRED, WAITING_PAYMENT,
		// WAITING_DELIVERY_SEQUENCE, CREDIT_NOTE_QUEUED, CREDIT_NOTE_CREATED,
		// CREDIT_NOTE_RETRY_REQUIRED, or empty (not yet processed) all land
		// here by falling through - none of them is a blocked/failed/done
		// code, so none of them can be misreported as such.
		return array( 'key' => 'wacht_op_verwerking', 'label' => __( 'Wacht op verwerking', 'bros-webshop-connector-for-octopus' ), 'color' => '#8a6100', 'background' => '#fcf9e8', 'terminal' => false );
	}

	/**
	 * Verbatim port of OrderStatusBox::is_post_bookthrough_delivery_terminal().
	 * True once neither the Octopus-send pipeline nor the local B2C/B2B PDF
	 * e-mail pipeline is still in flight. Both meta values already exist and
	 * are already displayed elsewhere in the status panel (see
	 * PaidOrderProcessor::maybe_send_via_octopus() / maybe_send_b2c_pdf()) -
	 * this only reads them, never sets them.
	 */
	private function delivery_terminal( $octopus_send_status, $b2c_email_status ) {
		$send_in_flight = in_array(
			$octopus_send_status,
			array( 'WAITING_BOOKTHROUGH', 'SENDING', 'REQUESTED', 'READY_RETRY', 'REQUEST_UNCERTAIN', 'WAITING_DELIVERY' ),
			true
		);
		$email_in_flight = in_array(
			$b2c_email_status,
			array( 'WAITING_BOOKTHROUGH', 'WAITING_PDF', 'WAITING_SEQUENCE', 'SENDING' ),
			true
		);
		return ! $send_in_flight && ! $email_in_flight;
	}
}
