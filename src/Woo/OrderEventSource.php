<?php

namespace Bros\OctopusWooFree\Woo;

use Bros\OctopusWooFree\Domain\Invoice\PaidOrderProcessor;
use Bros\OctopusWooFree\Domain\Runtime\RuntimeGate;
use Bros\OctopusWooFree\Logging\Logger;
use Bros\OctopusWooFree\Support\SupportCode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce event source for controlled paid-order processing.
 *
 * V0.4.9 no longer relies on one single WooCommerce payment hook. Mollie and
 * other gateways can reach the paid state through slightly different event
 * sequences, so payment_complete, processing and completed all feed the same
 * idempotent queue. The PaidOrderProcessor + Octopus duplicate guard remain
 * the final safety boundary: several WooCommerce signals may never create
 * several Octopus invoices for the same order.
 */
final class OrderEventSource {
	/**
	 * 1.0.46-test: recover_missed_paid_orders() used to run on admin_init,
	 * meaning simply opening wp-admin (by any logged-in user, and also on
	 * every admin-ajax.php request) could trigger it. It now runs exclusively
	 * from this dedicated, request-independent Action Scheduler recurring
	 * action, so it no longer depends on wp-admin, admin-ajax, status
	 * polling, or any user being logged in at all.
	 */
	const RECOVERY_HOOK  = 'bros_octopus_free_recover_missed_paid_orders';
	const RECOVERY_GROUP = 'bros-octopus-free';
	// 1.0.0: restored to 3600 (hourly) for the public release, matching
	// BookThroughQueue::AUTO_DELAY_SECONDS (was a 300s test cadence).
	const RECOVERY_INTERVAL_SECONDS = 3600;

	/** @var PaidOrderProcessor */
	private $processor;

	/** @var RuntimeGate */
	private $gate;

	/** @var Logger */
	private $logger;

	public function __construct( PaidOrderProcessor $processor, RuntimeGate $gate, Logger $logger ) {
		$this->processor = $processor;
		$this->gate      = $gate;
		$this->logger    = $logger;
	}

	public function register() {
		add_action( 'woocommerce_payment_complete', array( $this, 'on_payment_complete' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'on_paid_status' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_paid_status' ), 20, 1 );
		add_action( 'bros_octopus_free_process_paid_order', array( $this, 'process_scheduled' ), 10, 1 );
		add_action( 'bros_octopus_free_process_refund', array( $this, 'process_scheduled_refund' ), 10, 2 );
		// 1.0.58-test: dedicated, credit-note-delivery-poll-only hook. Never
		// shared with bros_octopus_free_process_refund above - see
		// PaidOrderProcessor::CREDIT_DELIVERY_POLL_HOOK for why.
		add_action( PaidOrderProcessor::CREDIT_DELIVERY_POLL_HOOK, array( $this, 'process_credit_delivery_poll_scheduled' ), 10, 2 );
		add_filter( 'woocommerce_order_actions', array( $this, 'add_order_action' ) );
		add_action( 'woocommerce_order_action_bros_octopus_free_retry_test', array( $this, 'manual_retry' ) );
		add_action( 'woocommerce_order_action_bros_octopus_free_dms_backfill_test', array( $this, 'manual_dms_backfill' ) );
		add_action( 'woocommerce_order_action_bros_octopus_free_credit_retry_test', array( $this, 'manual_credit_retry' ) );
		add_action( 'woocommerce_order_refunded', array( $this, 'on_order_refunded' ), 10, 2 );
		add_action( self::RECOVERY_HOOK, array( $this, 'recover_missed_paid_orders' ), 10 );
	}

	/**
	 * 1.0.46-test: idempotent registration of the recurring recovery action,
	 * mirroring the existing did_action('action_scheduler_init')/fallback
	 * pattern already used for PaidOrderProcessor::reconcile_bookthrough_queue()
	 * in Plugin::boot(). as_schedule_recurring_action()'s own $unique=true
	 * flag is Action Scheduler's atomic, store-level guarantee that a second
	 * call (a concurrent request, a plugin update, re-activation) can never
	 * create a second recurring action for this exact hook/args/group; the
	 * as_has_scheduled_action() pre-check below is the same defense-in-depth
	 * pattern used throughout this codebase before every as_schedule_*() call.
	 */
	public function ensure_missed_order_recovery_scheduled() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( as_has_scheduled_action( self::RECOVERY_HOOK, array(), self::RECOVERY_GROUP ) ) {
			return;
		}
		as_schedule_recurring_action(
			time() + self::RECOVERY_INTERVAL_SECONDS,
			self::RECOVERY_INTERVAL_SECONDS,
			self::RECOVERY_HOOK,
			array(),
			self::RECOVERY_GROUP,
			true
		);
	}

	public function on_payment_complete( $order_id ) {
		$this->queue_if_paid( absint( $order_id ), 'payment_complete' );
	}

	public function on_paid_status( $order_id ) {
		$filter = function_exists( 'current_filter' ) ? (string) current_filter() : 'paid_status';
		$reason = 'woocommerce_order_status_completed' === $filter ? 'status_completed' : 'status_processing';
		$this->queue_if_paid( absint( $order_id ), $reason );
	}

	public function process_scheduled( $order_id ) {
		$this->processor->process( absint( $order_id ) );
	}

	public function process_scheduled_refund( $order_id, $refund_id ) {
		$this->processor->process_refund( absint( $order_id ), absint( $refund_id ) );
	}

	/**
	 * 1.0.58-test: sole callback for PaidOrderProcessor::CREDIT_DELIVERY_POLL_HOOK.
	 * Deliberately calls process_credit_delivery_poll() and nothing else -
	 * never process_refund(), so this dedicated hook can never re-create,
	 * re-book or re-send a credit note.
	 */
	public function process_credit_delivery_poll_scheduled( $order_id, $refund_id ) {
		$this->processor->process_credit_delivery_poll( absint( $order_id ), absint( $refund_id ) );
	}

	public function add_order_action( $actions ) {
		// Keep recovery available for orders that already entered the connector
		// flow, even if the runtime toggle was temporarily disabled. The processor
		// itself remains the final safety gate.
		$actions['bros_octopus_free_retry_test'] = __( 'B.R.O.S. Webshop Connector test opnieuw verwerken', 'bros-webshop-connector-for-octopus' );
		$actions['bros_octopus_free_dms_backfill_test'] = __( 'Octopus DMS-bijlage achteraf koppelen', 'bros-webshop-connector-for-octopus' );
		$actions['bros_octopus_free_credit_retry_test'] = __( 'Octopus creditnota/refund opnieuw verwerken', 'bros-webshop-connector-for-octopus' );
		return $actions;
	}



	public function manual_retry( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return;
		}

		// A manual administrator recovery runs immediately while the freshly
		// opened Octopus dossier session is still available.
		$order->delete_meta_data( '_bros_octopus_free_api_error_code' );
		$order->delete_meta_data( '_bros_octopus_free_api_error_message' );
		// Do not overwrite durable connector status before processing; this keeps
		// invoice/PDF/booking state visible during duplicate-safe recovery.
		$order->update_meta_data( '_bros_octopus_free_manual_retry_at', current_time( 'mysql', true ) );
		$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Handmatige herverwerking is gestart met de actuele Octopus-sessie. De duplicate guard controleert eerst of deze order al een Octopus-factuur heeft.', 'bros-webshop-connector-for-octopus' ) );
		$order->save();
		$order->add_order_note( __( 'B.R.O.S. Webshop Connector: handmatige herverwerking direct gestart. Dezelfde idempotente en duplicate-veilige verwerkingsroute wordt gebruikt.', 'bros-webshop-connector-for-octopus' ) );

		$this->logger->info( 'Manual WooCommerce order recovery started synchronously.', array( 'order_id' => absint( $order->get_id() ) ) );
		$this->processor->process( $order );
	}


	/**
	 * Explicit v0.5.30 backfill for an already-booked legacy invoice.
	 *
	 * New invoices MUST use attachUbl=true during book-through and therefore
	 * never come through this path. This action exists only when an older booking
	 * lacks a DMS document and an administrator deliberately requests recovery.
	 */
	public function manual_dms_backfill( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return;
		}

		$booked     = strtoupper( (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true ) );
		$dms_status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_dms_attachment_status', true ) );
		$dms_mode   = strtoupper( (string) $order->get_meta( '_bros_octopus_free_dms_attachment_mode', true ) );

		if ( 'DOORGEBOEKT' !== $booked ) {
			$order->update_meta_data( '_bros_octopus_free_last_message', __( 'DMS-backfill niet gestart: deze factuur is nog niet aantoonbaar doorgeboekt in Octopus.', 'bros-webshop-connector-for-octopus' ) );
			$order->save();
			$order->add_order_note( __( 'B.R.O.S. Webshop Connector: DMS-backfill geweigerd omdat de factuur nog niet als DOORGEBOEKT geregistreerd staat.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		if ( 'OCTOPUS_NATIVE_ATTACH_UBL' === $dms_mode || 'NATIVE GEKOPPELD' === $dms_status || 'GEKOPPELD' === $dms_status ) {
			$order->update_meta_data( '_bros_octopus_free_last_message', __( 'DMS-backfill niet uitgevoerd: deze order staat al als gekoppeld geregistreerd. Er wordt geen tweede document toegevoegd.', 'bros-webshop-connector-for-octopus' ) );
			$order->save();
			$order->add_order_note( __( 'B.R.O.S. Webshop Connector: DMS-backfill overgeslagen door de duplicate guard; de order heeft al een bevestigde/native DMS-status.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		if ( 'ONZEKER' === $dms_status || 'NATIVE ONZEKER' === $dms_status || 'BEZIG' === $dms_status || 'NATIVE BEZIG' === $dms_status ) {
			$order->update_meta_data( '_bros_octopus_free_last_message', __( 'DMS-backfill niet uitgevoerd: een eerdere DMS-aanvraag is onzeker. Controleer eerst handmatig in Octopus om een dubbele bijlage te voorkomen.', 'bros-webshop-connector-for-octopus' ) );
			$order->save();
			$order->add_order_note( __( 'B.R.O.S. Webshop Connector: DMS-backfill geblokkeerd omdat de bestaande DMS-status onzeker is. Eerst Document Viewer controleren.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$order->update_meta_data( '_bros_octopus_free_dms_backfill_requested', 'yes' );
		$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Expliciete DMS-backfill gestart voor een bestaande doorgeboekte factuur. Alleen de ontbrekende PDF-koppeling mag worden uitgevoerd.', 'bros-webshop-connector-for-octopus' ) );
		$order->save();
		$order->add_order_note( __( 'B.R.O.S. Webshop Connector: expliciete DMS-backfill gestart. Nieuwe factuurcreatie en opnieuw doorboeken blijven door de bestaande guards geblokkeerd.', 'bros-webshop-connector-for-octopus' ) );
		$this->logger->info( 'Explicit legacy DMS backfill requested.', array( 'order_id' => absint( $order->get_id() ) ) );
		$this->processor->process( $order );
	}

	public function on_order_refunded( $order_id, $refund_id ) {
		$order  = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : false;
		$refund = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $refund_id ) ) : false;
		if ( ! $order || ! $refund || ! is_a( $refund, 'WC_Order_Refund' ) ) {
			return;
		}

		$amount = abs( (float) $refund->get_amount() );
		$reason = method_exists( $refund, 'get_reason' ) ? sanitize_text_field( (string) $refund->get_reason() ) : '';
		$payment_state = method_exists( $refund, 'get_refunded_payment' ) && $refund->get_refunded_payment()
			? 'GATEWAY_API_CONFIRMED'
			: 'MANUAL_PAYMENT_REQUIRED';

		$order->update_meta_data( '_bros_octopus_free_status', 'CREDIT_NOTE_QUEUED' );
		$order->update_meta_data( '_bros_octopus_free_last_refund_id', absint( $refund_id ) );
		$order->update_meta_data( '_bros_octopus_free_refund_amount', round( $amount, 2 ) );
		$order->update_meta_data( '_bros_octopus_free_refund_reason', $reason );
		$order->update_meta_data( '_bros_octopus_free_refund_payment_status', $payment_state );
		$order->update_meta_data( '_bros_octopus_free_refund_detected_at', current_time( 'mysql', true ) );
		$order->update_meta_data( '_bros_octopus_free_last_message', __( 'WooCommerce-terugbetaling gedetecteerd en gebufferd voor duplicate-veilige Octopus-creditnotaverwerking. De oorspronkelijke factuur wordt niet gewijzigd.', 'bros-webshop-connector-for-octopus' ) );
		$order->save();

		$refund->update_meta_data( '_bros_octopus_free_credit_status', 'QUEUED' );
		$refund->update_meta_data( '_bros_octopus_free_credit_payment_status', $payment_state );
		$refund->save();
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$order->add_order_note( sprintf( __( 'B.R.O.S. Octopus: WooCommerce-refund #%1$d (%2$s) ontvangen. De connector maakt hiervoor maximaal één nieuwe Octopus-creditnota; de oorspronkelijke verkoopfactuur blijft onaangeroerd.', 'bros-webshop-connector-for-octopus' ), absint( $refund_id ), wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ) ) );

		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			$order->update_meta_data( '_bros_octopus_free_status', 'CREDIT_NOTE_ACTION_REQUIRED' );
			$order->update_meta_data( '_bros_octopus_free_support_code', SupportCode::TEST_RUNTIME_BLOCKED );
			$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Action Scheduler is niet beschikbaar. De refund is geregistreerd, maar de Octopus-creditnota kon niet automatisch worden ingepland.', 'bros-webshop-connector-for-octopus' ) );
			$order->save();
			return;
		}

		$args  = array( absint( $order_id ), absint( $refund_id ) );
		$group = 'bros-octopus-free';
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( 'bros_octopus_free_process_refund', $args, $group ) ) {
			return;
		}
		$action_id = as_enqueue_async_action( 'bros_octopus_free_process_refund', $args, $group );
		$this->logger->info( 'WooCommerce refund queued for Octopus credit-note processing.', array( 'order_id' => absint( $order_id ), 'refund_id' => absint( $refund_id ), 'action_id' => absint( $action_id ), 'amount' => round( $amount, 2 ), 'payment_state' => $payment_state ) );
	}

	public function manual_credit_retry( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_refunds' ) ) {
			return;
		}
		$refunds = $order->get_refunds();
		if ( ! is_array( $refunds ) || empty( $refunds ) ) {
			$order->add_order_note( __( 'B.R.O.S. Webshop Connector: geen WooCommerce-refund gevonden om als creditnota te verwerken.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}
		$processed = 0;
		foreach ( $refunds as $refund ) {
			if ( ! is_object( $refund ) || ! is_a( $refund, 'WC_Order_Refund' ) ) {
				continue;
			}
			$refund->delete_meta_data( '_bros_octopus_free_credit_retry_scheduled_at' );
			$refund->save();
			$this->processor->process_refund( $order, $refund );
			$processed++;
		}
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$order->add_order_note( sprintf( __( 'B.R.O.S. Webshop Connector: %d WooCommerce-refund(s) handmatig door de duplicate-veilige creditnotaroute gestuurd.', 'bros-webshop-connector-for-octopus' ), $processed ) );
	}

	/**
	 * Accept a WooCommerce paid signal only after WooCommerce itself says the
	 * order is paid. This deliberately avoids calling Mollie or another gateway
	 * directly: WooCommerce remains the payment source of truth.
	 */
	private function queue_if_paid( $order_id, $reason ) {
		if ( $order_id <= 0 ) {
			return;
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order || ! method_exists( $order, 'is_paid' ) || ! $order->is_paid() ) {
			$this->logger->info(
				'WooCommerce paid signal ignored because order is not marked paid.',
				array( 'order_id' => $order_id, 'reason' => sanitize_key( $reason ) )
			);
			return;
		}

		// Never lose a paid WooCommerce event during a dossier switch. Crucially,
		// only CONFIRM the target dossier when the runtime is fully ready. v0.5.32
		// bound the merely selected dossier even while configuration was transient;
		// that could permanently pin a paid order to the dossier being left.
		$runtime_ready   = $this->gate->can_process();
		$target_dossier  = absint( $order->get_meta( '_bros_octopus_free_target_dossier_id', true ) );
		$binding_state   = sanitize_key( (string) $order->get_meta( '_bros_octopus_free_target_binding_state', true ) );
		$selected_dossier = absint( $this->gate->selected_dossier_id() );
		if ( $target_dossier <= 0 && 'confirmed' !== $binding_state ) {
			if ( $runtime_ready && $selected_dossier > 0 ) {
				$order->update_meta_data( '_bros_octopus_free_target_dossier_id', $selected_dossier );
				$order->update_meta_data( '_bros_octopus_free_target_binding_state', 'confirmed' );
				$order->update_meta_data( '_bros_octopus_free_target_binding_ready', 'yes' );
				$order->update_meta_data( '_bros_octopus_free_target_binding_version', defined( 'BROS_OCTOPUS_FREE_VERSION' ) ? BROS_OCTOPUS_FREE_VERSION : '0.5.34' );
				$order->update_meta_data( '_bros_octopus_free_target_confirmed_at', current_time( 'mysql', true ) );
			} else {
				$order->update_meta_data( '_bros_octopus_free_target_binding_state', 'pending' );
				$order->delete_meta_data( '_bros_octopus_free_target_binding_ready' );
				if ( $selected_dossier > 0 ) {
					$order->update_meta_data( '_bros_octopus_free_provisional_dossier_id', $selected_dossier );
				}
			}
		}

		if ( ! $runtime_ready ) {
			$order->update_meta_data( '_bros_octopus_free_status', 'WAITING_CONFIGURATION' );
			$order->update_meta_data( '_bros_octopus_free_support_code', SupportCode::TEST_RUNTIME_BLOCKED );
			$order->update_meta_data( '_bros_octopus_free_last_message', __( 'De betaling is veilig geregistreerd. De Octopus-connector is tijdelijk niet volledig klaar (bijvoorbeeld tijdens een dossierwissel). Deze order wordt automatisch hervat zodra de bedoelde administratie weer klaarstaat.', 'bros-webshop-connector-for-octopus' ) );
			$order->save();
		}

		// If the complete Octopus pipeline already finished, later WooCommerce
		// status signals do not need to enqueue another recovery job.
		$current_status = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_status', true ) ) );
		$document_nr    = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		// 1.0.50-test: MANUAL_CONFIRMED_UNVERIFIED (see PaidOrderProcessor::
		// recover_bookthrough_queue_entry()) also means an invoice identity
		// already exists for this order - a repeat paid signal must not
		// re-enqueue it either, exactly like the already-booked statuses below.
		if ( $document_nr > 0 && in_array( $current_status, array( 'BOOKED', 'B2C_PDF_SENT', 'PEPPOL_SENT', 'OCTOPUS_EMAIL_SENT', 'PDF_READY', 'MANUAL_CONFIRMED_UNVERIFIED' ), true ) ) {
			$this->logger->info(
				'Paid WooCommerce signal ignored because Octopus pipeline already completed.',
				array( 'order_id' => $order_id, 'reason' => sanitize_key( $reason ), 'status' => $current_status )
			);
			return;
		}

		$this->enqueue( $order, $reason );
	}


	/**
	 * Recover recent paid orders that were received while the connector was
	 * temporarily between dossier/configuration states. The scan is deliberately
	 * small and throttled; normal paid-order events remain the primary trigger.
	 *
	 * 1.0.46-test: runs exclusively from the RECOVERY_HOOK recurring Action
	 * Scheduler action registered in ensure_missed_order_recovery_scheduled()
	 * -- no longer from admin_init. Opening wp-admin, polling an order screen,
	 * or being logged in has no bearing on whether or when this runs; the
	 * query, gate check, throttle and recovery logic below are unchanged.
	 */
	public function recover_missed_paid_orders() {
		if ( ! $this->gate->can_process() || ! function_exists( 'wc_get_orders' ) ) {
			return;
		}

		$lock_key = 'bros_octopus_free_paid_recovery_scan';
		if ( function_exists( 'get_transient' ) && get_transient( $lock_key ) ) {
			return;
		}
		if ( function_exists( 'set_transient' ) ) {
			set_transient( $lock_key, 1, 30 );
		}

		$statuses = function_exists( 'wc_get_order_statuses' ) ? array_keys( wc_get_order_statuses() ) : array();
		$args = array(
			'limit'   => 100,
			'orderby' => 'date',
			'order'   => 'DESC',
			'return'  => 'objects',
		);
		if ( ! empty( $statuses ) ) {
			$args['status'] = $statuses;
		}

		$selected_dossier = absint( $this->gate->selected_dossier_id() );
		foreach ( wc_get_orders( $args ) as $order ) {
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) || ! method_exists( $order, 'is_paid' ) || ! $order->is_paid() ) {
				continue;
			}
			if ( absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) ) > 0 ) {
				continue;
			}

			$target_dossier = absint( $order->get_meta( '_bros_octopus_free_target_dossier_id', true ) );
			$binding_state  = sanitize_key( (string) $order->get_meta( '_bros_octopus_free_target_binding_state', true ) );
			$binding_ready  = 'yes' === sanitize_key( (string) $order->get_meta( '_bros_octopus_free_target_binding_ready', true ) );
			$status         = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_status', true ) ) );
			$code           = sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_support_code', true ) );
			$recoverable    = '' === $status
				|| in_array( $status, array( 'WAITING_CONFIGURATION', 'QUEUED', 'QUEUE_UNAVAILABLE' ), true )
				|| ( 'BLOCKED' === $status && SupportCode::TEST_RUNTIME_BLOCKED === $code );
			if ( ! $recoverable ) {
				continue;
			}

			// v0.5.34 repairs only legacy v0.5.32/v0.5.33 bindings that were
			// marked confirmed before we recorded proof that the runtime was ready.
			// A binding created by v0.5.34+ carries target_binding_ready=yes and
			// remains immutable across later dossier switches. No Octopus footprint
			// may exist when this one-time repair is applied.
			$has_write_footprint = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) ) > 0
				|| absint( $order->get_meta( '_bros_octopus_free_relation_id', true ) ) > 0;
			$legacy_stale_binding = 'confirmed' === $binding_state
				&& ! $binding_ready
				&& ! $has_write_footprint
				&& 'WAITING_CONFIGURATION' === $status
				&& SupportCode::TEST_RUNTIME_BLOCKED === $code
				&& $target_dossier > 0
				&& $selected_dossier > 0
				&& $target_dossier !== $selected_dossier;

			if ( $legacy_stale_binding ) {
				$old_target = $target_dossier;
				$order->update_meta_data( '_bros_octopus_free_provisional_dossier_id', $old_target );
				$order->update_meta_data( '_bros_octopus_free_target_dossier_id', $selected_dossier );
				$order->update_meta_data( '_bros_octopus_free_target_binding_state', 'confirmed' );
				$order->update_meta_data( '_bros_octopus_free_target_binding_ready', 'yes' );
				$order->update_meta_data( '_bros_octopus_free_target_binding_version', defined( 'BROS_OCTOPUS_FREE_VERSION' ) ? BROS_OCTOPUS_FREE_VERSION : '0.5.34' );
				$order->update_meta_data( '_bros_octopus_free_target_confirmed_at', current_time( 'mysql', true ) );
				$order->delete_meta_data( '_bros_octopus_free_config_retry_count' );
				$order->delete_meta_data( '_bros_octopus_free_config_retry_scheduled_at' );
				$order->save();

				if ( function_exists( 'as_unschedule_all_actions' ) ) {
					as_unschedule_all_actions( 'bros_octopus_free_process_paid_order', array( absint( $order->get_id() ) ), 'bros-octopus-free' );
				}
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				$order->add_order_note( sprintf( __( 'B.R.O.S. Octopus v0.5.34: oude wachtbinding hersteld van administratie %1$d naar de nu volledig actieve administratie %2$d. Er bestond nog geen Octopus-relatie of factuur voor deze order.', 'bros-webshop-connector-for-octopus' ), $old_target, $selected_dossier ) );
				$target_dossier = $selected_dossier;
				$binding_ready  = true;
			}

			if ( 'confirmed' === $binding_state && $target_dossier > 0 && $target_dossier !== $selected_dossier ) {
				continue;
			}

			if ( $target_dossier <= 0 && $selected_dossier > 0 ) {
				$order->update_meta_data( '_bros_octopus_free_target_dossier_id', $selected_dossier );
				$order->update_meta_data( '_bros_octopus_free_target_binding_state', 'confirmed' );
				$order->update_meta_data( '_bros_octopus_free_target_binding_ready', 'yes' );
				$order->update_meta_data( '_bros_octopus_free_target_binding_version', defined( 'BROS_OCTOPUS_FREE_VERSION' ) ? BROS_OCTOPUS_FREE_VERSION : '0.5.34' );
				$order->update_meta_data( '_bros_octopus_free_target_confirmed_at', current_time( 'mysql', true ) );
				$order->save();
			}
			$this->enqueue( $order, 'runtime_recovery' );
		}
	}

	private function enqueue( $order, $reason ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return;
		}

		$order_id = absint( $order->get_id() );
		$args     = array( $order_id );
		$group    = 'bros-octopus-free';

		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			$order->update_meta_data( '_bros_octopus_free_status', 'QUEUE_UNAVAILABLE' );
			$order->update_meta_data( '_bros_octopus_free_support_code', SupportCode::TEST_RUNTIME_BLOCKED );
			$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Action Scheduler is niet beschikbaar. De betaalde WooCommerce-order kon niet automatisch voor Octopus worden ingepland.', 'bros-webshop-connector-for-octopus' ) );
			$order->save();
			$order->add_order_note( __( 'B.R.O.S. Octopus: Action Scheduler is niet beschikbaar. Er is niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		// payment_complete, processing and completed may all fire for one order.
		// Prevent duplicate pending jobs where Action Scheduler can confirm that
		// the same action is already waiting. JournalLock + duplicate guard remain
		// the final protection against race conditions.
		if (
			function_exists( 'as_has_scheduled_action' )
			&& as_has_scheduled_action( 'bros_octopus_free_process_paid_order', $args, $group )
		) {
			if ( '' === (string) $order->get_meta( '_bros_octopus_free_status', true ) ) {
				$order->update_meta_data( '_bros_octopus_free_status', 'QUEUED' );
				$order->update_meta_data( '_bros_octopus_free_queued_at', current_time( 'mysql', true ) );
				$order->save();
			}
			$this->logger->info( 'Duplicate paid signal ignored; Octopus job already queued.', array( 'order_id' => $order_id, 'reason' => sanitize_key( $reason ) ) );
			return;
		}

		$order->delete_meta_data( '_bros_octopus_free_support_code' );
		$order->update_meta_data( '_bros_octopus_free_status', 'QUEUED' );
		$order->update_meta_data( '_bros_octopus_free_queue_reason', sanitize_key( $reason ) );
		$order->update_meta_data( '_bros_octopus_free_queued_at', current_time( 'mysql', true ) );
		$order->update_meta_data(
			'_bros_octopus_free_last_message',
			sprintf(
				/* translators: %s WooCommerce paid signal. */
				__( 'Betaalde WooCommerce-order ontvangen (%s) en gebufferd voor sequentiële, duplicate-veilige Octopus-verwerking.', 'bros-webshop-connector-for-octopus' ),
				sanitize_key( $reason )
			)
		);
		$order->save();

		$action_id = as_enqueue_async_action(
			'bros_octopus_free_process_paid_order',
			$args,
			$group
		);

		$this->logger->info(
			'Paid WooCommerce order buffered for serial controlled Octopus processing.',
			array(
				'order_id'  => $order_id,
				'reason'    => sanitize_key( $reason ),
				'action_id' => absint( $action_id ),
			)
		);
	}
}
