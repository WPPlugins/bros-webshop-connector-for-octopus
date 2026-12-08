<?php

namespace Bros\OctopusWooFree\Domain\Invoice;

use Bros\OctopusWooFree\Config\InstallationState;
use Bros\OctopusWooFree\Config\Settings;
use Bros\OctopusWooFree\Config\ProductMappingStore;
use Bros\OctopusWooFree\Octopus\Product\ProductCatalogStore;
use Bros\OctopusWooFree\Domain\Documents\DocumentNamingPolicy;
use Bros\OctopusWooFree\Domain\Documents\PdfStorage;
use Bros\OctopusWooFree\Domain\Delivery\B2CPdfMailer;
use Bros\OctopusWooFree\Domain\Delivery\DeliverySequenceGuard;
use Bros\OctopusWooFree\Domain\Runtime\RuntimeGate;
use Bros\OctopusWooFree\Domain\Runtime\TestDossierPolicy;
use Bros\OctopusWooFree\Logging\Logger;
use Bros\OctopusWooFree\Octopus\Connection\ConnectionService;
use Bros\OctopusWooFree\Octopus\Invoice\InvoiceService;
use Bros\OctopusWooFree\Octopus\Invoice\DeliveryStateClassifier;
use Bros\OctopusWooFree\Octopus\Relation\RelationService;
use Bros\OctopusWooFree\Octopus\Security\EphemeralTokenStore;
use Bros\OctopusWooFree\Octopus\Security\AuthenticationManager;
use Bros\OctopusWooFree\Persistence\JournalLock;
use Bros\OctopusWooFree\Support\SupportCode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * V0.4.0 NL acceptance-hardening paid-order writer with explicit WooCommerce/Octopus invoice metadata, preflight validation, duplicate guarding and optional official Octopus book-through.
 *
 * Hard safety boundary: RuntimeGate permits writes only to the exact dossier that was selected, fully configured and explicitly armed. OAuth authentication is enabled; WooCommerce-origin refunds can create duplicate-safe Octopus credit notes in the armed test dossier. For EU-B2C the paid WooCommerce order remains the tax source; B.R.O.S. only applies explicitly confirmed Octopus mappings and optional country overrides. Octopus Peppol-first sending is explicit opt-in and status-polled; B2C PDF e-mail remains explicit opt-in.
 */
final class PaidOrderProcessor {
	/**
	 * v1.0.4 round 2: an order-specific, add_option()-based scheduling lock
	 * for the delivery-sequence retry, mirroring the exact same proven
	 * mutual-exclusion pattern already used for the book-through route lock
	 * (see BookThroughQueue::acquire_schedule_lock()/release_schedule_lock()).
	 * add_option() is atomic at the database level because option_name is
	 * unique, which is what actually closes the check-then-schedule race
	 * between two concurrent requests for the same order.
	 */
	const DELIVERY_RETRY_LOCK_PREFIX = 'bros_octopus_free_delivery_retry_lock_';
	const DELIVERY_RETRY_LOCK_TTL    = 60;
	const DELIVERY_RETRY_MAX_WAITS   = 10;

	/**
	 * 1.0.55-test: leading digit of the deterministic 10-digit OGM/VCS base
	 * built by generate_structured_communication(), kept as separate,
	 * non-overlapping numeric namespaces per document type so an invoice and
	 * a credit note can never end up with the same Bank ref., even though a
	 * WooCommerce order ID and a refund ID are not guaranteed to be drawn
	 * from the same unique ID sequence (e.g. under WooCommerce HPOS).
	 */
	const REFERENCE_TYPE_INVOICE     = 1;
	const REFERENCE_TYPE_CREDIT_NOTE = 2;

	/**
	 * 1.0.58-test: dedicated Action Scheduler hook for credit-note delivery
	 * polling only - never shared with bros_octopus_free_process_refund (refund
	 * detection, credit-note creation, duplicate guard, bookthrough, initial
	 * send). Root cause of the 1.0.56-test/1.0.57-test-diag investigation:
	 * schedule_credit_delivery_poll() used to schedule on the SAME shared
	 * hook+args as schedule_refund_retry() and the initial refund-detection
	 * enqueue, so as_has_scheduled_action() could match an unrelated (or the
	 * currently-executing) action on that hook and silently skip scheduling
	 * the actual poll, while the poll-tracking meta was already written as if
	 * it had succeeded. A dedicated hook removes that collision entirely;
	 * see process_credit_delivery_poll() and schedule_credit_delivery_poll().
	 */
	const CREDIT_DELIVERY_POLL_HOOK = 'bros_octopus_free_poll_credit_delivery';

	/** @var InstallationState */ private $state;
	/** @var Settings */ private $settings;
	/** @var RuntimeGate */ private $gate;
	/** @var EphemeralTokenStore */ private $tokens;
	/** @var AuthenticationManager */ private $auth;
	/** @var ConnectionService */ private $connection;
	/** @var RelationService */ private $relations;
	/** @var InvoiceService */ private $invoices;
	/** @var InvoiceLineBuilder */ private $line_builder;
	/** @var RefundLineBuilder */ private $refund_line_builder;
	/** @var BookThroughQueue */ private $bookthrough_queue;
	/** @var ProductMappingStore */ private $product_mappings;
	/** @var ProductCatalogStore */ private $product_catalogs;
	/** @var JournalLock */ private $locks;
	/** @var DocumentNamingPolicy */ private $naming;
	/** @var PdfStorage */ private $pdf_storage;
	/** @var B2CPdfMailer */ private $b2c_mailer;
	/** @var DeliverySequenceGuard */ private $delivery_sequence;
	/** @var Logger */ private $logger;

	public function __construct( InstallationState $state, Settings $settings, RuntimeGate $gate, EphemeralTokenStore $tokens, AuthenticationManager $auth, ConnectionService $connection, RelationService $relations, InvoiceService $invoices, InvoiceLineBuilder $line_builder, RefundLineBuilder $refund_line_builder, BookThroughQueue $bookthrough_queue, ProductMappingStore $product_mappings, ProductCatalogStore $product_catalogs, JournalLock $locks, DocumentNamingPolicy $naming, PdfStorage $pdf_storage, B2CPdfMailer $b2c_mailer, DeliverySequenceGuard $delivery_sequence, Logger $logger ) {
		$this->state        = $state;
		$this->settings     = $settings;
		$this->gate         = $gate;
		$this->tokens       = $tokens;
		$this->auth         = $auth;
		$this->connection   = $connection;
		$this->relations    = $relations;
		$this->invoices     = $invoices;
		$this->line_builder = $line_builder;
		$this->refund_line_builder = $refund_line_builder;
		$this->bookthrough_queue = $bookthrough_queue;
		$this->product_mappings = $product_mappings;
		$this->product_catalogs = $product_catalogs;
		$this->locks        = $locks;
		$this->naming       = $naming;
		$this->pdf_storage  = $pdf_storage;
		$this->b2c_mailer   = $b2c_mailer;
		$this->delivery_sequence = $delivery_sequence;
		$this->logger       = $logger;
	}

	public function process( $order_or_id ) {
		$order = is_object( $order_or_id ) && method_exists( $order_or_id, 'get_id' )
			? $order_or_id
			: ( function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_or_id ) ) : false );
		if ( ! $order ) {
			return;
		}

		// Diagnostics shown in the order box must describe the current attempt,
		// not an older Octopus rejection. The durable plugin log keeps history.
		$order->delete_meta_data( '_bros_octopus_free_api_error_code' );
		$order->delete_meta_data( '_bros_octopus_free_api_error_message' );
		$order->save();

		if ( ! $this->gate->can_process() ) {
			$this->schedule_configuration_retry(
				$order,
				__( 'De betaalde order wacht veilig omdat de Octopus-connector tijdelijk niet volledig klaar is, bijvoorbeeld tijdens een dossierwissel. Zodra de bedoelde administratie weer klaarstaat, wordt de verwerking automatisch hervat.', 'bros-webshop-connector-for-octopus' )
			);
			return;
		}

		$this->clear_configuration_retry_state( $order );

		// Refunds have their own idempotent credit-note pipeline. This check must
		// run before is_paid(): WooCommerce may mark a fully refunded order as no
		// longer paid even though the original sale was legitimately invoiced.
		if ( $this->has_refund( $order ) ) {
			$this->process_pending_refunds( $order );
			return;
		}

		if ( ! method_exists( $order, 'is_paid' ) || ! $order->is_paid() ) {
			$this->status( $order, 'WAITING_PAYMENT', SupportCode::ORDER_NOT_PAID, __( 'Geen Octopus-write uitgevoerd: deze WooCommerce-order is nog niet betaald.', 'bros-webshop-connector-for-octopus' ), false );
			return;
		}

		$existing_doc = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		if ( $existing_doc > 0 ) {
			$existing_dossier = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
			$existing_bookyear = absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
			$existing_journal = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) );
			$this->mark_duplicate_guard_hit( $order, $existing_journal, $existing_doc );
			$existing_lock = $this->locks->acquire( $existing_dossier, $existing_bookyear, $existing_journal );
			if ( '' === $existing_lock ) {
				$this->schedule_processing_retry( $order, SupportCode::JOURNAL_RUNTIME_LOCKED, __( 'Het verkoopdagboek is momenteel in gebruik. De connector probeert automatisch opnieuw.', 'bros-webshop-connector-for-octopus' ), 'existing_invoice_journal_lock' );
				return;
			}
			try {
				$this->ensure_post_invoice_pipeline( $order );
			} finally {
				$this->locks->release( $existing_dossier, $existing_bookyear, $existing_journal, $existing_lock );
			}
			return;
		}

		$meta        = $this->state_meta();
		$dossier_id  = isset( $meta['octopus_selected_dossier_id'] ) ? absint( $meta['octopus_selected_dossier_id'] ) : 0;
		$bookyear_id = isset( $meta['octopus_selected_bookyear_id'] ) ? absint( $meta['octopus_selected_bookyear_id'] ) : 0;
		$journal_key = isset( $meta['octopus_selected_journal_key'] ) ? strtoupper( sanitize_text_field( (string) $meta['octopus_selected_journal_key'] ) ) : '';
		$mapping     = isset( $meta['accounting_mapping'] ) && is_array( $meta['accounting_mapping'] ) ? $meta['accounting_mapping'] : array();
		$dossier_token = $this->tokens->get_dossier_token();

		// Bind a paid order only to a STABLE dossier context. Orders that arrived
		// while a dossier switch was in progress remain pending until can_process()
		// is true. v0.5.33 also repairs v0.5.32 waiting orders that were provisionally
		// pinned before any Octopus write occurred.
		$target_dossier_id = absint( $order->get_meta( '_bros_octopus_free_target_dossier_id', true ) );
		$binding_state     = sanitize_key( (string) $order->get_meta( '_bros_octopus_free_target_binding_state', true ) );
		$binding_ready     = 'yes' === sanitize_key( (string) $order->get_meta( '_bros_octopus_free_target_binding_ready', true ) );
		$current_status    = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_status', true ) ) );
		$current_code      = sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_support_code', true ) );
		$has_write_footprint = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) ) > 0
			|| absint( $order->get_meta( '_bros_octopus_free_relation_id', true ) ) > 0;
		$runtime_ready = $this->gate->can_process();

		// One-time legacy repair: v0.5.32/v0.5.33 could persist a confirmed target
		// without recording that the target was chosen while the runtime was fully
		// ready. Such a binding has no target_binding_ready marker. Rebind it only
		// while the order is explicitly waiting on BROS-WOO-101, the current dossier
		// is now fully ready and absolutely no Octopus write footprint exists.
		$legacy_stale_binding = 'confirmed' === $binding_state
			&& ! $binding_ready
			&& ! $has_write_footprint
			&& 'WAITING_CONFIGURATION' === $current_status
			&& SupportCode::TEST_RUNTIME_BLOCKED === $current_code
			&& $runtime_ready
			&& $target_dossier_id > 0
			&& $dossier_id > 0
			&& $target_dossier_id !== $dossier_id;

		if ( $legacy_stale_binding ) {
			$order->update_meta_data( '_bros_octopus_free_provisional_dossier_id', $target_dossier_id );
			$target_dossier_id = $dossier_id;
			$order->update_meta_data( '_bros_octopus_free_target_dossier_id', $target_dossier_id );
			$order->update_meta_data( '_bros_octopus_free_target_binding_state', 'confirmed' );
			$order->update_meta_data( '_bros_octopus_free_target_binding_ready', 'yes' );
			$order->update_meta_data( '_bros_octopus_free_target_binding_version', defined( 'BROS_OCTOPUS_FREE_VERSION' ) ? BROS_OCTOPUS_FREE_VERSION : '0.5.34' );
			$order->update_meta_data( '_bros_octopus_free_target_confirmed_at', current_time( 'mysql', true ) );
			$order->delete_meta_data( '_bros_octopus_free_config_retry_count' );
			$order->delete_meta_data( '_bros_octopus_free_config_retry_scheduled_at' );
			$order->save();
			$binding_state = 'confirmed';
			$binding_ready = true;
		}

		if ( ( 'pending' === $binding_state || ( '' === $binding_state && 'WAITING_CONFIGURATION' === $current_status && ! $has_write_footprint ) ) && $runtime_ready && $dossier_id > 0 ) {
			if ( $target_dossier_id > 0 && $target_dossier_id !== $dossier_id ) {
				$order->update_meta_data( '_bros_octopus_free_provisional_dossier_id', $target_dossier_id );
			}
			$target_dossier_id = $dossier_id;
			$order->update_meta_data( '_bros_octopus_free_target_dossier_id', $target_dossier_id );
			$order->update_meta_data( '_bros_octopus_free_target_binding_state', 'confirmed' );
			$order->update_meta_data( '_bros_octopus_free_target_binding_ready', 'yes' );
			$order->update_meta_data( '_bros_octopus_free_target_binding_version', defined( 'BROS_OCTOPUS_FREE_VERSION' ) ? BROS_OCTOPUS_FREE_VERSION : '0.5.34' );
			$order->update_meta_data( '_bros_octopus_free_target_confirmed_at', current_time( 'mysql', true ) );
			$order->save();
			$binding_state = 'confirmed';
			$binding_ready = true;
		}

		if ( $target_dossier_id <= 0 && $dossier_id > 0 && $runtime_ready ) {
			$target_dossier_id = $dossier_id;
			$order->update_meta_data( '_bros_octopus_free_target_dossier_id', $target_dossier_id );
			$order->update_meta_data( '_bros_octopus_free_target_binding_state', 'confirmed' );
			$order->update_meta_data( '_bros_octopus_free_target_binding_ready', 'yes' );
			$order->update_meta_data( '_bros_octopus_free_target_binding_version', defined( 'BROS_OCTOPUS_FREE_VERSION' ) ? BROS_OCTOPUS_FREE_VERSION : '0.5.34' );
			$order->update_meta_data( '_bros_octopus_free_target_confirmed_at', current_time( 'mysql', true ) );
			$order->save();
		}
		if ( 'confirmed' === sanitize_key( (string) $order->get_meta( '_bros_octopus_free_target_binding_state', true ) ) && $target_dossier_id > 0 && $target_dossier_id !== $dossier_id ) {
			$this->schedule_configuration_retry(
				$order,
				sprintf(
					/* translators: 1: target dossier id, 2: current dossier id. */
					__( 'Deze betaalde order is al veilig gekoppeld aan Octopus-administratie %1$d, maar momenteel is administratie %2$d actief. Er wordt niets naar de verkeerde administratie geschreven. De order hervat automatisch wanneer de gekoppelde administratie opnieuw actief is.', 'bros-webshop-connector-for-octopus' ),
					$target_dossier_id,
					$dossier_id
				)
			);
			return;
		}

		if ( ! TestDossierPolicy::is_allowed( $dossier_id ) || ! $this->gate->can_write_dossier( $dossier_id ) || $bookyear_id <= 0 || '' === $journal_key || empty( $mapping ) ) {
			$this->status( $order, 'BLOCKED', SupportCode::TEST_RUNTIME_BLOCKED, __( 'De factuur is geblokkeerd omdat de actieve installatieconfiguratie niet volledig is of deze administratie niet expliciet voor verwerking is geactiveerd.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		/*
		 * This connector processes Belgian orders with 21% VAT only.
		 * This hard guard runs BEFORE any tax-policy/regime logic and BEFORE the
		 * first Octopus API call for this order (the earliest Octopus call below
		 * is restore_dossier_session()/resolve_relation(), both much further down).
		 * It reuses the exact same billing/shipping country resolution the rest of
		 * this codebase already uses (see resolve_order_country()). Any non-BE
		 * order is refused here: nothing is booked, nothing is sent to Octopus,
		 * and the merchant sees Action required. The connector contains no
		 * routing for other countries.
		 */
		$free_order_country = $this->resolve_order_country( $order );
		if ( 'BE' !== $free_order_country ) {
			/* translators: The percent sign denotes the literal Belgian 21% VAT rate. */
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::FREE_INTERNATIONAL_NOT_SUPPORTED, __( 'Deze bestelling heeft een niet-Belgisch facturatie- of afleveradres. De gratis editie verwerkt alleen Belgische verkopen met 21% btw. Er is geen factuur in Octopus aangemaakt. Je kunt deze verkoop via je gebruikelijke boekhoudproces verwerken.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		// Classify the order before any Octopus write. WooCommerce remains the
		// immutable financial/tax source after payment. Since the guard above
		// guarantees a Belgian order, the fiscal regime always resolves to the
		// single Belgian-normal outcome (mapping_mode 'standard'); no EU-B2B
		// reverse-charge, EU-B2C destination or non-EU export route exists here.
		$vat_number = $this->vat_number( $order );
		$billing_country  = method_exists( $order, 'get_billing_country' ) ? strtoupper( sanitize_text_field( (string) $order->get_billing_country() ) ) : '';
		$shipping_country = method_exists( $order, 'get_shipping_country' ) ? strtoupper( sanitize_text_field( (string) $order->get_shipping_country() ) ) : '';
		$destination_country = '' !== $shipping_country ? $shipping_country : $billing_country;
		$nl_tax = array(
			'applies'           => false,
			'ok'                => true,
			'country'           => '',
			'route'             => 'OTHER',
			'message'           => '',
			'mapping_mode'      => 'standard',
			'vat_code_override' => '',
		);
		$nl_tax['billing_country']     = $billing_country;
		$nl_tax['destination_country'] = $destination_country;
		$nl_tax['customer_type']       = '' !== $vat_number ? 'B2B' : 'B2C';

		$delivery = $this->delivery_profile( $order );

		$this->store_tax_policy_diagnostics( $order, $nl_tax );
		if ( ! empty( $nl_tax['applies'] ) && empty( $nl_tax['ok'] ) ) {
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::NL_TAX_POLICY_REQUIRED, isset( $nl_tax['message'] ) ? $nl_tax['message'] : __( 'De btw-route vraagt controle. Er is niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		// Validate the complete WooCommerce financial composition before relation
		// or invoice writes. Unsupported mixed VAT/shipping/fee cases can therefore
		// never leave a new Octopus relation behind by accident.
		$product_map  = $this->product_mappings->all_for_dossier( $dossier_id );
		$catalog_snap = $this->product_catalogs->get( $dossier_id );
		$article_context = array(
			'mappings' => is_array( $product_map ) ? $product_map : array(),
			'products' => isset( $catalog_snap['products'] ) && is_array( $catalog_snap['products'] ) ? $catalog_snap['products'] : array(),
		);
		$line_result = $this->line_builder->build( $order, $mapping, $nl_tax, $article_context );
		if ( empty( $line_result['ok'] ) ) {
			// InvoiceLineBuilder::error() passes $reason through sanitize_key(),
			// which lowercases it - compare against the lowercased form here,
			// not the uppercase SupportCode-style literal.
			$line_error_reason = isset( $line_result['reason'] ) ? sanitize_key( (string) $line_result['reason'] ) : '';
			$line_error_code    = SupportCode::ORDER_MAPPING_UNSUPPORTED;
			if ( 'free_mixed_vat' === $line_error_reason ) {
				$line_error_code = SupportCode::FREE_MIXED_VAT_NOT_SUPPORTED;
			} elseif ( 'free_vat_rate_not_supported' === $line_error_reason ) {
				$line_error_code = SupportCode::FREE_VAT_RATE_NOT_SUPPORTED;
			}
			$this->status( $order, 'ACTION_REQUIRED', $line_error_code, $line_result['message'] );
			return;
		}

		$currency = strtoupper( (string) $order->get_currency() );
		if ( 'EUR' !== $currency ) {
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::ORDER_MAPPING_UNSUPPORTED, __( 'Deze valuta wordt nog niet automatisch ondersteund. Er is niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$gross = isset( $line_result['captured_gross'] ) ? (float) $line_result['captured_gross'] : $this->line_builder->estimated_gross_total( $line_result['lines'], $mapping );
		$this->store_order_preflight( $order, $line_result, $gross );
		if ( abs( $gross - (float) $order->get_total() ) > 0.10 ) {
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::ORDER_MAPPING_UNSUPPORTED, sprintf( __( 'De controle van de factureerbare WooCommerce-regels wijkt af van het ordertotaal (regels %1$s, order %2$s). Er is niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ), wc_price( $gross, array( 'currency' => $currency ) ), wc_price( (float) $order->get_total(), array( 'currency' => $currency ) ) ) );
			return;
		}


		if ( '' === $dossier_token ) {
			$dossier_token = $this->restore_dossier_session( $dossier_id );
		}
		if ( '' === $dossier_token ) {
			$this->status( $order, 'AUTH_REQUIRED', SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-dossiersessie is verlopen en kon niet automatisch worden hersteld. Verbind Octopus opnieuw. Er is niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$lock_token = $this->locks->acquire( $dossier_id, $bookyear_id, $journal_key );
		if ( '' === $lock_token ) {
			$this->schedule_processing_retry( $order, SupportCode::JOURNAL_RUNTIME_LOCKED, __( 'Het verkoopdagboek is momenteel in gebruik. De connector probeert automatisch opnieuw.', 'bros-webshop-connector-for-octopus' ), 'local_journal_lock' );
			return;
		}

		try {
			// Re-check after winning the shared journal lock; a duplicate job may
			// have completed while this action was waiting.
			if ( absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) ) > 0 ) {
				$this->ensure_post_invoice_pipeline( $order );
				return;
			}

			$relation = $this->resolve_relation( $order, $dossier_id, $dossier_token );
			if ( empty( $relation['ok'] ) ) {
				$outcome = isset( $relation['outcome'] ) ? $relation['outcome'] : 'ACTION';
				if ( 'AUTH' === $outcome ) {
					$this->tokens->clear_dossier_token();
					if ( '' !== $this->restore_dossier_session( $dossier_id ) ) {
						$this->schedule_processing_retry( $order, SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De tijdelijke Octopus-dossiersessie is automatisch vernieuwd. De connector hervat de verwerking.', 'bros-webshop-connector-for-octopus' ), 'session_restored', 10 );
						return;
					}
					$this->status( $order, 'AUTH_REQUIRED', SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-dossiersessie is verlopen en kon niet automatisch worden hersteld. Verbind Octopus opnieuw. Er is niets naar Octopus geschreven en er is geen relatie of factuur aangemaakt.', 'bros-webshop-connector-for-octopus' ) );
					return;
				}
				if ( 'RETRY' === $outcome ) {
					$this->schedule_processing_retry( $order, $relation['code'], $relation['message'], 'relation_service' );
					return;
				}
				$this->status( $order, 'ACTION_REQUIRED', $relation['code'], $relation['message'] );
				return;
			}


			$reference   = $this->order_reference( $order );
			$pending_doc = absint( $order->get_meta( '_bros_octopus_free_pending_document_nr', true ) );
			if ( $pending_doc > 0 ) {
				$recovery = $this->invoices->get( $dossier_id, $bookyear_id, $journal_key, $pending_doc, $dossier_token );
				if ( ! empty( $recovery['ok'] ) && ! empty( $recovery['found'] ) ) {
					if ( ! $this->invoice_reference_matches( $recovery['invoice'], $reference ) ) {
						// Release a stale reservation only when there is positive proof that
						// it cannot be this WooCommerce order: either the known journal-busy
						// no-write route, or Octopus explicitly shows another WC-BROS order
						// reference on that document. This also repairs legacy orders that
						// entered ACTION_REQUIRED before v0.7.13 preserved the busy context.
						if ( $this->can_release_stale_pending_reservation( $order, $recovery['invoice'], $reference ) ) {
							$this->clear_pending_invoice_reservation( $order );
							$order->add_order_note( __( 'B.R.O.S. Octopus v0.7.14: een oude documentnummer-reservering is veilig vrijgegeven nadat Octopus bevestigde dat dit document bij een andere B.R.O.S.-order hoort. De connector leest opnieuw het actuele volgende nummer.', 'bros-webshop-connector-for-octopus' ) );
							$pending_doc = 0;
						} else {
							$this->status( $order, 'ACTION_REQUIRED', SupportCode::INVOICE_PRECHECK_UNCERTAIN, __( 'Het eerder gereserveerde Octopus-documentnummer bestaat, maar hoort niet aantoonbaar bij deze WooCommerce-order. Er wordt niet opnieuw geschreven.', 'bros-webshop-connector-for-octopus' ) );
							return;
						}
					} else {
						$this->store_invoice_identity( $order, $dossier_id, $bookyear_id, $journal_key, $pending_doc, $reference, $relation['relation_id'] );
						$this->ensure_post_invoice_pipeline( $order, $dossier_token );
						return;
					}
				}
				if ( empty( $recovery['ok'] ) ) {
					if ( $this->is_auth_failure( $recovery ) ) {
						if ( '' !== $this->restore_dossier_session( $dossier_id ) ) {
							$this->schedule_processing_retry( $order, SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-dossiersessie is automatisch vernieuwd. Het gereserveerde documentnummer wordt opnieuw gecontroleerd voordat er iets wordt geschreven.', 'bros-webshop-connector-for-octopus' ), 'session_restored', 10 );
							return;
						}
						$this->auth_required( $order, __( 'De Octopus-sessie verliep tijdens de controle van het eerder gereserveerde documentnummer en kon niet automatisch worden hersteld. Het nummer blijft bewaard; er wordt niet blind een duplicaat gemaakt.', 'bros-webshop-connector-for-octopus' ) );
						return;
					}
					$this->status( $order, 'ACTION_REQUIRED', SupportCode::INVOICE_PRECHECK_UNCERTAIN, __( 'Het eerder gereserveerde Octopus-documentnummer kon niet betrouwbaar worden gecontroleerd. Er wordt niet blind opnieuw geschreven.', 'bros-webshop-connector-for-octopus' ) );
					return;
				}
			}

			$journal = $this->connection->get_sell_journal_detail( $dossier_id, $bookyear_id, $journal_key, $dossier_token );
			if ( empty( $journal['ok'] ) || empty( $journal['next_document_number'] ) ) {
				if ( $this->is_auth_failure( $journal ) ) {
					if ( '' !== $this->restore_dossier_session( $dossier_id ) ) {
						$this->schedule_processing_retry( $order, SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-dossiersessie is automatisch vernieuwd. De connector hervat de verwerking.', 'bros-webshop-connector-for-octopus' ), 'session_restored', 10 );
						return;
					}
					$this->auth_required( $order, __( 'De Octopus-sessie verliep vóór de factuurcreatie en kon niet automatisch worden hersteld. Verbind Octopus opnieuw; er is nog geen factuur geschreven.', 'bros-webshop-connector-for-octopus' ) );
					return;
				}
				$this->schedule_processing_retry( $order, SupportCode::JOURNAL_RUNTIME_READ_FAILED, __( 'Octopus kon het volgende factuurnummer tijdelijk niet veilig teruggeven. De connector probeert automatisch opnieuw.', 'bros-webshop-connector-for-octopus' ), 'journal_read' );
				return;
			}

			$document_nr = (int) $journal['next_document_number'];
			$precheck    = $this->invoices->get( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token );
			if ( empty( $precheck['ok'] ) ) {
				if ( $this->is_auth_failure( $precheck ) ) {
					if ( '' !== $this->restore_dossier_session( $dossier_id ) ) {
						$this->schedule_processing_retry( $order, SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-dossiersessie is automatisch vernieuwd. De duplicate-controle wordt opnieuw uitgevoerd.', 'bros-webshop-connector-for-octopus' ), 'session_restored', 10 );
						return;
					}
					$this->auth_required( $order, __( 'De tijdelijke Octopus-sessie verliep tijdens de duplicate-precheck en kon niet automatisch worden hersteld. Verbind Octopus opnieuw; er is nog geen factuur geschreven.', 'bros-webshop-connector-for-octopus' ) );
					return;
				}
				$this->status( $order, 'ACTION_REQUIRED', SupportCode::INVOICE_PRECHECK_UNCERTAIN, __( 'De verplichte controle van het volgende Octopus-documentnummer gaf geen zekere uitkomst. Er wordt niets aangemaakt.', 'bros-webshop-connector-for-octopus' ) );
				return;
			}
			if ( ! empty( $precheck['found'] ) ) {
				$this->schedule_processing_retry( $order, SupportCode::INVOICE_PRECHECK_UNCERTAIN, __( 'Octopus gaf tijdelijk een conflicterend volgend documentnummer terug. De connector wacht en controleert opnieuw zonder een duplicaat te maken.', 'bros-webshop-connector-for-octopus' ), 'document_number_conflict' );
				return;
			}

			$date_result = $this->invoice_date_for_order( $order, $meta, $bookyear_id );
			if ( empty( $date_result['ok'] ) ) {
				$this->status( $order, 'ACTION_REQUIRED', SupportCode::ORDER_MAPPING_UNSUPPORTED, $date_result['message'] );
				return;
			}

			$document_date = $date_result['date'];
			$period_nr     = isset( $date_result['period_nr'] ) ? absint( $date_result['period_nr'] ) : 0;
			if ( $period_nr <= 0 ) {
				$this->status( $order, 'ACTION_REQUIRED', SupportCode::ORDER_MAPPING_UNSUPPORTED, __( 'De juiste Octopus-boekjaarperiode kon niet veilig worden bepaald. Er is niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ) );
				return;
			}

			$this->store_runtime_classification( $order, $reference, $delivery );

			// Persist the exact intended identity BEFORE the write. Crash/timeout
			// recovery must always inspect this number first.
			$order->update_meta_data( '_bros_octopus_free_status', 'CREATE_PENDING' );
			$order->update_meta_data( '_bros_octopus_free_pending_document_nr', $document_nr );
			$order->update_meta_data( '_bros_octopus_free_pending_reference', $reference );
			$order->update_meta_data( '_bros_octopus_free_pending_dossier_id', $dossier_id );
			$order->update_meta_data( '_bros_octopus_free_pending_bookyear_id', $bookyear_id );
			$order->update_meta_data( '_bros_octopus_free_pending_journal', $journal_key );
			$order->save();

			$comment = $this->invoice_comment( $order, $delivery, $nl_tax );

			// v1.0.8/v1.0.9: full, human-readable audit trail on the WooCommerce
			// order itself for the unconfirmed-but-charged NL VAT scenario. The
			// Octopus invoice comment (above) carries only a short equivalent tag,
			// so this exact context - including the real submitted number - stays
			// available without depending on Octopus's short comment field.
			if ( ! empty( $nl_tax['vat_unconfirmed_charged'] ) ) {
				$submitted_vat = $this->vat_number( $order );
				$order->add_order_note(
					'' !== $submitted_vat
						? sprintf(
							/* translators: %s: the VAT number as submitted by the customer. */
							__( 'Opgegeven btw-nummer: %s - niet bevestigd via VIES op moment van bestelling. Geen btw-verlegging toegepast; btw aangerekend volgens WooCommerce-order.', 'bros-webshop-connector-for-octopus' ),
							$submitted_vat
						)
						: __( 'BTW-nummer niet bevestigd via VIES op moment van bestelling. Geen btw-verlegging toegepast; btw aangerekend volgens WooCommerce-order.', 'bros-webshop-connector-for-octopus' )
				);
			}

			// Technical test-build/date-fallback diagnostics stay in WooCommerce and
			// the connector log. Octopus Commentaar remains short and useful for an
			// accountant or dossierbeheerder.
			if ( ! empty( $date_result['substituted'] ) ) {
				$order->update_meta_data( '_bros_octopus_free_test_date_substituted', 'yes' );
			}

			// 1.0.55-test: InvoiceServiceData.reference ("Bank ref.") is a
			// separate official field from orderReference above - never derived
			// from or replacing it. See resolve_invoice_reference().
			$octopus_reference = $this->resolve_invoice_reference( '', self::REFERENCE_TYPE_INVOICE, $order->get_id() );

			$payload = array(
				'bookyearKey' => array( 'id' => $bookyear_id ),
				'journalKey' => $journal_key,
				'documentSequenceNr' => $document_nr,
				'bookyearPeriodeNr' => $period_nr,
				'documentDate' => $document_date,
				'expiryDate' => $document_date,
				'currencyCode' => $currency,
				'exchangeRate' => 1.0,
				'relationIdentificationServiceData' => array( 'relationKey' => array( 'id' => (int) $relation['relation_id'] ) ),
				'comment' => $comment,
				'orderReference' => $reference,
				'invoiceLines' => $line_result['lines'],
			);
			if ( '' !== $octopus_reference ) {
				$payload['reference'] = $octopus_reference;
			}
			if ( 'B2B' === strtoupper( (string) $delivery['customer_type'] ) ) {
				$payload['peppolFields'] = array(
					'orderReference' => array(
						'salesOrderId' => array( 'value' => $reference ),
					),
				);
			}

			$this->store_invoice_diagnostics( $order, $dossier_id, $bookyear_id, $journal_key, $document_nr, $period_nr, $document_date, $currency, (int) $relation['relation_id'], $line_result['lines'], isset( $line_result['diagnostics'] ) && is_array( $line_result['diagnostics'] ) ? $line_result['diagnostics'] : array(), $reference );

			$created = $this->invoices->create( $dossier_id, $payload, $dossier_token );
			if ( empty( $created['ok'] ) ) {
				if ( $this->is_auth_failure( $created ) ) {
					if ( '' !== $this->restore_dossier_session( $dossier_id ) ) {
						$this->schedule_processing_retry( $order, SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-dossiersessie is automatisch vernieuwd. Het gereserveerde documentnummer blijft bewaard en wordt vóór de volgende write opnieuw gecontroleerd.', 'bros-webshop-connector-for-octopus' ), 'session_restored', 10 );
						return;
					}
					$this->auth_required( $order, __( 'Octopus meldde dat de dossiersessie verlopen was tijdens de factuurwrite en automatisch herstel niet lukte. Het gereserveerde documentnummer blijft bewaard; er wordt niet blind opnieuw geschreven.', 'bros-webshop-connector-for-octopus' ) );
					return;
				}
				if ( ! empty( $created['uncertain'] ) ) {
					$this->status( $order, 'ACTION_REQUIRED', SupportCode::INVOICE_CREATE_UNCERTAIN, __( 'De verbinding viel weg tijdens de Octopus-factuurcreatie. Het kan zijn dat de factuur toch bestaat. De connector bewaart het gereserveerde nummer en zal niet blind opnieuw schrijven.', 'bros-webshop-connector-for-octopus' ) );
					return;
				}

				// A HTTP 400 is definitive: Octopus rejected the payload. Before we
				// report it, verify once that the reserved number was not created
				// despite the error. This keeps retries duplicate-safe.
				$definitive_reject_checked = false;
				if ( 400 === (int) $created['status'] ) {
					$after_reject = $this->invoices->get( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token );
					if ( ! empty( $after_reject['ok'] ) ) {
						$definitive_reject_checked = true;
					}
					if ( ! empty( $after_reject['ok'] ) && ! empty( $after_reject['found'] ) && $this->invoice_reference_matches( $after_reject['invoice'], $reference ) ) {
						$this->store_invoice_identity( $order, $dossier_id, $bookyear_id, $journal_key, $document_nr, $reference, $relation['relation_id'] );
						$this->ensure_post_invoice_pipeline( $order, $dossier_token, $document_date );
						return;
					}
				}

				$error_message = isset( $created['message'] ) ? sanitize_text_field( (string) $created['message'] ) : '';
				$error_code    = isset( $created['error_code'] ) ? sanitize_text_field( (string) $created['error_code'] ) : '';
				$order->update_meta_data( '_bros_octopus_free_api_error_code', $error_code );
				$order->update_meta_data( '_bros_octopus_free_api_error_message', $error_message );
				$order->save();

				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				$message = sprintf( __( 'Octopus heeft de testfactuur geweigerd (HTTP %d).', 'bros-webshop-connector-for-octopus' ), (int) $created['status'] );
				if ( '' !== $error_code ) {
					/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
					$message .= ' ' . sprintf( __( 'Octopus-foutcode: %s.', 'bros-webshop-connector-for-octopus' ), $error_code );
				}
				if ( '' !== $error_message ) {
					/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
					$message .= ' ' . sprintf( __( 'Octopus meldt: %s', 'bros-webshop-connector-for-octopus' ), $error_message );
				}
				$message .= ' ' . __( 'Het gereserveerde nummer is opnieuw gecontroleerd en wordt bij een volgende poging niet blind overschreven.', 'bros-webshop-connector-for-octopus' );
				if ( '-12' === (string) $error_code ) {
					// Octopus explicitly rejected this write because the journal was in
					// use. If read-back succeeded and did not prove that our invoice was
					// created, the old document reservation is stale by definition. Drop
					// it so the retry fetches the current next number from Octopus.
					if ( $definitive_reject_checked ) {
						$this->clear_pending_invoice_reservation( $order );
					}
					$this->schedule_processing_retry( $order, SupportCode::INVOICE_CREATE_FAILED, __( 'Het Octopus-verkoopdagboek is momenteel in gebruik. De connector controleert snel opnieuw en leest dan opnieuw het actuele volgende documentnummer uit Octopus; de bestelling gaat niet verloren.', 'bros-webshop-connector-for-octopus' ), 'octopus_journal_busy', 30 );
					return;
				}
				if ( 429 === (int) $created['status'] || (int) $created['status'] >= 500 ) {
					$this->schedule_processing_retry( $order, SupportCode::INVOICE_CREATE_FAILED, __( 'Octopus is tijdelijk niet beschikbaar of vraagt om later opnieuw te proberen. De connector plant automatisch een nieuwe poging.', 'bros-webshop-connector-for-octopus' ), 'octopus_temporary_failure' );
					return;
				}
				$this->status( $order, 'FAILED', SupportCode::INVOICE_CREATE_FAILED, $message );
				return;
			}

			$verified = $this->invoices->get( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token );
			if ( empty( $verified['ok'] ) || empty( $verified['found'] ) ) {
				if ( $this->is_auth_failure( $verified ) ) {
					if ( '' !== $this->restore_dossier_session( $dossier_id ) ) {
						$this->schedule_processing_retry( $order, SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-dossiersessie is automatisch vernieuwd. De connector controleert het gereserveerde document opnieuw voordat hij iets schrijft.', 'bros-webshop-connector-for-octopus' ), 'session_restored', 10 );
						return;
					}
					$this->auth_required( $order, __( 'De factuurwrite is uitgevoerd, maar de Octopus-sessie verliep vóór de verplichte read-back en automatisch herstel lukte niet. Het gereserveerde nummer blijft bewaard; er wordt geen duplicaat gemaakt.', 'bros-webshop-connector-for-octopus' ) );
					return;
				}
				$this->status( $order, 'ACTION_REQUIRED', SupportCode::INVOICE_VERIFY_UNCERTAIN, __( 'Octopus accepteerde de factuurcreatie, maar de verplichte nacontrole kon de factuur niet betrouwbaar teruglezen. Klik niet opnieuw voordat dit gecontroleerd is.', 'bros-webshop-connector-for-octopus' ) );
				return;
			}
			if ( ! $this->invoice_reference_matches( $verified['invoice'], $reference ) ) {
				$this->status( $order, 'ACTION_REQUIRED', SupportCode::INVOICE_VERIFY_UNCERTAIN, __( 'De factuur werd teruggelezen, maar de B.R.O.S.-orderreferentie komt niet overeen. Automatische verwerking is gestopt.', 'bros-webshop-connector-for-octopus' ) );
				return;
			}

			$this->store_invoice_readback_diagnostics( $order, $verified['invoice'], 'after_create' );
			$this->store_invoice_identity( $order, $dossier_id, $bookyear_id, $journal_key, $document_nr, $reference, $relation['relation_id'] );
			if ( ! empty( $date_result['substituted'] ) ) {
				$order->add_order_note( __( 'B.R.O.S.: omdat het Octopus-demodossier 20704 boekjaar 2000 gebruikt, kreeg de demofactuur de einddatum van dat boekjaar. De oorspronkelijke WooCommerce-orderdatum blijft in WooCommerce behouden.', 'bros-webshop-connector-for-octopus' ) );
			}
			$this->ensure_post_invoice_pipeline( $order, $dossier_token, $document_date );
		} finally {
			$this->locks->release( $dossier_id, $bookyear_id, $journal_key, $lock_token );
		}
	}

	/**
	 * Process one WooCommerce refund as one idempotent Octopus credit note.
	 *
	 * WooCommerce is the initiating source for the commercial refund. The
	 * original Octopus invoice is never modified: the connector creates a new
	 * negative invoice (credit note) and stores its identity on the WC refund
	 * object. One WooCommerce refund ID can therefore create at most one Octopus
	 * credit note.
	 */
	public function process_refund( $order_or_id, $refund_or_id ) {
		$order = is_object( $order_or_id ) && method_exists( $order_or_id, 'get_id' )
			? $order_or_id
			: ( function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_or_id ) ) : false );
		$refund = is_object( $refund_or_id ) && method_exists( $refund_or_id, 'get_id' )
			? $refund_or_id
			: ( function_exists( 'wc_get_order' ) ? wc_get_order( absint( $refund_or_id ) ) : false );

		if ( ! $order || ! $refund || ! is_a( $refund, 'WC_Order_Refund' ) || absint( $refund->get_parent_id() ) !== absint( $order->get_id() ) ) {
			return;
		}

		/*
		 * Phase 2A fiscal stripping: the same Belgium-only guard as process().
		 * Resolved fresh from the ORIGINAL order (never assumed from the earlier
		 * invoice run) and enforced before any Octopus write for the credit note
		 * - including before the existing-credit-note resume branch below, which
		 * can itself reach Octopus via ensure_credit_note_pipeline().
		 */
		$free_order_country = $this->resolve_order_country( $order );
		if ( 'BE' !== $free_order_country ) {
			/* translators: The percent sign denotes the literal Belgian 21% VAT rate. */
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::FREE_INTERNATIONAL_NOT_SUPPORTED, __( 'De oorspronkelijke WooCommerce-order heeft een niet-Belgisch facturatie-/afleveradres en valt daardoor buiten de ondersteunde Belgische 21%-btw-route. Er is geen creditnota naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$refund_id     = absint( $refund->get_id() );
		$refund_amount = abs( (float) $refund->get_amount() );
		$refund_reason = method_exists( $refund, 'get_reason' ) ? sanitize_text_field( (string) $refund->get_reason() ) : '';
		$payment_done  = method_exists( $refund, 'get_refunded_payment' ) && (bool) $refund->get_refunded_payment();
		$payment_state = $payment_done ? 'GATEWAY_API_CONFIRMED' : 'MANUAL_PAYMENT_REQUIRED';

		$order->update_meta_data( '_bros_octopus_free_last_refund_id', $refund_id );
		$order->update_meta_data( '_bros_octopus_free_refund_amount', round( $refund_amount, 2 ) );
		$order->update_meta_data( '_bros_octopus_free_refund_reason', $refund_reason );
		$order->update_meta_data( '_bros_octopus_free_refund_payment_status', $payment_state );
		$order->update_meta_data( '_bros_octopus_free_refund_detected_at', current_time( 'mysql', true ) );
		$order->save();

		if ( ! $this->gate->can_process() || ! $this->gate->can_write_credit_note() ) {
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::REFUND_NOT_CONFIRMED, __( 'De WooCommerce-refund is geregistreerd, maar automatische Octopus-creditnota’s zijn in deze installatie niet vrijgegeven.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$original_doc      = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		$original_dossier  = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		$original_bookyear = absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
		$original_journal  = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) );
		$original_relation = absint( $order->get_meta( '_bros_octopus_free_relation_id', true ) );
		$original_booked   = strtoupper( (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true ) );
		$runtime_meta      = $this->state_meta();
		$configured_bookyear = isset( $runtime_meta['octopus_selected_bookyear_id'] ) ? absint( $runtime_meta['octopus_selected_bookyear_id'] ) : 0;
		$configured_credit_journal = isset( $runtime_meta['octopus_selected_credit_journal_key'] ) ? strtoupper( sanitize_text_field( (string) $runtime_meta['octopus_selected_credit_journal_key'] ) ) : '';
		$credit_journal = ( $configured_bookyear === $original_bookyear && '' !== $configured_credit_journal ) ? $configured_credit_journal : $original_journal;

		if ( $original_doc <= 0 || $original_dossier <= 0 || $original_bookyear <= 0 || '' === $original_journal || $original_relation <= 0 ) {
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::ORDER_REFUND_REQUIRES_CREDIT, __( 'Deze WooCommerce-refund hoort niet bij een aantoonbaar door B.R.O.S. gekoppelde Octopus-verkoopfactuur. De connector maakt daarom niet automatisch een creditnota.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}
		if ( 'DOORGEBOEKT' !== $original_booked ) {
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::ORDER_REFUND_REQUIRES_CREDIT, __( 'De oorspronkelijke Octopus-factuur is nog niet aantoonbaar doorgeboekt. Eerst de originele factuurketen herstellen; er is geen creditnota aangemaakt.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}
		if ( ! $this->gate->can_write_dossier( $original_dossier ) || ! TestDossierPolicy::is_allowed( $original_dossier ) ) {
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::TEST_RUNTIME_BLOCKED, __( 'De oorspronkelijke factuur staat niet in de momenteel expliciet geactiveerde Octopus-administratie. Er is geen creditnota geschreven.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		// Strong idempotency boundary: once this refund has a confirmed Octopus
		// credit-note identity, only missing PDF/book-through steps may continue.
		// 1.0.61-test: this resume path used to call ensure_credit_note_pipeline()
		// (which can reach maybe_send_credit_note_via_octopus() -> send_invoice())
		// without holding JournalLock, unlike the equivalent existing-invoice branch
		// in process() above. Two overlapping bros_octopus_free_process_refund executions
		// (e.g. two retry actions, or the same refund event queued twice) could both
		// pass this point before either saved credit_send_status and both reach
		// send_invoice() for the same credit note. Mirrors the exact lock already
		// used a few lines below for first-time credit-note creation, on the same
		// route identity.
		$existing_credit_doc = absint( $refund->get_meta( '_bros_octopus_free_credit_document_nr', true ) );
		if ( $existing_credit_doc > 0 ) {
			$this->mark_credit_duplicate_guard_hit( $order, $refund );
			$existing_credit_lock = $this->locks->acquire( $original_dossier, $original_bookyear, $credit_journal );
			if ( '' === $existing_credit_lock ) {
				$this->schedule_refund_retry( $order, $refund, SupportCode::JOURNAL_RUNTIME_LOCKED, __( 'Het Octopus-verkoopdagboek is momenteel in gebruik. De creditnota wordt automatisch opnieuw geprobeerd.', 'bros-webshop-connector-for-octopus' ), 'existing_credit_journal_lock' );
				return;
			}
			try {
				$this->ensure_credit_note_pipeline( $order, $refund );
			} finally {
				$this->locks->release( $original_dossier, $original_bookyear, $credit_journal, $existing_credit_lock );
			}
			return;
		}

		$dossier_token = $this->tokens->get_dossier_token();
		if ( '' === $dossier_token ) {
			$dossier_token = $this->restore_dossier_session( $original_dossier );
		}
		if ( '' === $dossier_token ) {
			$this->refund_status( $order, $refund, 'AUTH_REQUIRED', SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-dossiersessie kon niet automatisch worden hersteld. De WooCommerce-refund blijft bewaard; er is geen creditnota geschreven.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$lock_token = $this->locks->acquire( $original_dossier, $original_bookyear, $credit_journal );
		if ( '' === $lock_token ) {
			$this->schedule_refund_retry( $order, $refund, SupportCode::JOURNAL_RUNTIME_LOCKED, __( 'Het Octopus-verkoopdagboek is momenteel in gebruik. De creditnota wordt automatisch opnieuw geprobeerd.', 'bros-webshop-connector-for-octopus' ), 'credit_journal_lock' );
			return;
		}

		try {
			if ( absint( $refund->get_meta( '_bros_octopus_free_credit_document_nr', true ) ) > 0 ) {
				$this->ensure_credit_note_pipeline( $order, $refund, $dossier_token );
				return;
			}

			$original_reference = $this->order_reference( $order );
			$original_invoice = $this->invoices->get( $original_dossier, $original_bookyear, $original_journal, $original_doc, $dossier_token );
			if ( $this->is_auth_failure( $original_invoice ) ) {
				if ( '' !== $this->restore_dossier_session( $original_dossier ) ) {
					$this->schedule_refund_retry( $order, $refund, SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-sessie is vernieuwd. De oorspronkelijke factuur wordt opnieuw gecontroleerd vóór de creditnota-write.', 'bros-webshop-connector-for-octopus' ), 'credit_session_restored', 10 );
					return;
				}
				$this->refund_status( $order, $refund, 'AUTH_REQUIRED', SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-sessie verliep tijdens de controle van de oorspronkelijke factuur. Er is geen creditnota geschreven.', 'bros-webshop-connector-for-octopus' ) );
				return;
			}
			if ( empty( $original_invoice['ok'] ) || empty( $original_invoice['found'] ) || ! is_array( $original_invoice['invoice'] ) || ! $this->invoice_reference_matches( $original_invoice['invoice'], $original_reference ) ) {
				$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::INVOICE_VERIFY_UNCERTAIN, __( 'De oorspronkelijke Octopus-factuur kon niet eenduidig als deze WooCommerce-order worden bevestigd. De connector maakt geen creditnota op basis van een onbewezen bronfactuur.', 'bros-webshop-connector-for-octopus' ) );
				return;
			}

			$known_vat_codes = isset( $runtime_meta['octopus_vat_codes'] ) && is_array( $runtime_meta['octopus_vat_codes'] ) ? $runtime_meta['octopus_vat_codes'] : array();
			$line_result = $this->refund_line_builder->build( $order, $refund, $original_invoice['invoice'], $known_vat_codes );
			if ( empty( $line_result['ok'] ) ) {
				$message = isset( $line_result['message'] ) ? (string) $line_result['message'] : __( 'De refundregels konden niet veilig naar een Octopus-creditnota worden vertaald.', 'bros-webshop-connector-for-octopus' );
				$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::ORDER_REFUND_REQUIRES_CREDIT, $message );
				return;
			}

			$currency = strtoupper( sanitize_text_field( (string) $order->get_currency() ) );
			if ( 'EUR' !== $currency ) {
				$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::ORDER_MAPPING_UNSUPPORTED, __( 'Automatische creditnota’s worden momenteel alleen voor EUR ondersteund.', 'bros-webshop-connector-for-octopus' ) );
				return;
			}

			$meta = $this->state_meta();
			$date_result = $this->invoice_date_for_refund( $refund, $meta, $original_bookyear );
			if ( empty( $date_result['ok'] ) ) {
				$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::ORDER_MAPPING_UNSUPPORTED, $date_result['message'] );
				return;
			}

			$document_date = $date_result['date'];
			$period_nr     = isset( $date_result['period_nr'] ) ? absint( $date_result['period_nr'] ) : 0;
			if ( $period_nr <= 0 ) {
				$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::ORDER_MAPPING_UNSUPPORTED, __( 'De juiste Octopus-periode voor de creditnota kon niet veilig worden bepaald.', 'bros-webshop-connector-for-octopus' ) );
				return;
			}

			$reference = $original_reference . '-R-' . $refund_id;
			$pending_doc = absint( $refund->get_meta( '_bros_octopus_free_credit_pending_document_nr', true ) );
			if ( $pending_doc > 0 ) {
				$pending_check = $this->invoices->get( $original_dossier, $original_bookyear, $credit_journal, $pending_doc, $dossier_token );
				if ( ! empty( $pending_check['ok'] ) && ! empty( $pending_check['found'] ) ) {
					if ( ! $this->invoice_reference_matches( $pending_check['invoice'], $reference ) ) {
						$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::INVOICE_PRECHECK_UNCERTAIN, __( 'Het gereserveerde creditnotanummer bestaat, maar hoort niet aantoonbaar bij deze WooCommerce-refund. Er wordt niet opnieuw geschreven.', 'bros-webshop-connector-for-octopus' ) );
						return;
					}
					$this->store_credit_note_identity( $order, $refund, $original_dossier, $original_bookyear, $credit_journal, $pending_doc, $reference, $original_relation, $original_doc, $line_result );
					$this->ensure_credit_note_pipeline( $order, $refund, $dossier_token, $document_date );
					return;
				}
				if ( empty( $pending_check['ok'] ) ) {
					$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::INVOICE_PRECHECK_UNCERTAIN, __( 'Het eerder gereserveerde creditnotanummer kon niet betrouwbaar worden gecontroleerd. De connector schrijft niet blind opnieuw.', 'bros-webshop-connector-for-octopus' ) );
					return;
				}
			}

			$journal = $this->connection->get_sell_journal_detail( $original_dossier, $original_bookyear, $credit_journal, $dossier_token );
			if ( empty( $journal['ok'] ) || empty( $journal['next_document_number'] ) ) {
				if ( $this->is_auth_failure( $journal ) && '' !== $this->restore_dossier_session( $original_dossier ) ) {
					$this->schedule_refund_retry( $order, $refund, SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-sessie is vernieuwd. De connector probeert de creditnota opnieuw.', 'bros-webshop-connector-for-octopus' ), 'credit_session_restored', 10 );
					return;
				}
				$this->schedule_refund_retry( $order, $refund, SupportCode::JOURNAL_RUNTIME_READ_FAILED, __( 'Octopus kon tijdelijk geen veilig volgend documentnummer voor de creditnota teruggeven.', 'bros-webshop-connector-for-octopus' ), 'credit_journal_read' );
				return;
			}

			$document_nr = absint( $journal['next_document_number'] );
			$precheck = $this->invoices->get( $original_dossier, $original_bookyear, $credit_journal, $document_nr, $dossier_token );
			if ( empty( $precheck['ok'] ) ) {
				$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::INVOICE_PRECHECK_UNCERTAIN, __( 'Het volgende Octopus-documentnummer kon niet betrouwbaar worden gecontroleerd vóór de creditnota-write.', 'bros-webshop-connector-for-octopus' ) );
				return;
			}
			if ( ! empty( $precheck['found'] ) ) {
				$this->schedule_refund_retry( $order, $refund, SupportCode::JOURNAL_RUNTIME_READ_FAILED, __( 'Het door Octopus gemelde volgende documentnummer is intussen bezet. De connector leest het dagboek later opnieuw.', 'bros-webshop-connector-for-octopus' ), 'credit_number_race', 15 );
				return;
			}

			$refund->update_meta_data( '_bros_octopus_free_credit_status', 'CREATE_PENDING' );
			$refund->update_meta_data( '_bros_octopus_free_credit_pending_document_nr', $document_nr );
			$refund->update_meta_data( '_bros_octopus_free_credit_pending_reference', $reference );
			$refund->save();

			$comment = sprintf(
				'WooCommerce | refund %1$d | bestelling %2$s | bron %3$s/%4$d | creditdagboek %5$s',
				$refund_id,
				$order->get_order_number(),
				$original_journal,
				$original_doc,
				$credit_journal
			);
			if ( '' !== $refund_reason ) {
				$comment .= ' | ' . substr( sanitize_text_field( $refund_reason ), 0, 60 );
			}
			if ( ! empty( $date_result['substituted'] ) ) {
				$refund->update_meta_data( '_bros_octopus_free_test_date_substituted', 'yes' );
			}

			// 1.0.55-test: own reference namespace (REFERENCE_TYPE_CREDIT_NOTE)
			// keyed on the refund ID, never the invoice's own reference - a
			// credit note must not reuse or collide with the original
			// invoice's Bank ref. See resolve_invoice_reference().
			$octopus_reference = $this->resolve_invoice_reference( '', self::REFERENCE_TYPE_CREDIT_NOTE, $refund_id );

			$payload = array(
				'bookyearKey' => array( 'id' => $original_bookyear ),
				'journalKey' => $credit_journal,
				'documentSequenceNr' => $document_nr,
				'bookyearPeriodeNr' => $period_nr,
				'documentDate' => $document_date,
				'expiryDate' => $document_date,
				'currencyCode' => $currency,
				'exchangeRate' => 1.0,
				'relationIdentificationServiceData' => array( 'relationKey' => array( 'id' => $original_relation ) ),
				'comment' => $comment,
				'orderReference' => $reference,
				'invoiceLines' => $line_result['lines'],
			);
			if ( '' !== $octopus_reference ) {
				$payload['reference'] = $octopus_reference;
			}

			$created = $this->invoices->create( $original_dossier, $payload, $dossier_token );
			if ( empty( $created['ok'] ) ) {
				if ( $this->is_auth_failure( $created ) && '' !== $this->restore_dossier_session( $original_dossier ) ) {
					$this->schedule_refund_retry( $order, $refund, SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-sessie is vernieuwd. Het gereserveerde creditnotanummer wordt vóór een nieuwe write opnieuw gecontroleerd.', 'bros-webshop-connector-for-octopus' ), 'credit_session_restored', 10 );
					return;
				}
				if ( ! empty( $created['uncertain'] ) ) {
					$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::INVOICE_CREATE_UNCERTAIN, __( 'De verbinding viel weg tijdens de creditnota-write. De creditnota kan toch bestaan; het gereserveerde nummer wordt bewaard en niet blind opnieuw geschreven.', 'bros-webshop-connector-for-octopus' ) );
					return;
				}
				$error_code = isset( $created['error_code'] ) ? sanitize_text_field( (string) $created['error_code'] ) : '';
				if ( '-12' === $error_code || 429 === (int) $created['status'] || (int) $created['status'] >= 500 ) {
					$this->schedule_refund_retry( $order, $refund, SupportCode::INVOICE_CREATE_FAILED, __( 'Octopus is tijdelijk bezet of niet beschikbaar. De creditnota wordt automatisch opnieuw geprobeerd.', 'bros-webshop-connector-for-octopus' ), 'credit_create_retry' );
					return;
				}
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::INVOICE_CREATE_FAILED, sprintf( __( 'Octopus heeft de creditnota geweigerd (HTTP %d). De oorspronkelijke factuur blijft onaangeroerd.', 'bros-webshop-connector-for-octopus' ), (int) $created['status'] ) );
				return;
			}

			$verified = $this->invoices->get( $original_dossier, $original_bookyear, $credit_journal, $document_nr, $dossier_token );
			if ( empty( $verified['ok'] ) || empty( $verified['found'] ) || ! $this->invoice_reference_matches( $verified['invoice'], $reference ) ) {
				$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::INVOICE_VERIFY_UNCERTAIN, __( 'Octopus accepteerde de creditnota-write, maar de verplichte read-back kon de creditnota niet eenduidig bevestigen. Er wordt niet opnieuw geschreven.', 'bros-webshop-connector-for-octopus' ) );
				return;
			}

			$this->store_credit_note_identity( $order, $refund, $original_dossier, $original_bookyear, $credit_journal, $document_nr, $reference, $original_relation, $original_doc, $line_result );
			$this->ensure_credit_note_pipeline( $order, $refund, $dossier_token, $document_date );
		} finally {
			$this->locks->release( $original_dossier, $original_bookyear, $credit_journal, $lock_token );
		}
	}

	/** Process any refund objects not yet linked to a credit note. */
	private function process_pending_refunds( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_refunds' ) ) {
			return;
		}
		$refunds = $order->get_refunds();
		if ( ! is_array( $refunds ) ) {
			return;
		}
		foreach ( $refunds as $refund ) {
			if ( is_object( $refund ) && is_a( $refund, 'WC_Order_Refund' ) ) {
				$this->process_refund( $order, $refund );
			}
		}
	}

	private function store_credit_note_identity( $order, $refund, $dossier_id, $bookyear_id, $journal_key, $document_nr, $reference, $relation_id, $original_doc, array $line_result ) {
		$refund->update_meta_data( '_bros_octopus_free_credit_status', 'INVOICE_CREATED' );
		$refund->update_meta_data( '_bros_octopus_free_credit_dossier_id', absint( $dossier_id ) );
		$refund->update_meta_data( '_bros_octopus_free_credit_bookyear_id', absint( $bookyear_id ) );
		$refund->update_meta_data( '_bros_octopus_free_credit_journal', sanitize_text_field( $journal_key ) );
		$refund->update_meta_data( '_bros_octopus_free_credit_document_nr', absint( $document_nr ) );
		$refund->update_meta_data( '_bros_octopus_free_credit_reference', sanitize_text_field( $reference ) );
		$refund->update_meta_data( '_bros_octopus_free_credit_original_document_nr', absint( $original_doc ) );
		$refund->update_meta_data( '_bros_octopus_free_credit_relation_id', absint( $relation_id ) );
		$refund->update_meta_data( '_bros_octopus_free_credit_line_mode', isset( $line_result['mode'] ) ? sanitize_key( (string) $line_result['mode'] ) : '' );
		$refund->update_meta_data( '_bros_octopus_free_credit_line_count', isset( $line_result['item_count'] ) ? absint( $line_result['item_count'] ) : count( $line_result['lines'] ) );
		$refund->update_meta_data( '_bros_octopus_free_credit_expected_gross', isset( $line_result['predicted_octopus_gross'] ) ? round( abs( (float) $line_result['predicted_octopus_gross'] ), 2 ) : round( abs( (float) $refund->get_amount() ), 2 ) );
		$refund->update_meta_data( '_bros_octopus_free_credit_rounding_adjustment_cents', isset( $line_result['rounding_adjustment_cents'] ) ? (int) $line_result['rounding_adjustment_cents'] : 0 );
		$refund->update_meta_data( '_bros_octopus_free_credit_rounding_adjustment_count', isset( $line_result['rounding_adjustment_count'] ) ? absint( $line_result['rounding_adjustment_count'] ) : 0 );
		$credit_rates = array();
		foreach ( isset( $line_result['lines'] ) && is_array( $line_result['lines'] ) ? $line_result['lines'] : array() as $credit_line ) {
			$vat_code = is_array( $credit_line ) && isset( $credit_line['vatCodeKey'] ) ? (string) $credit_line['vatCodeKey'] : '';
			$credit_rates[] = $this->rate_percent_from_vat_code( $vat_code );
		}
		$refund->update_meta_data( '_bros_octopus_free_credit_expected_rates', $credit_rates );
		$refund->update_meta_data( '_bros_octopus_free_credit_created_at', current_time( 'mysql', true ) );
		$refund->delete_meta_data( '_bros_octopus_free_credit_pending_document_nr' );
		$refund->delete_meta_data( '_bros_octopus_free_credit_pending_reference' );
		$refund->save();

		$order->update_meta_data( '_bros_octopus_free_status', 'CREDIT_NOTE_CREATED' );
		$order->update_meta_data( '_bros_octopus_free_credit_note_status', 'AANGEMAAKT' );
		$order->update_meta_data( '_bros_octopus_free_credit_note_document_nr', absint( $document_nr ) );
		$order->update_meta_data( '_bros_octopus_free_credit_note_journal', sanitize_text_field( $journal_key ) );
		$order->update_meta_data( '_bros_octopus_free_credit_note_reference', sanitize_text_field( $reference ) );
		$order->update_meta_data( '_bros_octopus_free_credit_note_original_document_nr', absint( $original_doc ) );
		$order->update_meta_data( '_bros_octopus_free_credit_note_expected_gross', isset( $line_result['predicted_octopus_gross'] ) ? round( abs( (float) $line_result['predicted_octopus_gross'] ), 2 ) : round( abs( (float) $refund->get_amount() ), 2 ) );
		$order->update_meta_data( '_bros_octopus_free_credit_note_rounding_adjustment_cents', isset( $line_result['rounding_adjustment_cents'] ) ? (int) $line_result['rounding_adjustment_cents'] : 0 );
		$order->update_meta_data( '_bros_octopus_free_credit_note_rounding_adjustment_count', isset( $line_result['rounding_adjustment_count'] ) ? absint( $line_result['rounding_adjustment_count'] ) : 0 );
		$order->update_meta_data( '_bros_octopus_free_last_refund_id', absint( $refund->get_id() ) );
		$order->delete_meta_data( '_bros_octopus_free_refund_blocked_amount' );

		$rounding_note = ! empty( $line_result['rounding_adjustment_count'] )
			? __( ' Centveilige btw-afronding toegepast zodat het Octopus-creditbedrag exact aansluit op WooCommerce.', 'bros-webshop-connector-for-octopus' )
			: '';
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$order->update_meta_data( '_bros_octopus_free_last_message', sprintf( __( 'Octopus-creditnota %1$s/%2$d is aangemaakt voor WooCommerce-refund #%3$d. De oorspronkelijke verkoopfactuur blijft ongewijzigd.', 'bros-webshop-connector-for-octopus' ), $journal_key, $document_nr, $refund->get_id() ) . $rounding_note );
		$order->save();
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$order->add_order_note( sprintf( __( 'B.R.O.S.: Octopus-creditnota %1$s/%2$d aangemaakt voor WooCommerce-refund #%3$d. Oorspronkelijke factuur %1$s/%4$d blijft onaangeroerd.', 'bros-webshop-connector-for-octopus' ), $journal_key, $document_nr, $refund->get_id(), $original_doc ) . $rounding_note );
	}

	private function ensure_credit_note_pipeline( $order, $refund, $dossier_token = '', $document_date = '' ) {
		$dossier_id  = absint( $refund->get_meta( '_bros_octopus_free_credit_dossier_id', true ) );
		$bookyear_id = absint( $refund->get_meta( '_bros_octopus_free_credit_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $refund->get_meta( '_bros_octopus_free_credit_journal', true ) ) );
		$document_nr = absint( $refund->get_meta( '_bros_octopus_free_credit_document_nr', true ) );
		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 ) {
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::INVOICE_VERIFY_UNCERTAIN, __( 'De lokale creditnota-identiteit is onvolledig. Er wordt geen nieuwe creditnota aangemaakt.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		if ( '' === $dossier_token ) {
			$dossier_token = $this->tokens->get_dossier_token();
		}
		if ( '' === $dossier_token ) {
			$dossier_token = $this->restore_dossier_session( $dossier_id );
		}
		if ( '' === $dossier_token ) {
			$this->refund_status( $order, $refund, 'AUTH_REQUIRED', SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De creditnota bestaat al, maar de Octopus-sessie kon niet worden hersteld voor de vervolgstappen. Er wordt geen tweede creditnota gemaakt.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		if ( ! $this->ensure_refund_amount_readback( $order, $refund, $dossier_token ) ) {
			return;
		}

		if ( '' === (string) $refund->get_meta( '_bros_octopus_free_credit_pdf_path', true ) ) {
			$this->finalize_credit_note_pdf( $order, $refund, $dossier_token, $document_date );
			if ( '' === (string) $refund->get_meta( '_bros_octopus_free_credit_pdf_path', true ) ) {
				return;
			}
		}

		if ( $this->gate->can_bookthrough_dossier( $dossier_id ) ) {
			$this->maybe_bookthrough_credit_note( $order, $refund, $dossier_token );
		}

		// 1.0.56-test: mirrors the factuurflow's maybe_send_via_octopus() call
		// in ensure_post_invoice_pipeline() above - this was the entire gap.
		// A correctly created and booked credit note previously never reached
		// any send step at all.
		if ( $this->order_uses_automatic_octopus_delivery( $order, $dossier_id ) ) {
			$this->maybe_send_credit_note_via_octopus( $order, $refund, $dossier_token );
		}
	}

	private function finalize_credit_note_pdf( $order, $refund, $dossier_token, $document_date = '' ) {
		$dossier_id  = absint( $refund->get_meta( '_bros_octopus_free_credit_dossier_id', true ) );
		$bookyear_id = absint( $refund->get_meta( '_bros_octopus_free_credit_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $refund->get_meta( '_bros_octopus_free_credit_journal', true ) ) );
		$document_nr = absint( $refund->get_meta( '_bros_octopus_free_credit_document_nr', true ) );
		$pdf = $this->invoices->generate_pdf( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token );
		if ( empty( $pdf['ok'] ) ) {
			if ( $this->is_auth_failure( $pdf ) && '' !== $this->restore_dossier_session( $dossier_id ) ) {
				$this->schedule_refund_retry( $order, $refund, SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-sessie is vernieuwd. De creditnota-PDF wordt opnieuw opgehaald zonder een tweede creditnota te maken.', 'bros-webshop-connector-for-octopus' ), 'credit_pdf_session_restored', 10 );
				return;
			}
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::PDF_GENERATE_FAILED, __( 'De creditnota bestaat in Octopus, maar de officiële PDF kon niet veilig worden opgehaald. Er wordt geen tweede creditnota gemaakt.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		if ( '' === $document_date ) {
			$readback = $this->invoices->get( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token );
			if ( ! empty( $readback['ok'] ) && ! empty( $readback['found'] ) && ! empty( $readback['invoice']['documentDate'] ) ) {
				$document_date = substr( (string) $readback['invoice']['documentDate'], 0, 10 );
			}
		}
		if ( '' === $document_date ) {
			$document_date = current_time( 'Y-m-d' );
		}

		$state = $this->state->get();
		$use_structured_name = ! array_key_exists( 'bros_document_naming_enabled', $state['meta'] ) || ! empty( $state['meta']['bros_document_naming_enabled'] );
		$filename = '';
		if ( $use_structured_name ) {
			$party = $this->settings->document_party_name();
			$filename = $this->naming->build_filename(
				array(
					'date'            => $document_date,
					'party'           => $party,
					'document_type'   => 'CRN',
					'document_number' => $journal_key . '-' . $document_nr,
					'amount'          => '-' . number_format( abs( (float) $refund->get_amount() ), 2, '.', '' ) . strtoupper( (string) $order->get_currency() ),
				)
			);
		}
		if ( '' === $filename ) {
			$filename = 'Octopus_Creditnota_' . sanitize_file_name( $journal_key . '-' . $document_nr ) . '.pdf';
		}

		$stored = $this->pdf_storage->store( $filename, $pdf['pdf_binary'] );
		if ( empty( $stored['ok'] ) ) {
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::PDF_STORE_FAILED, __( 'De creditnota bestaat in Octopus en de PDF werd ontvangen, maar WordPress kon het lokale testbestand niet opslaan.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$refund->update_meta_data( '_bros_octopus_free_credit_pdf_filename', sanitize_file_name( $stored['filename'] ) );
		$refund->update_meta_data( '_bros_octopus_free_credit_pdf_path', (string) $stored['path'] );
		$refund->delete_meta_data( '_bros_octopus_free_credit_pdf_url' );
		$refund->update_meta_data( '_bros_octopus_free_credit_pdf_ready_at', current_time( 'mysql', true ) );
		$refund->save();

		$order->update_meta_data( '_bros_octopus_free_credit_note_pdf_filename', sanitize_file_name( $stored['filename'] ) );
		$order->update_meta_data( '_bros_octopus_free_credit_note_pdf_path', (string) $stored['path'] );
		$order->delete_meta_data( '_bros_octopus_free_credit_note_pdf_url' );
		$order->save();
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$order->add_order_note( sprintf( __( 'B.R.O.S.: officiële Octopus-creditnota-PDF lokaal opgeslagen als “%s”.', 'bros-webshop-connector-for-octopus' ), $stored['filename'] ) );
	}

	private function maybe_bookthrough_credit_note( $order, $refund, $dossier_token ) {
		$status = strtoupper( (string) $refund->get_meta( '_bros_octopus_free_credit_bookthrough_status', true ) );
		/*
		 * 1.0.51-test fix (regression found while auditing 1.0.50-test): same
		 * gap as maybe_bookthrough() above. recover_credit_bookthrough_queue_entry()
		 * stores 'MANUAL_CONFIRMED_UNVERIFIED' on the REFUND's own
		 * '_bros_octopus_free_credit_bookthrough_status' (the exact field read into
		 * $status above) - never 'CREDIT_NOTE_MANUAL_CONFIRMED_UNVERIFIED',
		 * which that same route only ever writes to the parent ORDER's
		 * separate '_bros_octopus_free_status' field, not this one. Checking for
		 * that longer literal here would therefore never match anything; the
		 * value that must be checked is 'MANUAL_CONFIRMED_UNVERIFIED', exactly
		 * as PaidOrderProcessor itself writes it to this field.
		 */
		if ( in_array( $status, array( 'DOORGEBOEKT', 'MANUAL_CONFIRMED_UNVERIFIED' ), true ) ) {
			return;
		}

		$dossier_id  = absint( $refund->get_meta( '_bros_octopus_free_credit_dossier_id', true ) );
		$bookyear_id = absint( $refund->get_meta( '_bros_octopus_free_credit_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $refund->get_meta( '_bros_octopus_free_credit_journal', true ) ) );
		$document_nr = absint( $refund->get_meta( '_bros_octopus_free_credit_document_nr', true ) );

		if ( ! $this->gate->can_bookthrough_dossier( $dossier_id ) || ! TestDossierPolicy::is_allowed( $dossier_id ) || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 ) {
			$refund->update_meta_data( '_bros_octopus_free_credit_bookthrough_status', 'NIET DOORGEBOEKT' );
			$refund->save();
			$order->update_meta_data( '_bros_octopus_free_credit_note_bookthrough_status', 'NIET DOORGEBOEKT' );
			$order->save();
			return;
		}

		if ( 'EXACT' !== strtoupper( (string) $refund->get_meta( '_bros_octopus_free_credit_amount_readback_status', true ) ) ) {
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::INVOICE_AMOUNT_MISMATCH, __( 'De creditnota wordt niet doorgeboekt zolang de centcontrole met WooCommerce niet exact bevestigd is.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$queue_result = $this->bookthrough_queue->enqueue_refund( $order, $refund );
		if ( ! is_array( $queue_result ) || empty( $queue_result['queued'] ) ) {
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::BOOKTHROUGH_BATCH_BLOCKED, __( 'De creditnota kon niet veilig in de gebundelde doorboekwachtrij worden geplaatst.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}
		if ( empty( $queue_result['scheduled'] ) ) {
			$refund->update_meta_data( '_bros_octopus_free_credit_bookthrough_status', 'SCHEDULING REQUIRED' );
			$refund->save();
			$order->update_meta_data( '_bros_octopus_free_credit_note_bookthrough_status', 'SCHEDULING REQUIRED' );
			$order->save();
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::BOOKTHROUGH_BATCH_BLOCKED, __( 'The credit note is safely queued, but the automatic book-through batch could not be scheduled. No credit note was recreated or sent. Administrator action is required.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$refund->update_meta_data( '_bros_octopus_free_credit_bookthrough_status', 'WACHT OP BATCH' );
		$refund->update_meta_data( '_bros_octopus_free_credit_dms_status', 'WACHT OP BATCH' );
		$refund->update_meta_data( '_bros_octopus_free_credit_dms_mode', 'OCTOPUS_NATIVE_ATTACH_UBL' );
		$refund->save();

		$order->update_meta_data( '_bros_octopus_free_status', 'CREDIT_NOTE_WAITING_BATCH' );
		$order->update_meta_data( '_bros_octopus_free_credit_note_status', 'WACHT OP BATCH' );
		$order->update_meta_data( '_bros_octopus_free_credit_note_bookthrough_status', 'WACHT OP BATCH' );
		$order->update_meta_data( '_bros_octopus_free_credit_note_dms_status', 'WACHT OP BATCH' );
		$order->update_meta_data( '_bros_octopus_free_last_message', __( 'De Octopus-creditnota is aangemaakt en cent-voor-cent gecontroleerd. Ze wacht nu op de volgende gebundelde doorboekactie.', 'bros-webshop-connector-for-octopus' ) );
		$order->save();
	}

	/**
	 * 1.0.56-test: credit-note equivalent of maybe_send_via_octopus() below.
	 * ensure_credit_note_pipeline() previously ended right after book-through,
	 * so a correctly created and booked credit note was never sent - this is
	 * the fix for that gap. Reuses the exact same InvoiceService::send_invoice()
	 * call, SendResultClassifier interpretation and terminal/in-flight-status
	 * guards as the invoice flow, on refund-scoped meta (_bros_octopus_free_credit_
	 * send_*) so it can never collide with the invoice's own send state on the
	 * same order. Never creates a second credit note, never books again, never
	 * touches the relation, and never regenerates the reference (that only
	 * ever happens once, at credit-note creation time in resolve_invoice_
	 * reference()).
	 */
	private function maybe_send_credit_note_via_octopus( $order, $refund, $dossier_token ) {
		$customer_type = strtoupper( (string) $order->get_meta( '_bros_octopus_free_customer_type', true ) );
		if ( 'B2B' !== $customer_type ) {
			$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'NOT_APPLICABLE' );
			$refund->save();
			return;
		}

		if ( 'DOORGEBOEKT' !== strtoupper( (string) $refund->get_meta( '_bros_octopus_free_credit_bookthrough_status', true ) ) ) {
			$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'WAITING_BOOKTHROUGH' );
			$refund->save();
			return;
		}

		$send_status = strtoupper( (string) $refund->get_meta( '_bros_octopus_free_credit_send_status', true ) );
		if ( in_array( $send_status, array( 'DELIVERED_PEPPOL', 'DELIVERED_EMAIL' ), true ) ) {
			return;
		}
		if ( 'FAILED' === $send_status ) {
			return;
		}

		// Once a send request may have reached Octopus, only poll. Never
		// blindly re-submit - same rule as the invoice flow.
		if ( in_array( $send_status, array( 'SENDING', 'REQUESTED', 'REQUEST_UNCERTAIN', 'WAITING_DELIVERY' ), true ) ) {
			$this->poll_octopus_credit_delivery( $order, $refund, $dossier_token );
			return;
		}

		$dossier_id  = absint( $refund->get_meta( '_bros_octopus_free_credit_dossier_id', true ) );
		$bookyear_id = absint( $refund->get_meta( '_bros_octopus_free_credit_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $refund->get_meta( '_bros_octopus_free_credit_journal', true ) ) );
		$document_nr = absint( $refund->get_meta( '_bros_octopus_free_credit_document_nr', true ) );
		$from_mail   = sanitize_email( (string) get_option( 'admin_email', '' ) );

		if ( ! $this->order_uses_automatic_octopus_delivery( $order, $dossier_id ) || ! $this->gate->can_bookthrough_dossier( $dossier_id ) || ! TestDossierPolicy::is_allowed( $dossier_id ) || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 ) {
			return;
		}
		if ( '' === $from_mail || ! is_email( $from_mail ) ) {
			$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'FAILED' );
			$refund->save();
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::PEPPOL_FROM_EMAIL_INVALID, __( 'Octopus vereist een geldig afzender-e-mailadres voor de verzendopdracht. Controleer het WordPress-beheeradres; er is niets verzonden.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'SENDING' );
		$refund->update_meta_data( '_bros_octopus_free_credit_send_attempted_at', current_time( 'mysql', true ) );
		$refund->update_meta_data( '_bros_octopus_free_credit_send_from', $from_mail );
		$refund->save();

		$result = $this->invoices->send_invoice( $dossier_id, $bookyear_id, $journal_key, $document_nr, $from_mail, $dossier_token, false );

		// HTTP 401: safe to restore the session and schedule one normal pipeline
		// retry, same rule as the invoice flow.
		if ( $this->is_auth_failure( $result ) ) {
			$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'READY_RETRY' );
			$refund->save();
			if ( '' !== $this->restore_dossier_session( $dossier_id ) ) {
				$this->schedule_refund_retry( $order, $refund, SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-sessie verliep vóór de verzendopdracht voor de creditnota. De sessie is vernieuwd en de connector probeert de vervolgstap opnieuw.', 'bros-webshop-connector-for-octopus' ), 'credit_send_session_restored', 10 );
				return;
			}
			$this->tokens->clear_dossier_token();
			$this->refund_status( $order, $refund, 'AUTH_REQUIRED', SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-sessie verliep vóór de verzendopdracht voor de creditnota en kon niet automatisch worden hersteld. De creditnota bestaat en wordt niet opnieuw aangemaakt.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$method = isset( $result['send_method'] ) ? strtoupper( sanitize_text_field( (string) $result['send_method'] ) ) : 'NOT_SENT';
		$refund->update_meta_data( '_bros_octopus_free_credit_send_method', $method );
		$refund->update_meta_data( '_bros_octopus_free_credit_send_comment', isset( $result['message'] ) ? sanitize_text_field( (string) $result['message'] ) : '' );

		// Transport-level uncertainty: only poll delivery state, never re-issue
		// /invoices/send - same rule as the invoice flow.
		if ( ! empty( $result['uncertain'] ) ) {
			$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'REQUEST_UNCERTAIN' );
			$refund->save();
			$this->schedule_credit_delivery_poll( $order, $refund, 45 );
			return;
		}

		// A definitive, non-uncertain NOT_SENT outcome.
		if ( empty( $result['ok'] ) ) {
			$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'FAILED' );
			$refund->save();
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::PEPPOL_SEND_FAILED, __( 'Octopus heeft de creditnota niet verzonden. Controleer de relatiegegevens en Peppol/e-mailinstellingen voordat je opnieuw probeert.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		// Accepted: sendMethod is MAIL or PEPPOL. Written directly (not via
		// refund_status()) so this can carry its own order note, exactly
		// mirroring maybe_send_via_octopus()'s success path.
		$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'REQUESTED' );
		$refund->save();
		$order->update_meta_data( '_bros_octopus_free_status', 'CREDIT_NOTE_WAITING_DELIVERY' );
		$order->update_meta_data( '_bros_octopus_free_credit_note_status', 'WAITING_DELIVERY' );
		$order->update_meta_data( '_bros_octopus_free_last_message', 'PEPPOL' === $method
			? __( 'Octopus heeft de Peppol-verzending van de creditnota gestart. De connector wacht op de definitieve leveringsstatus.', 'bros-webshop-connector-for-octopus' )
			: __( 'Octopus heeft de creditnota via e-mail verzonden (geldige Peppol-fallback). De connector wacht op de definitieve leveringsstatus en zal niet opnieuw verzenden.', 'bros-webshop-connector-for-octopus' )
		);
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				__( 'B.R.O.S.: Octopus-verzending van creditnota gestart voor %1$s/%2$d via %3$s. De definitieve leveringsstatus wordt gecontroleerd zonder de verzendopdracht opnieuw uit te voeren.', 'bros-webshop-connector-for-octopus' ),
				$journal_key,
				$document_nr,
				$method
			)
		);
		$this->schedule_credit_delivery_poll( $order, $refund, 45 );
	}

	/** Credit-note equivalent of poll_octopus_delivery() below. */
	private function poll_octopus_credit_delivery( $order, $refund, $dossier_token ) {
		$dossier_id  = absint( $refund->get_meta( '_bros_octopus_free_credit_dossier_id', true ) );
		$bookyear_id = absint( $refund->get_meta( '_bros_octopus_free_credit_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $refund->get_meta( '_bros_octopus_free_credit_journal', true ) ) );
		$document_nr = absint( $refund->get_meta( '_bros_octopus_free_credit_document_nr', true ) );
		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 ) {
			return;
		}

		$result = $this->invoices->delivery_state( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token );

		if ( $this->is_auth_failure( $result ) ) {
			if ( '' !== $this->restore_dossier_session( $dossier_id ) ) {
				$this->schedule_credit_delivery_poll( $order, $refund, 30 );
				return;
			}
			$this->tokens->clear_dossier_token();
			$this->refund_status( $order, $refund, 'AUTH_REQUIRED', SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-sessie verliep tijdens de leveringscontrole van de creditnota. De creditnota wordt niet opnieuw verzonden.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}
		if ( empty( $result['ok'] ) ) {
			$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'WAITING_DELIVERY' );
			$refund->update_meta_data( '_bros_octopus_free_credit_delivery_comment', isset( $result['message'] ) ? sanitize_text_field( (string) $result['message'] ) : '' );
			$refund->save();
			$this->schedule_credit_delivery_poll( $order, $refund );
			return;
		}

		$delivery_state = isset( $result['delivery_state'] ) ? strtoupper( sanitize_text_field( (string) $result['delivery_state'] ) ) : 'NONE';
		$refund->update_meta_data( '_bros_octopus_free_credit_delivery_state', $delivery_state );
		$refund->update_meta_data( '_bros_octopus_free_credit_delivery_comment', isset( $result['message'] ) ? sanitize_text_field( (string) $result['message'] ) : '' );
		$refund->update_meta_data( '_bros_octopus_free_credit_delivery_checked_at', current_time( 'mysql', true ) );
		if ( ! empty( $result['delivery_at'] ) ) {
			$refund->update_meta_data( '_bros_octopus_free_credit_delivery_at', sanitize_text_field( (string) $result['delivery_at'] ) );
		}

		switch ( DeliveryStateClassifier::classify( $delivery_state ) ) {

			case DeliveryStateClassifier::DELIVERED:
				if ( 'PEPPOL_SEND_OK' === $delivery_state ) {
					$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'DELIVERED_PEPPOL' );
					$refund->save();
					$order->update_meta_data( '_bros_octopus_free_status', 'CREDIT_NOTE_PEPPOL_SENT' );
					// 1.0.58-test: keep the separate "Octopus-creditnota:" panel line
					// (OrderStatusBox, reads _bros_octopus_free_credit_note_status) in sync -
					// it previously froze at DOORGEBOEKT regardless of send/delivery progress.
					$order->update_meta_data( '_bros_octopus_free_credit_note_status', 'PEPPOL_SENT' );
					$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Creditnota succesvol via Peppol verzonden.', 'bros-webshop-connector-for-octopus' ) );
					$this->clear_credit_delivery_poll_state( $refund );
					$order->save();
					/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
					$order->add_order_note( sprintf( __( 'B.R.O.S.: Octopus bevestigt PEPPOL_SEND_OK voor creditnota %1$s/%2$d.', 'bros-webshop-connector-for-octopus' ), $journal_key, $document_nr ) );
					return;
				}
				// EMAILED / PRINTED_AND_EMAILED: valid, documented Peppol-first
				// fallback - never reported as a failure.
				$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'DELIVERED_EMAIL' );
				$refund->save();
				$order->update_meta_data( '_bros_octopus_free_status', 'CREDIT_NOTE_EMAIL_SENT' );
				$order->update_meta_data( '_bros_octopus_free_credit_note_status', 'EMAIL_SENT' );
				$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Creditnota verzonden via e-mail door Octopus.', 'bros-webshop-connector-for-octopus' ) );
				$this->clear_credit_delivery_poll_state( $refund );
				$order->save();
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				$order->add_order_note( sprintf( __( 'B.R.O.S.: Octopus bevestigt e-mailaflevering voor creditnota %1$s/%2$d.', 'bros-webshop-connector-for-octopus' ), $journal_key, $document_nr ) );
				return;

			case DeliveryStateClassifier::FAILED:
				$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'FAILED' );
				$this->clear_credit_delivery_poll_state( $refund );
				$refund->save();
				$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::PEPPOL_DELIVERY_FAILED, __( 'Octopus meldt dat de creditnotaverzending is mislukt. De connector verzendt niet blind opnieuw; controleer eerst de oorzaak in Octopus.', 'bros-webshop-connector-for-octopus' ) );
				return;

			case DeliveryStateClassifier::IN_PROGRESS:
				$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'WAITING_DELIVERY' );
				$refund->save();
				$order->update_meta_data( '_bros_octopus_free_status', 'CREDIT_NOTE_WAITING_DELIVERY' );
				$order->update_meta_data( '_bros_octopus_free_credit_note_status', 'WAITING_DELIVERY' );
				$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Peppol-verzending van de creditnota onderweg. De connector wacht op de definitieve leveringsstatus.', 'bros-webshop-connector-for-octopus' ) );
				$order->save();
				$this->schedule_credit_delivery_poll( $order, $refund );
				return;

			case DeliveryStateClassifier::NOT_YET_CONFIRMED:
				$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'WAITING_DELIVERY' );
				$refund->save();
				$order->update_meta_data( '_bros_octopus_free_status', 'CREDIT_NOTE_WAITING_DELIVERY' );
				$order->update_meta_data( '_bros_octopus_free_credit_note_status', 'WAITING_DELIVERY' );
				$order->update_meta_data( '_bros_octopus_free_last_message', __( 'De creditnota is bij Octopus in verwerking. De connector controleert later opnieuw zonder opnieuw te verzenden.', 'bros-webshop-connector-for-octopus' ) );
				$order->save();
				$this->schedule_credit_delivery_poll( $order, $refund );
				return;

			default: // Undocumented value - do not guess.
				$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'FAILED' );
				$this->clear_credit_delivery_poll_state( $refund );
				$refund->save();
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::PEPPOL_DELIVERY_UNCERTAIN, sprintf( __( 'Octopus gaf leveringsstatus "%s" terug voor de creditnota. De connector kan daar voor deze automatische verzendroute geen veilige eindconclusie uit trekken en verzendt niet opnieuw.', 'bros-webshop-connector-for-octopus' ), $delivery_state ) );
				return;
		}
	}

	/**
	 * Credit-note equivalent of schedule_delivery_poll() below. Reuses the
	 * existing bros_octopus_free_process_refund Action Scheduler hook (already
	 * registered in OrderEventSource and already used by schedule_refund_retry())
	 * instead of introducing a new scheduled hook.
	 */
	private function schedule_credit_delivery_poll( $order, $refund, $delay_override = 0 ) {
		if ( ! is_object( $order ) || ! is_object( $refund ) || ! method_exists( $refund, 'get_id' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$scheduled = absint( $refund->get_meta( '_bros_octopus_free_credit_delivery_poll_scheduled_at', true ) );
		if ( $scheduled > time() + 2 ) {
			return;
		}

		$count  = absint( $refund->get_meta( '_bros_octopus_free_credit_delivery_poll_count', true ) ) + 1;
		$delays = array( 45, 90, 180, 300, 600, 900, 1800, 3600 );
		if ( $count > count( $delays ) ) {
			$refund->update_meta_data( '_bros_octopus_free_credit_send_status', 'FAILED' );
			$refund->save();
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::PEPPOL_DELIVERY_UNCERTAIN, __( 'Verzendopdracht voor de creditnota werd door Octopus aanvaard, definitieve afleverstatus kon nog niet bevestigd worden. Controleer de Octopus Outbox voordat je handmatig ingrijpt; de creditnota wordt niet opnieuw verzonden.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$delay  = $delay_override > 0 ? absint( $delay_override ) : $delays[ $count - 1 ];
		$run_at = time() + max( 15, $delay );

		/*
		 * 1.0.58-test: schedule FIRST, verify the action_id, and only THEN
		 * persist poll_count/scheduled_at - never the other way round. The
		 * 1.0.56-test/1.0.57-test-diag investigation proved that writing this
		 * meta before confirming a real Action Scheduler action existed let a
		 * silently-skipped scheduling attempt look identical to a successful
		 * one, permanently freezing the credit note at WAITING_DELIVERY with
		 * no pending action anywhere.
		 *
		 * 1.0.60-test fix (proven live: order 47971/refund 47972/V1/6):
		 * $unique = true was removed again. This function is itself normally
		 * CALLED FROM WITHIN a currently-executing CREDIT_DELIVERY_POLL_HOOK
		 * action (poll_octopus_credit_delivery() rescheduling its own next
		 * run, including right after a 401 auth-recovery). Action Scheduler's
		 * own uniqueness check does not distinguish "a future pending action
		 * already exists" from "the action whose callback is calling me right
		 * now still exists" - it matched the latter and silently refused to
		 * schedule the next poll every time (log: "Failed to schedule the
		 * dedicated credit-note delivery poll action (or a duplicate already
		 * exists)", attempt=2), exactly reproducing the class of self-collision
		 * this dedicated hook was built to eliminate in the first place - just
		 * against itself instead of against bros_octopus_free_process_refund.
		 * Protection against a genuinely redundant duplicate is already
		 * provided above by the meta-based scheduled_at guard (this same
		 * function, called at most once per poll cycle) - the same, already
		 * proven-safe approach schedule_delivery_poll() (invoices) and
		 * schedule_refund_retry() use, neither of which has ever used
		 * Action Scheduler uniqueness.
		 */
		$action_id = as_schedule_single_action(
			$run_at,
			self::CREDIT_DELIVERY_POLL_HOOK,
			array( absint( $order->get_id() ), absint( $refund->get_id() ) ),
			'bros-octopus-free'
		);

		if ( absint( $action_id ) <= 0 ) {
			// Nothing was actually planned - a genuine scheduling failure, or
			// (harmlessly) a duplicate that Action Scheduler itself refused
			// because one is already pending. Either way, scheduled_at/
			// poll_count are deliberately left untouched: they must never
			// claim a poll is coming when none was just confirmed.
			$this->logger->warning(
				'Failed to schedule the dedicated credit-note delivery poll action (or a duplicate already exists).',
				array(
					'order_id'  => absint( $order->get_id() ),
					'refund_id' => absint( $refund->get_id() ),
					'hook'      => self::CREDIT_DELIVERY_POLL_HOOK,
					'run_at'    => $run_at,
					'attempt'   => $count,
				)
			);
			return;
		}

		$refund->update_meta_data( '_bros_octopus_free_credit_delivery_poll_count', $count );
		$refund->update_meta_data( '_bros_octopus_free_credit_delivery_poll_scheduled_at', $run_at );
		$refund->save();
	}

	/**
	 * 1.0.58-test: sole callback for CREDIT_DELIVERY_POLL_HOOK, registered in
	 * OrderEventSource. Deliberately the ONLY entry point for that hook, and
	 * deliberately narrow: loads the order/refund, reads the credit note's
	 * already-stored identity, and delegates straight to the existing
	 * poll_octopus_credit_delivery() (read-only Octopus call + classification
	 * + status/meta update +, if still not terminal, re-scheduling itself via
	 * schedule_credit_delivery_poll() above - now always back onto this same
	 * dedicated hook, never onto bros_octopus_free_process_refund).
	 *
	 * Never reachable from here: process_refund(), ensure_credit_note_pipeline(),
	 * maybe_send_credit_note_via_octopus(), maybe_bookthrough_credit_note(),
	 * send_invoice(), invoices->create(), book_through(), any relation write,
	 * or resolve_invoice_reference(). A credit note that is already terminal
	 * (DELIVERED_PEPPOL/DELIVERED_EMAIL/FAILED/NOT_APPLICABLE) is left alone
	 * immediately - no Octopus call, no rescheduling.
	 */
	public function process_credit_delivery_poll( $order_id, $refund_id ) {
		$order  = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : false;
		$refund = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $refund_id ) ) : false;
		if ( ! $order || ! $refund || ! is_a( $refund, 'WC_Order_Refund' ) || absint( $refund->get_parent_id() ) !== absint( $order->get_id() ) ) {
			return;
		}

		$send_status = strtoupper( (string) $refund->get_meta( '_bros_octopus_free_credit_send_status', true ) );
		if ( in_array( $send_status, array( 'DELIVERED_PEPPOL', 'DELIVERED_EMAIL', 'FAILED', 'NOT_APPLICABLE' ), true ) ) {
			return;
		}

		$dossier_id = absint( $refund->get_meta( '_bros_octopus_free_credit_dossier_id', true ) );
		if ( $dossier_id <= 0 ) {
			return;
		}

		$dossier_token = $this->tokens->get_dossier_token();
		if ( '' === $dossier_token ) {
			$dossier_token = $this->restore_dossier_session( $dossier_id );
		}
		if ( '' === $dossier_token ) {
			$this->refund_status( $order, $refund, 'AUTH_REQUIRED', SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-sessie kon niet automatisch worden hersteld voor de leveringscontrole van de creditnota. De creditnota wordt niet opnieuw verzonden.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$this->poll_octopus_credit_delivery( $order, $refund, $dossier_token );
	}

	private function clear_credit_delivery_poll_state( $refund ) {
		$refund->delete_meta_data( '_bros_octopus_free_credit_delivery_poll_count' );
		$refund->delete_meta_data( '_bros_octopus_free_credit_delivery_poll_scheduled_at' );
	}

	private function invoice_date_for_refund( $refund, array $meta, $bookyear_id ) {
		$date_obj = method_exists( $refund, 'get_date_created' ) ? $refund->get_date_created() : false;
		$refund_date = $date_obj ? $date_obj->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
		$bookyear = null;
		$bookyears = isset( $meta['octopus_bookyears'] ) && is_array( $meta['octopus_bookyears'] ) ? $meta['octopus_bookyears'] : array();
		foreach ( $bookyears as $candidate ) {
			if ( is_array( $candidate ) && isset( $candidate['id'] ) && absint( $candidate['id'] ) === absint( $bookyear_id ) ) {
				$bookyear = $candidate;
				break;
			}
		}
		if ( ! is_array( $bookyear ) || empty( $bookyear['start_date'] ) || empty( $bookyear['end_date'] ) ) {
			return array( 'ok' => false, 'message' => __( 'De geselecteerde Octopus-boekjaarperiode is niet volledig beschikbaar voor de creditnota.', 'bros-webshop-connector-for-octopus' ) );
		}

		$start = substr( (string) $bookyear['start_date'], 0, 10 );
		$end   = substr( (string) $bookyear['end_date'], 0, 10 );
		$target_date = $refund_date;
		$substituted = false;
		if ( $refund_date < $start || $refund_date > $end ) {
			if ( RuntimeGate::DEVELOPMENT_DOSSIER_ID !== $this->gate->selected_dossier_id() ) {
				return array( 'ok' => false, 'message' => __( 'De refunddatum valt buiten het actieve Octopus-boekjaar. Kies het juiste boekjaar voordat de creditnota wordt aangemaakt.', 'bros-webshop-connector-for-octopus' ) );
			}
			$target_date = $end;
			$substituted = true;
		}

		$periods = isset( $bookyear['periods'] ) && is_array( $bookyear['periods'] ) ? $bookyear['periods'] : array();
		foreach ( $periods as $period ) {
			if ( ! is_array( $period ) || empty( $period['number'] ) || empty( $period['start_date'] ) || empty( $period['end_date'] ) ) {
				continue;
			}
			$pstart = substr( (string) $period['start_date'], 0, 10 );
			$pend   = substr( (string) $period['end_date'], 0, 10 );
			if ( $target_date >= $pstart && $target_date <= $pend ) {
				return array(
					'ok' => true,
					'date' => $target_date,
					'period_nr' => absint( $period['number'] ),
					'substituted' => $substituted,
					'original_date' => $refund_date,
					'period_source' => 'octopus',
				);
			}
		}
		if ( ! empty( $periods ) ) {
			return array( 'ok' => false, 'message' => __( 'Octopus gaf boekjaarperiodes terug, maar geen enkele periode bevat de creditnotadatum.', 'bros-webshop-connector-for-octopus' ) );
		}

		return array(
			'ok' => true,
			'date' => $target_date,
			'period_nr' => (int) str_replace( '-', '', substr( $target_date, 0, 7 ) ),
			'substituted' => $substituted,
			'original_date' => $refund_date,
			'period_source' => 'upgrade-fallback',
		);
	}

	private function schedule_refund_retry( $order, $refund, $code, $message, $reason, $delay_override = 0 ) {
		if ( ! is_object( $order ) || ! is_object( $refund ) || ! function_exists( 'as_schedule_single_action' ) ) {
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', $code, $message );
			return;
		}
		$scheduled = absint( $refund->get_meta( '_bros_octopus_free_credit_retry_scheduled_at', true ) );
		if ( $scheduled > time() + 2 ) {
			return;
		}
		$attempt = absint( $refund->get_meta( '_bros_octopus_free_credit_retry_count', true ) ) + 1;
		$delays = array( 60, 300, 900, 1800, 3600, 7200 );
		if ( $attempt > count( $delays ) ) {
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', $code, __( 'Automatische herpogingen voor deze creditnota hebben niet geholpen. Controleer WooCommerce en Octopus vóór handmatig ingrijpen.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}
		$delay  = $delay_override > 0 ? absint( $delay_override ) : $delays[ $attempt - 1 ];
		$run_at = time() + max( 5, $delay );
		$refund->update_meta_data( '_bros_octopus_free_credit_retry_count', $attempt );
		$refund->update_meta_data( '_bros_octopus_free_credit_retry_reason', sanitize_key( (string) $reason ) );
		$refund->update_meta_data( '_bros_octopus_free_credit_retry_scheduled_at', $run_at );
		$refund->save();
		as_schedule_single_action( $run_at, 'bros_octopus_free_process_refund', array( absint( $order->get_id() ), absint( $refund->get_id() ) ), 'bros-octopus-free' );
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$this->refund_status( $order, $refund, 'RETRY_REQUIRED', $code, sprintf( __( '%1$s Automatische creditnota-poging %2$d is ingepland over ongeveer %3$d seconden.', 'bros-webshop-connector-for-octopus' ), wp_strip_all_tags( $message ), $attempt, max( 5, $delay ) ), 1 === $attempt );
	}

	/**
	 * A credit note exists, but Octopus did not explicitly confirm book-through.
	 * This is a self-service accounting step, not a connector crash: stop automatic
	 * retries, keep the existing queue identity, and guide the administrator to
	 * execute F12 in Octopus before one explicit re-check.
	 */
	private function refund_manual_bookthrough_required( $order, $refund, $code, $message ) {
		$now = current_time( 'mysql', true );
		if ( is_object( $refund ) && method_exists( $refund, 'update_meta_data' ) ) {
			$refund->update_meta_data( '_bros_octopus_free_credit_status', 'MANUAL_BOOKTHROUGH_REQUIRED' );
			$refund->update_meta_data( '_bros_octopus_free_credit_bookthrough_status', 'MANUAL_BOOKTHROUGH_REQUIRED' );
			$refund->update_meta_data( '_bros_octopus_free_credit_support_code', sanitize_text_field( $code ) );
			$refund->update_meta_data( '_bros_octopus_free_credit_last_message', sanitize_text_field( wp_strip_all_tags( $message ) ) );
			$refund->update_meta_data( '_bros_octopus_free_credit_last_attempt_at', $now );
			$refund->save();
		}
		if ( is_object( $order ) && method_exists( $order, 'update_meta_data' ) ) {
			$order->update_meta_data( '_bros_octopus_free_status', 'CREDIT_NOTE_MANUAL_BOOKTHROUGH_REQUIRED' );
			$order->update_meta_data( '_bros_octopus_free_credit_note_status', 'MANUAL_BOOKTHROUGH_REQUIRED' );
			$order->update_meta_data( '_bros_octopus_free_credit_note_bookthrough_status', 'MANUAL_BOOKTHROUGH_REQUIRED' );
			$order->delete_meta_data( '_bros_octopus_free_support_code' );
			$order->update_meta_data( '_bros_octopus_free_last_message', sanitize_text_field( wp_strip_all_tags( $message ) ) );
			$order->update_meta_data( '_bros_octopus_free_last_attempt_at', $now );
			$order->save();
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$order->add_order_note( sprintf( __( 'B.R.O.S.: creditnota wacht op handmatige doorboeking in Octopus. Bestaande creditnota behouden, supportcode %s. Na Uitvoeren (F12) kan de beheerder in WooCommerce opnieuw controleren.', 'bros-webshop-connector-for-octopus' ), sanitize_text_field( $code ) ) );
		}
		$this->logger->warning( 'Octopus credit-note book-through requires self-service confirmation.', array( 'order_id' => is_object( $order ) ? $order->get_id() : 0, 'refund_id' => is_object( $refund ) ? $refund->get_id() : 0, 'support_code' => sanitize_text_field( $code ) ) );
	}

	private function refund_status( $order, $refund, $status, $code, $message, $add_note = true ) {
		$status = strtoupper( sanitize_key( (string) $status ) );
		if ( is_object( $refund ) && method_exists( $refund, 'update_meta_data' ) ) {
			$refund->update_meta_data( '_bros_octopus_free_credit_status', $status );
			$refund->update_meta_data( '_bros_octopus_free_credit_support_code', sanitize_text_field( $code ) );
			$refund->update_meta_data( '_bros_octopus_free_credit_last_message', sanitize_text_field( wp_strip_all_tags( $message ) ) );
			$refund->update_meta_data( '_bros_octopus_free_credit_last_attempt_at', current_time( 'mysql', true ) );
			$refund->save();
		}
		if ( is_object( $order ) && method_exists( $order, 'update_meta_data' ) ) {
			$order->update_meta_data( '_bros_octopus_free_status', 'CREDIT_NOTE_' . $status );
			$order->update_meta_data( '_bros_octopus_free_credit_note_status', $status );
			$order->update_meta_data( '_bros_octopus_free_support_code', sanitize_text_field( $code ) );
			$order->update_meta_data( '_bros_octopus_free_last_message', sanitize_text_field( wp_strip_all_tags( $message ) ) );
			$order->update_meta_data( '_bros_octopus_free_last_attempt_at', current_time( 'mysql', true ) );
			$order->save();
			if ( $add_note ) {
				$order->add_order_note( sprintf( 'B.R.O.S. Octopus creditnota [%1$s]: %2$s', $code, wp_strip_all_tags( $message ) ) );
			}
		}
		$this->logger->warning( 'WooCommerce refund/Octopus credit-note processing stopped or delayed.', array( 'order_id' => is_object( $order ) ? $order->get_id() : 0, 'refund_id' => is_object( $refund ) ? $refund->get_id() : 0, 'status' => $status, 'support_code' => $code ) );
	}

	private function mark_credit_duplicate_guard_hit( $order, $refund ) {
		$count = absint( $refund->get_meta( '_bros_octopus_free_credit_duplicate_guard_hits', true ) ) + 1;
		$refund->update_meta_data( '_bros_octopus_free_credit_duplicate_guard_hits', $count );
		$refund->update_meta_data( '_bros_octopus_free_credit_duplicate_guard_last_at', current_time( 'mysql', true ) );
		$refund->save();
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$order->add_order_note( sprintf( __( 'B.R.O.S. creditnota duplicate guard: WooCommerce-refund #%1$d is al gekoppeld aan Octopus %2$s/%3$d. Geen tweede creditnota aangemaakt (controle #%4$d).', 'bros-webshop-connector-for-octopus' ), $refund->get_id(), $refund->get_meta( '_bros_octopus_free_credit_journal', true ), absint( $refund->get_meta( '_bros_octopus_free_credit_document_nr', true ) ), $count ) );
	}

	private function resolve_relation( $order, $dossier_id, $dossier_token ) {
		$identity_override = $this->relation_identity_override( $order, $dossier_id, $dossier_token );
		if ( empty( $identity_override['ok'] ) ) {
			return $this->relation_service_fault( isset( $identity_override['lookup'] ) && is_array( $identity_override['lookup'] ) ? $identity_override['lookup'] : array(), __( 'De eerder herstelde klantkoppeling kon niet veilig opnieuw worden gecontroleerd.', 'bros-webshop-connector-for-octopus' ) );
		}
		if ( ! empty( $identity_override['relation_id'] ) ) {
			return array( 'ok' => true, 'relation_id' => (int) $identity_override['relation_id'], 'created' => false, 'identity_override' => true );
		}

		if ( 'yes' === (string) $order->get_meta( '_bros_octopus_free_relation_repair_requested', true ) ) {
			return $this->resolve_relation_repair( $order, $dossier_id, $dossier_token );
		}

		$external_id = $this->external_relation_id( $order );
		$by_external = $this->relations->find_by_external_id( $dossier_id, $external_id, $dossier_token );
		if ( empty( $by_external['ok'] ) ) {
			return $this->relation_service_fault( $by_external, __( 'De B.R.O.S.-klantkoppeling kon niet veilig in Octopus worden opgezocht.', 'bros-webshop-connector-for-octopus' ) );
		}
		if ( ! empty( $by_external['ambiguous'] ) ) {
			return $this->relation_error( SupportCode::RELATION_AMBIGUOUS, __( 'Meerdere Octopus-relaties hebben dezelfde externe B.R.O.S.-sleutel. Er wordt niets gewijzigd.', 'bros-webshop-connector-for-octopus' ) );
		}

		$external_mismatch = array();
		if ( ! empty( $by_external['found'] ) && ! empty( $by_external['relation_id'] ) ) {
			$match = $this->relation_matches_order( isset( $by_external['relation'] ) && is_array( $by_external['relation'] ) ? $by_external['relation'] : array(), $order );
			if ( ! empty( $match['matches'] ) ) {
				return array( 'ok' => true, 'relation_id' => (int) $by_external['relation_id'], 'created' => false );
			}
			$external_mismatch = isset( $match['mismatches'] ) && is_array( $match['mismatches'] ) ? $match['mismatches'] : array();
		}

		/*
		 * RC24 migratiepad:
		 * oude versies gebruikten customer:<id> als primaire externe sleutel.
		 * Vanaf RC24 primeert de actuele fiscale/facturatie-identiteit.
		 * Een oude relatie wordt alleen hergebruikt als ze volledig overeenkomt.
		 * Een afwijkende legacy-koppeling blokkeert een nieuwe fiscale identiteit
		 * niet meer automatisch.
		 */
		if ( empty( $by_external['found'] ) ) {
			$legacy_external_id = $this->legacy_external_relation_id( $order );
			if ( $legacy_external_id !== $external_id ) {
				$legacy = $this->relations->find_by_external_id( $dossier_id, $legacy_external_id, $dossier_token );
				if ( empty( $legacy['ok'] ) ) {
					return $this->relation_service_fault( $legacy, __( 'De bestaande B.R.O.S.-klantkoppeling kon tijdens de migratie niet veilig worden gecontroleerd.', 'bros-webshop-connector-for-octopus' ) );
				}
				if ( ! empty( $legacy['ambiguous'] ) ) {
					return $this->relation_error( SupportCode::RELATION_AMBIGUOUS, __( 'Meerdere Octopus-relaties gebruiken dezelfde oude B.R.O.S.-klantsleutel. De connector kiest niet automatisch.', 'bros-webshop-connector-for-octopus' ) );
				}
				if ( ! empty( $legacy['found'] ) && ! empty( $legacy['relation_id'] ) ) {
					$legacy_match = $this->relation_matches_order( isset( $legacy['relation'] ) && is_array( $legacy['relation'] ) ? $legacy['relation'] : array(), $order );
					if ( ! empty( $legacy_match['matches'] ) ) {
						$legacy_relation_id = (int) $legacy['relation_id'];
						$this->store_relation_identity_override( $order, $dossier_id, $legacy_relation_id, $legacy_external_id, 'LEGACY_EXTERNAL_KEY' );
						return array( 'ok' => true, 'relation_id' => $legacy_relation_id, 'created' => false, 'legacy_migrated' => true );
					}
				}
			}
		}


		$vat_nr = $this->vat_number( $order );
		if ( '' !== $vat_nr ) {
			$by_vat = $this->relations->find_by_vat_nr( $dossier_id, $vat_nr, $dossier_token );
			if ( empty( $by_vat['ok'] ) ) {
				return $this->relation_service_fault( $by_vat, __( 'De bestaande Octopus-klant kon niet veilig op btw-nummer worden gecontroleerd.', 'bros-webshop-connector-for-octopus' ) );
			}
			if ( ! empty( $by_vat['ambiguous'] ) ) {
				return $this->relation_error( SupportCode::RELATION_AMBIGUOUS, __( 'Meerdere Octopus-relaties hebben hetzelfde btw-nummer. De connector kiest niet automatisch.', 'bros-webshop-connector-for-octopus' ) );
			}
			if ( ! empty( $by_vat['found'] ) && ! empty( $by_vat['relation_id'] ) ) {
				return array( 'ok' => true, 'relation_id' => (int) $by_vat['relation_id'], 'created' => false );
			}
		}

		if ( ! empty( $external_mismatch ) ) {
			// v0.5.40: do not force an administrator to convert the WooCommerce
			// order to Guest merely because an old account->Octopus external key no
			// longer describes the CURRENT billing identity. Ignore the stale
			// candidate and perform one independent name lookup. We only recover when
			// exactly one returned relation matches every comparable current billing
			// field. Ambiguous or partial matches still fail closed with REL-207.
			$recovery_name = trim( (string) $order->get_billing_company() );
			if ( '' === $recovery_name ) {
				$recovery_name = trim( (string) $order->get_billing_first_name() . ' ' . (string) $order->get_billing_last_name() );
			}
			if ( '' !== $recovery_name ) {
				$candidates = $this->relations->find_candidates_by_name( $dossier_id, $recovery_name, $dossier_token );
				if ( empty( $candidates['ok'] ) ) {
					return $this->relation_service_fault( $candidates, __( 'De connector kon de alternatieve relatiecontrole niet veilig afronden.', 'bros-webshop-connector-for-octopus' ) );
				}
				$strong_matches = array();
				foreach ( isset( $candidates['relations'] ) && is_array( $candidates['relations'] ) ? $candidates['relations'] : array() as $candidate ) {
					if ( ! is_array( $candidate ) ) {
						continue;
					}
					$identity_match = $this->relation_matches_order( $candidate, $order );
					if ( ! empty( $identity_match['matches'] ) ) {
						$relation_id = isset( $candidate['relationIdentificationServiceData']['relationKey']['id'] ) ? absint( $candidate['relationIdentificationServiceData']['relationKey']['id'] ) : 0;
						if ( $relation_id > 0 ) {
							$strong_matches[ $relation_id ] = $candidate;
						}
					}
				}
				if ( 1 === count( $strong_matches ) ) {
					$relation_id = (int) array_key_first( $strong_matches );
					$order->update_meta_data( '_bros_octopus_free_relation_recovered_id', $relation_id );
					$order->update_meta_data( '_bros_octopus_free_relation_recovery_method', 'CURRENT_BILLING_STRONG_MATCH' );
					$order->update_meta_data( '_bros_octopus_free_relation_recovery_at', current_time( 'mysql', true ) );
					$order->save();
					/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
					$order->add_order_note( sprintf( __( 'B.R.O.S. relatiecontrole: een verouderde WooCommerce→Octopus-koppeling week af van deze bestelling. De connector vond op basis van de actuele facturatiegegevens exact één veilige Octopus-relatie (ID %d) en gebruikte die voor deze order. De oude accountkoppeling in Octopus is niet automatisch overschreven.', 'bros-webshop-connector-for-octopus' ), $relation_id ) );
					return array( 'ok' => true, 'relation_id' => $relation_id, 'created' => false, 'recovered' => true );
				}
				if ( count( $strong_matches ) > 1 ) {
					return $this->relation_error( SupportCode::RELATION_AMBIGUOUS, __( 'De oude WooCommerce→Octopus-koppeling wijkt af en de alternatieve controle vond meerdere volledig passende relaties. De connector kiest niet automatisch.', 'bros-webshop-connector-for-octopus' ) );
				}
			}

			return $this->relation_error(
				SupportCode::RELATION_IDENTITY_MISMATCH,
				sprintf(
					/* translators: %s: comma-separated billing fields that differ. */
					__( 'De bestaande Octopus-relatie die aan deze WooCommerce-klant is gekoppeld komt niet meer overeen met de actuele facturatiegegevens van deze order. Afwijkend: %s. Ook de onafhankelijke controle vond geen unieke volledig passende relatie. Er wordt geen factuur op een mogelijk verkeerde klant geboekt.', 'bros-webshop-connector-for-octopus' ),
					implode( ', ', array_map( 'sanitize_text_field', $external_mismatch ) )
				)
			);
		}

		$payload = $this->relation_payload( $order, $external_id, $vat_nr );
		$created = $this->relations->create( $dossier_id, $payload, $dossier_token );
		if ( empty( $created['ok'] ) && empty( $created['uncertain'] ) ) {
			// A rejected write may itself be an expired dossier session (HTTP 401)
			// or a temporary technical error rather than a genuine relation
			// rejection. Route authentication and retryable faults to the correct
			// outcome so an auth problem is never shown as a relation problem.
			$create_fault = isset( $created['fault'] ) ? (string) $created['fault'] : '';
			if ( 'auth' === $create_fault || 'retry' === $create_fault ) {
				return $this->relation_service_fault( $created, '' );
			}
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			return $this->relation_error( SupportCode::RELATION_CREATE_FAILED, sprintf( __( 'Octopus heeft het aanmaken van de testklant geweigerd (HTTP %d).', 'bros-webshop-connector-for-octopus' ), (int) $created['status'] ) );
		}

		// Always verify via our stable external id. This also safely recovers a
		// timeout in which Octopus may already have created the relation.
		$verified = $this->relations->find_by_external_id( $dossier_id, $external_id, $dossier_token );
		if ( ! empty( $verified['ok'] ) && ! empty( $verified['found'] ) && ! empty( $verified['relation_id'] ) ) {
			return array( 'ok' => true, 'relation_id' => (int) $verified['relation_id'], 'created' => true );
		}

		// The verify read itself may have hit an expired session; surface that as
		// an auth outcome instead of a misleading create-uncertain relation error.
		if ( ! empty( $verified ) && empty( $verified['ok'] ) && isset( $verified['fault'] ) && 'auth' === $verified['fault'] ) {
			return $this->relation_service_fault( $verified, '' );
		}

		return $this->relation_error( ! empty( $created['uncertain'] ) ? SupportCode::RELATION_CREATE_UNCERTAIN : SupportCode::RELATION_CREATE_FAILED, __( 'Octopus kon de klant na de schrijfactie niet eenduidig terugvinden. Er wordt geen factuur aangemaakt.', 'bros-webshop-connector-for-octopus' ) );
	}

	/**
	 * Explicit self-service recovery for REL-207.
	 *
	 * The administrator confirms that the billing identity on this WooCommerce
	 * order is the identity that must be invoiced. B.R.O.S. then performs one
	 * conservative independent Octopus lookup. An exact unique identity match is
	 * reused; otherwise a new relation is created with a deterministic repair
	 * external key that cannot collide with the stale WooCommerce-account key.
	 * Existing Octopus relations are never overwritten.
	 */
	private function resolve_relation_repair( $order, $dossier_id, $dossier_token ) {
		$repair_name = trim( (string) $order->get_billing_company() );
		if ( '' === $repair_name ) {
			$repair_name = trim( (string) $order->get_billing_first_name() . ' ' . (string) $order->get_billing_last_name() );
		}

		if ( '' !== $repair_name ) {
			$candidates = $this->relations->find_candidates_by_name( $dossier_id, $repair_name, $dossier_token );
			if ( empty( $candidates['ok'] ) ) {
				return $this->relation_service_fault( $candidates, __( 'De klantkoppeling kon tijdens het herstel niet veilig opnieuw worden gecontroleerd.', 'bros-webshop-connector-for-octopus' ) );
			}

			$strong_matches = array();
			foreach ( isset( $candidates['relations'] ) && is_array( $candidates['relations'] ) ? $candidates['relations'] : array() as $candidate ) {
				if ( ! is_array( $candidate ) ) {
					continue;
				}
				$identity_match = $this->relation_matches_order( $candidate, $order );
				if ( empty( $identity_match['matches'] ) ) {
					continue;
				}
				$relation_id = isset( $candidate['relationIdentificationServiceData']['relationKey']['id'] ) ? absint( $candidate['relationIdentificationServiceData']['relationKey']['id'] ) : 0;
				if ( $relation_id > 0 ) {
					$strong_matches[ $relation_id ] = $candidate;
				}
			}

			if ( 1 === count( $strong_matches ) ) {
				$relation_id       = (int) array_key_first( $strong_matches );
				$matched_relation  = reset( $strong_matches );
				$matched_external  = is_array( $matched_relation ) && isset( $matched_relation['relationIdentificationServiceData']['externalRelationId'] ) ? absint( $matched_relation['relationIdentificationServiceData']['externalRelationId'] ) : 0;
				$this->store_relation_identity_override( $order, $dossier_id, $relation_id, $matched_external, 'EXACT_EXISTING_RELATION' );
				$this->finish_relation_repair( $order, $relation_id, false );
				return array( 'ok' => true, 'relation_id' => $relation_id, 'created' => false, 'repaired' => true );
			}

			if ( count( $strong_matches ) > 1 ) {
				return $this->relation_error( SupportCode::RELATION_AMBIGUOUS, __( 'Het herstel vond meerdere Octopus-relaties die exact bij de actuele facturatiegegevens passen. B.R.O.S. kiest niet automatisch.', 'bros-webshop-connector-for-octopus' ) );
			}
		}

		$vat_nr = $this->vat_number( $order );
		$identity_hash = $this->relation_identity_fingerprint( $order );
		$external_id = $this->repair_external_relation_id( $dossier_id, $identity_hash, 0 );

		// Extremely unlikely hash collision: try a few deterministic alternatives
		// before allowing any relation write.
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$external_id = $this->repair_external_relation_id( $dossier_id, $identity_hash, $attempt );
			$existing = $this->relations->find_by_external_id( $dossier_id, $external_id, $dossier_token );
			if ( empty( $existing['ok'] ) ) {
				return $this->relation_service_fault( $existing, __( 'De herstelcode kon niet veilig tegen Octopus worden gecontroleerd.', 'bros-webshop-connector-for-octopus' ) );
			}
			if ( empty( $existing['found'] ) ) {
				break;
			}
			$match = $this->relation_matches_order( isset( $existing['relation'] ) && is_array( $existing['relation'] ) ? $existing['relation'] : array(), $order );
			if ( ! empty( $match['matches'] ) && ! empty( $existing['relation_id'] ) ) {
				$relation_id = (int) $existing['relation_id'];
				$this->store_relation_identity_override( $order, $dossier_id, $relation_id, $external_id, 'REPAIR_EXTERNAL_KEY' );
				$this->finish_relation_repair( $order, $relation_id, false );
				return array( 'ok' => true, 'relation_id' => $relation_id, 'created' => false, 'repaired' => true );
			}
			$external_id = 0;
		}

		if ( $external_id <= 0 ) {
			return $this->relation_error( SupportCode::RELATION_AMBIGUOUS, __( 'B.R.O.S. kon geen unieke veilige herstelcode voor deze klantidentiteit bepalen. Er is niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ) );
		}

		$payload = $this->relation_payload( $order, $external_id, $vat_nr );
		$created = $this->relations->create( $dossier_id, $payload, $dossier_token );
		if ( empty( $created['ok'] ) && empty( $created['uncertain'] ) ) {
			$create_fault = isset( $created['fault'] ) ? (string) $created['fault'] : '';
			if ( 'auth' === $create_fault || 'retry' === $create_fault ) {
				return $this->relation_service_fault( $created, '' );
			}
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			return $this->relation_error( SupportCode::RELATION_CREATE_FAILED, sprintf( __( 'Octopus heeft het aanmaken van de herstelde klantrelatie geweigerd (HTTP %d).', 'bros-webshop-connector-for-octopus' ), (int) $created['status'] ) );
		}

		$verified = $this->relations->find_by_external_id( $dossier_id, $external_id, $dossier_token );
		if ( ! empty( $verified['ok'] ) && ! empty( $verified['found'] ) && ! empty( $verified['relation_id'] ) ) {
			$relation_id = (int) $verified['relation_id'];
			$match = $this->relation_matches_order( isset( $verified['relation'] ) && is_array( $verified['relation'] ) ? $verified['relation'] : array(), $order );
			if ( empty( $match['matches'] ) ) {
				return $this->relation_error( SupportCode::RELATION_IDENTITY_MISMATCH, __( 'Octopus gaf na het herstel een relatie terug die niet exact overeenkomt met de actuele facturatiegegevens. Er wordt geen factuur aangemaakt.', 'bros-webshop-connector-for-octopus' ) );
			}
			$this->store_relation_identity_override( $order, $dossier_id, $relation_id, $external_id, 'CREATED_BY_SELF_SERVICE_REPAIR' );
			$this->finish_relation_repair( $order, $relation_id, true );
			return array( 'ok' => true, 'relation_id' => $relation_id, 'created' => true, 'repaired' => true );
		}

		if ( ! empty( $verified ) && empty( $verified['ok'] ) && isset( $verified['fault'] ) && 'auth' === $verified['fault'] ) {
			return $this->relation_service_fault( $verified, '' );
		}

		return $this->relation_error( ! empty( $created['uncertain'] ) ? SupportCode::RELATION_CREATE_UNCERTAIN : SupportCode::RELATION_CREATE_FAILED, __( 'De herstelde Octopus-relatie kon na de schrijfactie niet eenduidig worden bevestigd. Er wordt geen factuur aangemaakt.', 'bros-webshop-connector-for-octopus' ) );
	}

	private function relation_identity_fingerprint( $order ) {
		$name = trim( (string) $order->get_billing_company() );
		if ( '' === $name ) {
			$name = trim( (string) $order->get_billing_first_name() . ' ' . (string) $order->get_billing_last_name() );
		}
		$parts = array(
			'name'     => $this->normalize_relation_value( 'naam', $name ),
			'email'    => $this->normalize_relation_value( 'e-mail', (string) $order->get_billing_email() ),
			'country'  => $this->normalize_relation_value( 'land', (string) $order->get_billing_country() ),
			'postcode' => $this->normalize_relation_value( 'postcode', (string) $order->get_billing_postcode() ),
			'city'     => $this->normalize_relation_value( 'plaats', (string) $order->get_billing_city() ),
			'address'  => $this->normalize_relation_value( 'adres', trim( (string) $order->get_billing_address_1() . ' ' . (string) $order->get_billing_address_2() ) ),
			'vat'      => strtoupper( (string) $this->vat_number( $order ) ),
		);
		return hash( 'sha256', wp_json_encode( $parts ) );
	}

	private function relation_identity_option_name( $order, $dossier_id ) {
		$fingerprint = $this->relation_identity_fingerprint( $order );
		return 'bros_octopus_free_rel_identity_' . substr( hash( 'sha256', home_url( '/' ) . '|' . absint( $dossier_id ) . '|' . $fingerprint ), 0, 40 );
	}

	private function relation_identity_override( $order, $dossier_id, $dossier_token ) {
		$option = $this->relation_identity_option_name( $order, $dossier_id );
		$record = get_option( $option, array() );
		$relation_id = is_array( $record ) ? absint( isset( $record['relation_id'] ) ? $record['relation_id'] : 0 ) : 0;
		$external_id = is_array( $record ) ? absint( isset( $record['external_id'] ) ? $record['external_id'] : 0 ) : 0;
		if ( ! is_array( $record ) || absint( isset( $record['dossier_id'] ) ? $record['dossier_id'] : 0 ) !== absint( $dossier_id ) || $relation_id <= 0 ) {
			return array( 'ok' => true, 'relation_id' => 0 );
		}

		if ( $external_id > 0 ) {
			$lookup = $this->relations->find_by_external_id( $dossier_id, $external_id, $dossier_token );
			if ( empty( $lookup['ok'] ) ) {
				return array( 'ok' => false, 'relation_id' => 0, 'lookup' => $lookup );
			}
			if ( ! empty( $lookup['found'] ) && absint( isset( $lookup['relation_id'] ) ? $lookup['relation_id'] : 0 ) === $relation_id ) {
				$match = $this->relation_matches_order( isset( $lookup['relation'] ) && is_array( $lookup['relation'] ) ? $lookup['relation'] : array(), $order );
				if ( ! empty( $match['matches'] ) ) {
					return array( 'ok' => true, 'relation_id' => $relation_id );
				}
			}
			delete_option( $option );
			return array( 'ok' => true, 'relation_id' => 0 );
		}

		// Some pre-existing Octopus relations do not carry an external B.R.O.S.
		// key. Revalidate such a stored self-service match by name + the complete
		// comparable billing identity before reusing the relation id.
		$name = trim( (string) $order->get_billing_company() );
		if ( '' === $name ) {
			$name = trim( (string) $order->get_billing_first_name() . ' ' . (string) $order->get_billing_last_name() );
		}
		if ( '' === $name ) {
			delete_option( $option );
			return array( 'ok' => true, 'relation_id' => 0 );
		}
		$candidates = $this->relations->find_candidates_by_name( $dossier_id, $name, $dossier_token );
		if ( empty( $candidates['ok'] ) ) {
			return array( 'ok' => false, 'relation_id' => 0, 'lookup' => $candidates );
		}
		foreach ( isset( $candidates['relations'] ) && is_array( $candidates['relations'] ) ? $candidates['relations'] : array() as $candidate ) {
			$candidate_id = is_array( $candidate ) && isset( $candidate['relationIdentificationServiceData']['relationKey']['id'] ) ? absint( $candidate['relationIdentificationServiceData']['relationKey']['id'] ) : 0;
			if ( $candidate_id !== $relation_id ) {
				continue;
			}
			$match = $this->relation_matches_order( $candidate, $order );
			if ( ! empty( $match['matches'] ) ) {
				return array( 'ok' => true, 'relation_id' => $relation_id );
			}
		}

		delete_option( $option );
		return array( 'ok' => true, 'relation_id' => 0 );
	}

	private function store_relation_identity_override( $order, $dossier_id, $relation_id, $external_id, $source ) {
		$option = $this->relation_identity_option_name( $order, $dossier_id );
		$record = array(
			'dossier_id'  => absint( $dossier_id ),
			'relation_id' => absint( $relation_id ),
			'external_id' => absint( $external_id ),
			'source'      => sanitize_key( (string) $source ),
			'updated_at'  => current_time( 'mysql', true ),
		);
		if ( false === get_option( $option, false ) ) {
			add_option( $option, $record, '', 'no' );
		} else {
			update_option( $option, $record, false );
		}
	}

	private function repair_external_relation_id( $dossier_id, $identity_hash, $attempt ) {
		$basis = home_url( '/' ) . '|repair|' . absint( $dossier_id ) . '|' . sanitize_text_field( (string) $identity_hash ) . '|' . absint( $attempt );
		$id = hexdec( substr( hash( 'sha256', $basis ), 0, 7 ) );
		return max( 1, (int) $id );
	}

	private function finish_relation_repair( $order, $relation_id, $created ) {
		$order->delete_meta_data( '_bros_octopus_free_relation_repair_requested' );
		$order->update_meta_data( '_bros_octopus_free_relation_repair_completed_at', current_time( 'mysql', true ) );
		$order->update_meta_data( '_bros_octopus_free_relation_repaired_id', absint( $relation_id ) );
		$order->save();
		$order->add_order_note(
			sprintf(
				$created
					/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
					? __( 'B.R.O.S. klantkoppeling hersteld: voor de bevestigde actuele facturatiegegevens is veilig een nieuwe Octopus-relatie aangemaakt (ID %d). Bestaande relaties zijn niet overschreven.', 'bros-webshop-connector-for-octopus' )
					/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
					: __( 'B.R.O.S. klantkoppeling hersteld: de bevestigde actuele facturatiegegevens zijn veilig gekoppeld aan de exact passende Octopus-relatie (ID %d). Bestaande relaties zijn niet overschreven.', 'bros-webshop-connector-for-octopus' ),
				absint( $relation_id )
			)
		);
	}

	private function relation_payload( $order, $external_id, $vat_nr ) {
		$country = strtoupper( sanitize_text_field( (string) $order->get_billing_country() ) );
		$name    = trim( (string) $order->get_billing_company() );
		if ( '' === $name ) {
			$name = trim( (string) $order->get_billing_first_name() . ' ' . (string) $order->get_billing_last_name() );
		}
		if ( '' === $name ) {
			$name = (string) $order->get_billing_email();
		}

		$street = trim( (string) $order->get_billing_address_1() . ' ' . (string) $order->get_billing_address_2() );

		/*
		 * v1.0.9: an NL B2B VAT number that WooCommerce charged normal VAT on
		 * because VIES could never confirm it (NetherlandsTaxPolicy::analyze_b2b()
		 * → route 'nl_b2b_vat_unconfirmed_charged') must never be written to the
		 * Octopus relation's official VAT number/VAT-liability fields - Octopus
		 * has no documented "unconfirmed" VatType, so this uses VatType 0
		 * (Onbekend) and omits vatNr entirely. The submitted number itself is
		 * preserved separately for audit (order meta, invoice comment, log) and
		 * is never lost - only this one official relation field is suppressed.
		 */
		$vies_unconfirmed_charged = 'nl_b2b_vat_unconfirmed_charged' === sanitize_key( (string) $order->get_meta( '_bros_octopus_free_tax_route', true ) );
		if ( $vies_unconfirmed_charged ) {
			if ( '' !== $vat_nr ) {
				$this->logger->info(
					'NL B2B VAT number not confirmed via VIES; omitted from the official Octopus relation VAT field (VatType set to Onbekend). WooCommerce VAT was charged normally.',
					array(
						'order_id'              => $order->get_id(),
						'submitted_vat_number'  => $vat_nr,
						'tax_route'             => 'nl_b2b_vat_unconfirmed_charged',
					)
				);
			}
			$vat_nr = '';
		}
		$vat_type = $vies_unconfirmed_charged ? 0 : $this->vat_type( $country, '' !== $vat_nr );
		$payload = array(
			'relationIdentificationServiceData' => array( 'externalRelationId' => absint( $external_id ) ),
			'name'            => substr( sanitize_text_field( $name ), 0, 120 ),
			'firstName'       => substr( sanitize_text_field( (string) $order->get_billing_first_name() ), 0, 80 ),
			'client'          => true,
			'supplier'        => false,
			'streetAndNr'     => substr( sanitize_text_field( $street ), 0, 120 ),
			'postalCode'      => substr( sanitize_text_field( (string) $order->get_billing_postcode() ), 0, 20 ),
			'city'            => substr( sanitize_text_field( (string) $order->get_billing_city() ), 0, 80 ),
			'country'         => '' !== $country ? $country : 'BE',
			'telephone'       => substr( sanitize_text_field( (string) $order->get_billing_phone() ), 0, 40 ),
			'email'           => sanitize_email( (string) $order->get_billing_email() ),
			'currencyCode'    => strtoupper( sanitize_text_field( (string) $order->get_currency() ) ),
			'remarks'         => substr( sprintf( 'WooCommerce | eerste bestelling %s', $order->get_order_number() ), 0, 250 ),
			'vatType'         => $vat_type,
			'factLanguage'    => 0,
			'active'          => true,
			// 1.0.54-test: without this, Octopus defaults a new relation to 0
			// (Print), which silently blocks its own documented Peppol-then-
			// email send behaviour (BROS-OCT-PEPPOL-202). 1 (Email) is used
			// instead of 3 (Peppol) because the Octopus API has no endpoint to
			// verify Peppol registration beforehand; Email lets Octopus's own
			// Peppol-if-possible-else-mail logic run safely for every relation
			// with a valid e-mail address. This function is only ever called
			// for a relation Octopus does not yet know (see call sites), so an
			// existing, possibly manually configured relation is never touched.
			'invoiceDeliveryMethod' => 1,
		);
		if ( '' !== $vat_nr ) {
			$payload['vatNr'] = $vat_nr;
		}
		return $payload;
	}

	private function invoice_date_for_order( $order, array $meta, $bookyear_id ) {
		$date_obj = $order->get_date_paid();
		if ( ! $date_obj ) {
			$date_obj = $order->get_date_created();
		}
		$order_date = $date_obj ? $date_obj->date( 'Y-m-d' ) : current_time( 'Y-m-d' );

		$bookyear = null;
		$bookyears = isset( $meta['octopus_bookyears'] ) && is_array( $meta['octopus_bookyears'] ) ? $meta['octopus_bookyears'] : array();
		foreach ( $bookyears as $candidate ) {
			if ( is_array( $candidate ) && isset( $candidate['id'] ) && absint( $candidate['id'] ) === absint( $bookyear_id ) ) {
				$bookyear = $candidate;
				break;
			}
		}
		if ( ! is_array( $bookyear ) || empty( $bookyear['start_date'] ) || empty( $bookyear['end_date'] ) ) {
			return array( 'ok' => false, 'message' => __( 'De geselecteerde Octopus-boekjaarperiode is niet volledig beschikbaar.', 'bros-webshop-connector-for-octopus' ) );
		}

		$start = substr( (string) $bookyear['start_date'], 0, 10 );
		$end   = substr( (string) $bookyear['end_date'], 0, 10 );
		$target_date = $order_date;
		$substituted = false;

		if ( $order_date < $start || $order_date > $end ) {
			// Production safety: outside the controlled development dossier the
			// connector must never silently invent a different invoice date. It
			// blocks and asks the user to pick the correct bookyear instead.
			if ( RuntimeGate::DEVELOPMENT_DOSSIER_ID !== $this->gate->selected_dossier_id() ) {
				return array(
					'ok'      => false,
					'message' => sprintf(
						/* translators: 1: order date, 2: bookyear start date, 3: bookyear end date. */
						__( 'De factuurdatum valt buiten het actieve boekjaar. De bestelling is van %1$s, maar het gekozen Octopus-boekjaar (%2$s t/m %3$s) bevat deze datum niet. Kies het juiste boekjaar in de connector. Er is niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ),
						$this->human_date( $order_date ),
						$this->human_date( $start ),
						$this->human_date( $end )
					),
				);
			}
			// Test-only fallback for the gecontroleerde ontwikkeltestdossier 20704,
			// waar het demoboekjaar (2000) nooit een WooCommerce-orderdatum uit 2026
			// bevat. Dit is uitdrukkelijk testgedrag en wordt als zodanig in de
			// ordernotitie gemarkeerd (zie 'substituted').
			$target_date = $end;
			$substituted = true;
		}

		$periods = isset( $bookyear['periods'] ) && is_array( $bookyear['periods'] ) ? $bookyear['periods'] : array();
		foreach ( $periods as $period ) {
			if ( ! is_array( $period ) || empty( $period['number'] ) || empty( $period['start_date'] ) || empty( $period['end_date'] ) ) {
				continue;
			}
			$period_start = substr( (string) $period['start_date'], 0, 10 );
			$period_end   = substr( (string) $period['end_date'], 0, 10 );
			if ( $target_date >= $period_start && $target_date <= $period_end ) {
				return array(
					'ok'          => true,
					'date'        => $target_date,
					'period_nr'   => absint( $period['number'] ),
					'substituted' => $substituted,
					'period_source' => 'octopus',
				);
			}
		}

		if ( ! empty( $periods ) ) {
			return array( 'ok' => false, 'message' => __( 'Octopus gaf boekjaarperiodes terug, maar geen enkele periode bevat de gekozen factuurdatum. Er is niets geschreven.', 'bros-webshop-connector-for-octopus' ) );
		}

		// Upgrade fallback for a wizard state created before v0.3.5. On the next
		// reconnect the real Octopus period list is persisted and this fallback is
		// no longer needed.
		return array(
			'ok'            => true,
			'date'          => $target_date,
			'period_nr'     => (int) str_replace( '-', '', substr( $target_date, 0, 7 ) ),
			'substituted'   => $substituted,
			'period_source' => 'upgrade-fallback',
		);
	}

	private function store_invoice_diagnostics( $order, $dossier_id, $bookyear_id, $journal_key, $document_nr, $period_nr, $document_date, $currency, $relation_id, array $lines, array $source_diagnostics, $reference ) {
		$line_summary = array();
		foreach ( $lines as $index => $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}

			$source = isset( $source_diagnostics[ $index ] ) && is_array( $source_diagnostics[ $index ] ) ? $source_diagnostics[ $index ] : array();
			$line_summary[] = array(
				'count'                 => isset( $line['count'] ) ? (float) $line['count'] : 0.0,
				'unit_price'            => isset( $line['unitPrice'] ) ? (float) $line['unitPrice'] : 0.0,
				'vat_code'              => isset( $line['vatCodeKey'] ) ? sanitize_text_field( (string) $line['vatCodeKey'] ) : '',
				'account'               => isset( $line['bookingAccountNr'] ) ? absint( $line['bookingAccountNr'] ) : 0,
				'description'           => isset( $line['description'] ) ? substr( sanitize_text_field( (string) $line['description'] ), 0, 250 ) : '',
				'source_type'           => isset( $source['source_type'] ) ? sanitize_key( (string) $source['source_type'] ) : '',
				'woo_product_id'        => isset( $source['woo_product_id'] ) ? absint( $source['woo_product_id'] ) : 0,
				'woo_variation_id'      => isset( $source['woo_variation_id'] ) ? absint( $source['woo_variation_id'] ) : 0,
				'woo_sku'               => isset( $source['woo_sku'] ) ? substr( sanitize_text_field( (string) $source['woo_sku'] ), 0, 100 ) : '',
				'woo_name'              => isset( $source['woo_name'] ) ? substr( sanitize_text_field( (string) $source['woo_name'] ), 0, 250 ) : '',
				'woo_tax_rate'          => isset( $source['woo_tax_rate'] ) ? (float) $source['woo_tax_rate'] : 0.0,
				'woo_net_total'         => isset( $source['woo_net_total'] ) ? (float) $source['woo_net_total'] : 0.0,
				'woo_tax_total'         => isset( $source['woo_tax_total'] ) ? (float) $source['woo_tax_total'] : 0.0,
				'octopus_article_mapped'    => ! empty( $source['octopus_article_mapped'] ),
				'octopus_article_sent'      => ! empty( $source['octopus_article_sent'] ),
				'octopus_article_key'       => isset( $source['octopus_article_key'] ) ? absint( $source['octopus_article_key'] ) : 0,
				'octopus_article_code'      => isset( $source['octopus_article_code'] ) ? substr( sanitize_text_field( (string) $source['octopus_article_code'] ), 0, 100 ) : '',
				'octopus_extern_product_nr' => isset( $source['octopus_extern_product_nr'] ) ? substr( sanitize_text_field( (string) $source['octopus_extern_product_nr'] ), 0, 100 ) : '',
				'octopus_article_warning'   => isset( $source['octopus_article_warning'] ) ? substr( sanitize_text_field( (string) $source['octopus_article_warning'] ), 0, 250 ) : '',
			);
		}

		$preflight = $order->get_meta( '_bros_octopus_free_order_preflight', true );
		$preflight = is_array( $preflight ) ? $preflight : array();

		$diagnostics = array(
			'dossier_id'    => absint( $dossier_id ),
			'test_mode'     => TestDossierPolicy::mode( $dossier_id ),
			'bookyear_id'   => absint( $bookyear_id ),
			'journal'       => sanitize_text_field( (string) $journal_key ),
			'document_nr'   => absint( $document_nr ),
			'period_nr'     => absint( $period_nr ),
			'document_date' => sanitize_text_field( (string) $document_date ),
			'currency'      => sanitize_text_field( (string) $currency ),
			'relation_id'   => absint( $relation_id ),
			'reference'     => sanitize_text_field( (string) $reference ),
			'line_count'    => count( $line_summary ),
			'lines'         => $line_summary,
			'order_preflight' => $preflight,
			'article_mapping_note' => __( 'De connector leest de opgeslagen artikelkoppeling. Alleen de door Octopus gedocumenteerde Extern Product Nr.-referentie wordt optioneel meegestuurd. WooCommerce blijft de bron voor bedrag, aantal en btw.', 'bros-webshop-connector-for-octopus' ),
		);

		$order->update_meta_data( '_bros_octopus_free_invoice_diagnostics', $diagnostics );
		$order->delete_meta_data( '_bros_octopus_free_api_error_code' );
		$order->delete_meta_data( '_bros_octopus_free_api_error_message' );
		$order->save();

		$this->logger->info(
			'Controlled invoice-line diagnostics captured before Octopus write.',
			array(
				'order_id'    => $order->get_id(),
				'dossier_id'  => absint( $dossier_id ),
				'test_mode'   => TestDossierPolicy::mode( $dossier_id ),
				'document_nr' => absint( $document_nr ),
				'lines'       => $line_summary,
				'article_mapping' => 'mapping_aware_v0511',
			)
		);
	}

	private function store_invoice_readback_diagnostics( $order, array $invoice, $stage ) {
		$diagnostics = $order->get_meta( '_bros_octopus_free_invoice_diagnostics', true );
		$diagnostics = is_array( $diagnostics ) ? $diagnostics : array();

		$readback_lines = array();
		$lines = isset( $invoice['invoiceLines'] ) && is_array( $invoice['invoiceLines'] ) ? $invoice['invoiceLines'] : array();
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$readback_lines[] = array(
				'description'  => isset( $line['description'] ) ? substr( sanitize_text_field( (string) $line['description'] ), 0, 250 ) : '',
				'count'        => isset( $line['count'] ) ? (float) $line['count'] : 0.0,
				'unit_price'   => isset( $line['unitPrice'] ) ? (float) $line['unitPrice'] : 0.0,
				'vat_code'     => isset( $line['vatCodeKey'] ) ? sanitize_text_field( (string) $line['vatCodeKey'] ) : '',
				'account'      => isset( $line['bookingAccountNr'] ) ? absint( $line['bookingAccountNr'] ) : 0,
				'article_ref'  => $this->safe_article_reference_from_readback( $line ),
			);
		}

		$key = 'readback_' . sanitize_key( (string) $stage );
		$diagnostics[ $key ] = array(
			'captured_at' => current_time( 'mysql', true ),
			'line_count'  => count( $readback_lines ),
			'lines'       => $readback_lines,
		);
		$order->update_meta_data( '_bros_octopus_free_invoice_diagnostics', $diagnostics );
		$order->save();

		$this->logger->info(
			'Octopus invoice read-back diagnostics captured.',
			array(
				'order_id'   => $order->get_id(),
				'stage'      => sanitize_key( (string) $stage ),
				'line_count' => count( $readback_lines ),
				'lines'      => $readback_lines,
			)
		);
	}

	/**
	 * Mandatory financial read-back gate. Octopus recalculates VAT from the
	 * received invoice lines. The connector therefore does not trust the payload
	 * prediction: it reads the created Octopus document back and compares the
	 * amount that Octopus' returned lines imply with the exact WooCommerce total.
	 */
	private function ensure_order_amount_readback( $order, $dossier_token ) {
		$current = strtoupper( (string) $order->get_meta( '_bros_octopus_free_amount_readback_status', true ) );
		if ( 'EXACT' === $current ) {
			return true;
		}
		if ( 'MISMATCH' === $current ) {
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::INVOICE_AMOUNT_MISMATCH, __( 'Deze Octopus-factuur wijkt financieel af van WooCommerce en blijft bewust uit de doorboekbatch. Corrigeer eerst het Octopus-document of de broninstelling.', 'bros-webshop-connector-for-octopus' ), false );
			return false;
		}

		$dossier_id  = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		$bookyear_id = absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) );
		$document_nr = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		$reference   = sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_reference', true ) );

		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 ) {
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::INVOICE_VERIFY_UNCERTAIN, __( 'De lokale factuuridentiteit is onvolledig; de financiële read-backcontrole kan niet worden uitgevoerd.', 'bros-webshop-connector-for-octopus' ) );
			return false;
		}

		$readback = $this->invoices->get( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token );
		if ( empty( $readback['ok'] ) || empty( $readback['found'] ) || ! is_array( $readback['invoice'] ) ) {
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::INVOICE_VERIFY_UNCERTAIN, __( 'De Octopus-factuur kon niet opnieuw worden gelezen voor de verplichte centcontrole. Er wordt niet doorgeboekt.', 'bros-webshop-connector-for-octopus' ) );
			return false;
		}
		if ( '' !== $reference && ! $this->invoice_reference_matches( $readback['invoice'], $reference ) ) {
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::INVOICE_VERIFY_UNCERTAIN, __( 'De teruggelezen Octopus-factuur hoort niet aantoonbaar bij deze WooCommerce-order. Er wordt niet doorgeboekt.', 'bros-webshop-connector-for-octopus' ) );
			return false;
		}

		/*
		 * BROS-OCT-INV-206 / order #149 (V3/35) onderzoek: puur diagnostische
		 * vastlegging van de exacte Octopus-factuurregels op het moment van de
		 * centcontrole zelf, via het reeds bestaande diagnostiekmechanisme
		 * (zie ook 'after_create' bij de aanmaak-readback hierboven). Dit
		 * beïnvloedt geen enkele beslissing: readback_gross_from_invoice()
		 * hieronder blijft ongewijzigd de enige plaats die over slagen/falen
		 * beslist.
		 */
		$this->store_invoice_readback_diagnostics( $order, $readback['invoice'], 'amount_check' );

		$rates  = $this->expected_order_readback_rates( $order );
		$actual = $this->readback_gross_from_invoice( $readback['invoice'], $rates );
		if ( null === $actual ) {
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::INVOICE_VERIFY_UNCERTAIN, __( 'De Octopus-factuurlijnen konden niet veilig naar een totaal worden herleid voor de centcontrole. Er wordt niet doorgeboekt.', 'bros-webshop-connector-for-octopus' ) );
			return false;
		}

		$expected = round( abs( (float) $order->get_total() ), 2 );
		$actual   = round( abs( (float) $actual ), 2 );
		$diff     = round( $actual - $expected, 2 );

		$order->update_meta_data( '_bros_octopus_free_amount_readback_expected', $expected );
		$order->update_meta_data( '_bros_octopus_free_amount_readback_actual', $actual );
		$order->update_meta_data( '_bros_octopus_free_amount_readback_difference', $diff );
		$order->update_meta_data( '_bros_octopus_free_amount_readback_at', current_time( 'mysql', true ) );

		if ( abs( $actual - $expected ) > 0.0049 ) {
			$order->update_meta_data( '_bros_octopus_free_amount_readback_status', 'MISMATCH' );
			$order->update_meta_data( '_bros_octopus_free_bookthrough_status', 'BLOKKEERD BEDRAG' );
			$order->update_meta_data( '_bros_octopus_free_dms_attachment_status', 'WACHT OP BEDRAGCONTROLE' );
			$order->save();
			$this->status(
				$order,
				'ACTION_REQUIRED',
				SupportCode::INVOICE_AMOUNT_MISMATCH,
				sprintf(
					/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
					__( 'Centcontrole mislukt: WooCommerce verwacht %1$s, maar de teruggelezen Octopus-factuur komt uit op %2$s. De factuur bestaat, maar wordt NIET doorgeboekt.', 'bros-webshop-connector-for-octopus' ),
					wp_strip_all_tags( wc_price( $expected, array( 'currency' => $order->get_currency() ) ) ),
					wp_strip_all_tags( wc_price( $actual, array( 'currency' => $order->get_currency() ) ) )
				)
			);
			return false;
		}

		$order->update_meta_data( '_bros_octopus_free_amount_readback_status', 'EXACT' );
		$order->save();
		return true;
	}

	private function ensure_refund_amount_readback( $order, $refund, $dossier_token ) {
		$current = strtoupper( (string) $refund->get_meta( '_bros_octopus_free_credit_amount_readback_status', true ) );
		if ( 'EXACT' === $current ) {
			return true;
		}
		if ( 'MISMATCH' === $current ) {
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::INVOICE_AMOUNT_MISMATCH, __( 'Deze Octopus-creditnota wijkt financieel af van de WooCommerce-refund en blijft uit de doorboekbatch.', 'bros-webshop-connector-for-octopus' ), false );
			return false;
		}

		$dossier_id  = absint( $refund->get_meta( '_bros_octopus_free_credit_dossier_id', true ) );
		$bookyear_id = absint( $refund->get_meta( '_bros_octopus_free_credit_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $refund->get_meta( '_bros_octopus_free_credit_journal', true ) ) );
		$document_nr = absint( $refund->get_meta( '_bros_octopus_free_credit_document_nr', true ) );
		$reference   = sanitize_text_field( (string) $refund->get_meta( '_bros_octopus_free_credit_reference', true ) );

		$readback = $this->invoices->get( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token );
		if ( empty( $readback['ok'] ) || empty( $readback['found'] ) || ! is_array( $readback['invoice'] ) ) {
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::INVOICE_VERIFY_UNCERTAIN, __( 'De Octopus-creditnota kon niet opnieuw worden gelezen voor de verplichte centcontrole. Er wordt niet doorgeboekt.', 'bros-webshop-connector-for-octopus' ) );
			return false;
		}
		if ( '' !== $reference && ! $this->invoice_reference_matches( $readback['invoice'], $reference ) ) {
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::INVOICE_VERIFY_UNCERTAIN, __( 'De teruggelezen Octopus-creditnota hoort niet aantoonbaar bij deze WooCommerce-refund. Er wordt niet doorgeboekt.', 'bros-webshop-connector-for-octopus' ) );
			return false;
		}

		$rates = $refund->get_meta( '_bros_octopus_free_credit_expected_rates', true );
		$rates = is_array( $rates ) ? $rates : array();
		$actual = $this->readback_gross_from_invoice( $readback['invoice'], $rates );
		if ( null === $actual ) {
			$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::INVOICE_VERIFY_UNCERTAIN, __( 'De Octopus-creditnotalijnen konden niet veilig naar een totaal worden herleid voor de centcontrole.', 'bros-webshop-connector-for-octopus' ) );
			return false;
		}

		$expected = round( abs( (float) $refund->get_amount() ), 2 );
		$actual   = round( abs( (float) $actual ), 2 );
		$diff     = round( $actual - $expected, 2 );

		$refund->update_meta_data( '_bros_octopus_free_credit_amount_readback_expected', $expected );
		$refund->update_meta_data( '_bros_octopus_free_credit_amount_readback_actual', $actual );
		$refund->update_meta_data( '_bros_octopus_free_credit_amount_readback_difference', $diff );
		$refund->update_meta_data( '_bros_octopus_free_credit_amount_readback_at', current_time( 'mysql', true ) );

		if ( abs( $actual - $expected ) > 0.0049 ) {
			$refund->update_meta_data( '_bros_octopus_free_credit_amount_readback_status', 'MISMATCH' );
			$refund->update_meta_data( '_bros_octopus_free_credit_bookthrough_status', 'BLOKKEERD BEDRAG' );
			$refund->update_meta_data( '_bros_octopus_free_credit_dms_status', 'WACHT OP BEDRAGCONTROLE' );
			$refund->save();
			$order->update_meta_data( '_bros_octopus_free_credit_note_expected_gross', $expected );
			$order->update_meta_data( '_bros_octopus_free_credit_note_actual_gross', $actual );
			$order->save();
			$this->refund_status(
				$order,
				$refund,
				'ACTION_REQUIRED',
				SupportCode::INVOICE_AMOUNT_MISMATCH,
				sprintf(
					/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
					__( 'Centcontrole creditnota mislukt: WooCommerce refundt %1$s, maar de teruggelezen Octopus-creditnota komt uit op %2$s. De creditnota bestaat, maar wordt NIET doorgeboekt.', 'bros-webshop-connector-for-octopus' ),
					wp_strip_all_tags( wc_price( $expected, array( 'currency' => $order->get_currency() ) ) ),
					wp_strip_all_tags( wc_price( $actual, array( 'currency' => $order->get_currency() ) ) )
				)
			);
			return false;
		}

		$refund->update_meta_data( '_bros_octopus_free_credit_amount_readback_status', 'EXACT' );
		$refund->save();
		return true;
	}

	private function expected_order_readback_rates( $order ) {
		$diagnostics = $order->get_meta( '_bros_octopus_free_invoice_diagnostics', true );
		$diagnostics = is_array( $diagnostics ) ? $diagnostics : array();
		$rows = isset( $diagnostics['lines'] ) && is_array( $diagnostics['lines'] ) ? $diagnostics['lines'] : array();
		$rates = array();
		foreach ( $rows as $row ) {
			$rates[] = is_array( $row ) && isset( $row['woo_tax_rate'] ) ? (float) $row['woo_tax_rate'] : null;
		}
		return $rates;
	}

	private function readback_gross_from_invoice( array $invoice, array $expected_rates = array() ) {
		$lines = isset( $invoice['invoiceLines'] ) && is_array( $invoice['invoiceLines'] ) ? array_values( $invoice['invoiceLines'] ) : array();
		if ( empty( $lines ) ) {
			return null;
		}

		$total = 0.0;
		foreach ( $lines as $index => $line ) {
			if ( ! is_array( $line ) ) {
				return null;
			}
			if ( $this->is_octopus_comment_line( $line ) ) {
				continue;
			}
			$quantity = isset( $line['count'] ) ? abs( (float) $line['count'] ) : 0.0;
			$unit      = isset( $line['unitPrice'] ) ? (float) $line['unitPrice'] : 0.0;
			if ( $quantity <= 0.000001 ) {
				return null;
			}

			$octopus_rate = $this->rate_percent_from_vat_code( isset( $line['vatCodeKey'] ) ? (string) $line['vatCodeKey'] : '' );
			$expected_rate = array_key_exists( $index, $expected_rates ) && null !== $expected_rates[ $index ] ? (float) $expected_rates[ $index ] : null;
			if ( null !== $expected_rate && null !== $octopus_rate && abs( $expected_rate - $octopus_rate ) > 0.01 ) {
				return null;
			}
			$rate = null !== $expected_rate ? $expected_rate : $octopus_rate;
			if ( null === $rate ) {
				return null;
			}

			$net = abs( $quantity * $unit );
			$total += round( $net * ( 1 + ( $rate / 100 ) ), 2 );
		}
		return round( $total, 2 );
	}

	private function is_octopus_comment_line( array $line ) {
		$description = isset( $line['description'] ) ? trim( (string) $line['description'] ) : '';
		$quantity    = isset( $line['count'] ) ? abs( (float) $line['count'] ) : 0.0;
		$unit_price  = isset( $line['unitPrice'] ) ? abs( (float) $line['unitPrice'] ) : 0.0;
		$vat_code    = isset( $line['vatCodeKey'] ) ? trim( (string) $line['vatCodeKey'] ) : '';
		$account     = isset( $line['bookingAccountNr'] ) ? absint( $line['bookingAccountNr'] ) : 0;

		return '' !== $description
			&& $quantity <= 0.000001
			&& $unit_price <= 0.000001
			&& '' === $vat_code
			&& $account <= 0;
	}

	private function rate_percent_from_vat_code( $vat_code ) {
		$vat_code = strtoupper( trim( sanitize_text_field( (string) $vat_code ) ) );
		$state = $this->state->get();
		$known = isset( $state['meta']['octopus_vat_codes'] ) && is_array( $state['meta']['octopus_vat_codes'] ) ? $state['meta']['octopus_vat_codes'] : array();
		foreach ( $known as $row ) {
			if ( is_array( $row ) && isset( $row['code'] ) && strtoupper( sanitize_text_field( (string) $row['code'] ) ) === $vat_code && isset( $row['base_percentage'] ) ) {
				return (float) $row['base_percentage'];
			}
		}
		if ( preg_match( '/^0*([0-9]+(?:[.,][0-9]+)?)$/', $vat_code, $matches ) ) {
			$rate = (float) str_replace( ',', '.', $matches[1] );
			return ( $rate >= 0 && $rate <= 100 ) ? $rate : null;
		}
		if ( in_array( $vat_code, array( 'VCMD', 'EX', 'ICL', '0', '00' ), true ) ) {
			return 0.0;
		}
		return null;
	}

	private function safe_article_reference_from_readback( array $line ) {
		$keys = array( 'externProductNr', 'articleKey', 'articleCode', 'articleNr', 'articleId', 'article' );
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $line ) ) {
				continue;
			}
			$value = $line[ $key ];
			if ( is_scalar( $value ) ) {
				return substr( sanitize_text_field( (string) $value ), 0, 100 );
			}
			if ( is_array( $value ) ) {
				$parts = array();
				foreach ( array( 'id', 'key', 'code', 'nr', 'number' ) as $nested_key ) {
					if ( isset( $value[ $nested_key ] ) && is_scalar( $value[ $nested_key ] ) ) {
						$parts[] = $nested_key . ':' . substr( sanitize_text_field( (string) $value[ $nested_key ] ), 0, 80 );
					}
				}
				return implode( ',', $parts );
			}
		}
		return '';
	}



	/**
	 * Release only a not-yet-created invoice reservation. Durable invoice identity
	 * is stored under separate _bros_octopus_free_invoice_* keys and is never touched.
	 */
	private function clear_pending_invoice_reservation( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'delete_meta_data' ) ) {
			return;
		}
		$order->delete_meta_data( '_bros_octopus_free_pending_document_nr' );
		$order->delete_meta_data( '_bros_octopus_free_pending_reference' );
		$order->delete_meta_data( '_bros_octopus_free_pending_dossier_id' );
		$order->delete_meta_data( '_bros_octopus_free_pending_bookyear_id' );
		$order->delete_meta_data( '_bros_octopus_free_pending_journal' );
		$order->save();
	}

	/**
	 * A stale pending document number may be released only with positive no-write
	 * evidence. Current builds use the journal-busy retry marker. Legacy recovery is
	 * also safe when the Octopus document explicitly carries another canonical
	 * WC-BROS order reference, proving that the reserved number belongs elsewhere.
	 */
	private function can_release_stale_pending_reservation( $order, array $invoice, $expected_reference ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return false;
		}

		$reason = sanitize_key( (string) $order->get_meta( '_bros_octopus_free_retry_reason', true ) );
		$code   = sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_api_error_code', true ) );
		if ( 'octopus_journal_busy' === $reason || '-12' === $code ) {
			return true;
		}

		$expected_reference = strtoupper( sanitize_text_field( (string) $expected_reference ) );
		foreach ( array( 'orderReference', 'reference' ) as $field ) {
			if ( ! isset( $invoice[ $field ] ) || ! is_scalar( $invoice[ $field ] ) ) {
				continue;
			}
			$candidate = strtoupper( sanitize_text_field( (string) $invoice[ $field ] ) );
			if ( '' === $candidate || $candidate === $expected_reference ) {
				continue;
			}
			if ( preg_match( '/^WC-BROS-[0-9]+$/', $candidate ) ) {
				return true;
			}
		}

		return false;
	}

	private function store_invoice_identity( $order, $dossier_id, $bookyear_id, $journal_key, $document_nr, $reference, $relation_id ) {
		$order->update_meta_data( '_bros_octopus_free_status', 'INVOICE_CREATED' );
		$order->update_meta_data( '_bros_octopus_free_invoice_dossier_id', absint( $dossier_id ) );
		$order->update_meta_data( '_bros_octopus_free_invoice_bookyear_id', absint( $bookyear_id ) );
		$order->update_meta_data( '_bros_octopus_free_invoice_journal', sanitize_text_field( $journal_key ) );
		$order->update_meta_data( '_bros_octopus_free_invoice_document_nr', absint( $document_nr ) );
		$order->update_meta_data( '_bros_octopus_free_invoice_reference', sanitize_text_field( $reference ) );
		$order->update_meta_data( '_bros_octopus_free_order_reference', sanitize_text_field( $reference ) );
		$order->update_meta_data( '_bros_octopus_free_relation_id', absint( $relation_id ) );
		$order->update_meta_data( '_bros_octopus_free_invoice_created_at', current_time( 'mysql', true ) );
		$order->update_meta_data( '_bros_octopus_free_last_attempt_at', current_time( 'mysql', true ) );
		// RC3: freeze the delivery choice on the invoice itself. Changing the global
		// preference later affects only invoices created after that change. Legacy
		// invoices without this marker remain manual-review by default.
		if ( '' === sanitize_key( (string) $order->get_meta( '_bros_octopus_free_invoice_delivery_mode', true ) ) ) {
			$automatic_delivery = $this->gate->can_send_peppol_for_dossier( absint( $dossier_id ) );
			$order->update_meta_data( '_bros_octopus_free_invoice_delivery_mode', $automatic_delivery ? 'octopus_auto' : 'manual_review' );
			$order->update_meta_data( '_bros_octopus_free_invoice_delivery_mode_saved_at', current_time( 'mysql', true ) );
		}
		$order->delete_meta_data( '_bros_octopus_free_pending_document_nr' );
		$order->delete_meta_data( '_bros_octopus_free_pending_reference' );
		$order->delete_meta_data( '_bros_octopus_free_pending_dossier_id' );
		$order->delete_meta_data( '_bros_octopus_free_pending_bookyear_id' );
		$order->delete_meta_data( '_bros_octopus_free_pending_journal' );
		$order->save();
		$delivery_mode = sanitize_key( (string) $order->get_meta( '_bros_octopus_free_invoice_delivery_mode', true ) );
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$order->add_order_note( sprintf( __( 'B.R.O.S.: Octopus-factuur %1$s/%2$d is aangemaakt en read-back gecontroleerd. Relation-ID %3$d. Verzendmodus voor deze factuur: %4$s.', 'bros-webshop-connector-for-octopus' ), $journal_key, $document_nr, $relation_id, 'octopus_auto' === $delivery_mode ? __( 'automatisch via Octopus', 'bros-webshop-connector-for-octopus' ) : __( 'standaardroute', 'bros-webshop-connector-for-octopus' ) ) );
	}

	private function ensure_post_invoice_pipeline( $order, $dossier_token = '', $document_date = '' ) {
		if ( '' === $dossier_token ) {
			$dossier_token = $this->tokens->get_dossier_token();
		}
		if ( '' === $dossier_token ) {
			$dossier_token = $this->restore_dossier_session( absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) ) );
		}
		if ( '' === $dossier_token ) {
			$this->status( $order, 'AUTH_REQUIRED', SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-factuur is al gekoppeld, maar de dossiersessie kon niet automatisch worden hersteld. Verbind Octopus opnieuw. Er wordt geen tweede factuur gemaakt.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		if ( ! $this->ensure_order_amount_readback( $order, $dossier_token ) ) {
			return;
		}

		if ( '' === (string) $order->get_meta( '_bros_octopus_free_pdf_path', true ) ) {
			$this->finalize_pdf( $order, $dossier_token, $document_date );
			if ( '' === (string) $order->get_meta( '_bros_octopus_free_pdf_path', true ) ) {
				return;
			}
		}

		$invoice_dossier_id = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		if ( $this->gate->can_bookthrough_dossier( $invoice_dossier_id ) ) {
			$this->maybe_bookthrough( $order, $dossier_token );

			// v0.5.30: new book-throughs use Octopus-native attachUbl=true. Never
			// upload the same PDF a second time after a native book-through. The old
			// /bookings/attachements endpoint is retained solely as an explicit
			// administrator-requested backfill for already-booked legacy orders.
			if ( 'DOORGEBOEKT' === strtoupper( (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true ) ) ) {
				$backfill_requested = 'yes' === (string) $order->get_meta( '_bros_octopus_free_dms_backfill_requested', true );
				$dms_mode           = strtoupper( (string) $order->get_meta( '_bros_octopus_free_dms_attachment_mode', true ) );
				if ( $backfill_requested && 'OCTOPUS_NATIVE_ATTACH_UBL' !== $dms_mode ) {
					if ( ! $this->maybe_attach_pdf_to_booking( $order, $dossier_token ) ) {
						return;
					}
					$order->delete_meta_data( '_bros_octopus_free_dms_backfill_requested' );
					$order->save();
				}
			}
		}

		if ( $this->order_uses_automatic_octopus_delivery( $order, $invoice_dossier_id ) ) {
			$this->maybe_send_via_octopus( $order, $dossier_token );
		}

		if ( $this->gate->can_send_b2c_pdf_for_dossier( $invoice_dossier_id ) ) {
			$this->maybe_send_b2c_pdf( $order );
		}
	}

	private function maybe_bookthrough( $order, $dossier_token ) {
		/*
		 * 1.0.51-test fix (regression found while auditing 1.0.50-test): this
		 * guard only ever checked for 'DOORGEBOEKT'. recover_bookthrough_queue_entry()
		 * deliberately stores 'MANUAL_CONFIRMED_UNVERIFIED' instead of
		 * 'DOORGEBOEKT' for exactly this field, so a manually-confirmed-but-
		 * unverified invoice fell through this guard and was silently
		 * re-enqueued for a second live book_through() write - precisely the
		 * "no second write" guarantee that recovery route promises. Both
		 * literals are the exact values PaidOrderProcessor itself writes to
		 * '_bros_octopus_free_bookthrough_status'; nothing else ever appears here.
		 */
		if ( in_array( strtoupper( (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true ) ), array( 'DOORGEBOEKT', 'MANUAL_CONFIRMED_UNVERIFIED' ), true ) ) {
			return;
		}

		$dossier_id  = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		$bookyear_id = absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) );
		$document_nr = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );

		if ( ! $this->gate->can_bookthrough_dossier( $dossier_id ) || ! TestDossierPolicy::is_allowed( $dossier_id ) || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 ) {
			$this->status( $order, 'BOOKTHROUGH_BLOCKED', SupportCode::TEST_RUNTIME_BLOCKED, __( 'Doorboeken is geblokkeerd omdat de gekoppelde factuur niet aantoonbaar in de momenteel expliciet geactiveerde administratie staat.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		if ( 'EXACT' !== strtoupper( (string) $order->get_meta( '_bros_octopus_free_amount_readback_status', true ) ) ) {
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::INVOICE_AMOUNT_MISMATCH, __( 'De factuur wordt niet doorgeboekt zolang de centcontrole met WooCommerce niet exact bevestigd is.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$queue_result = $this->bookthrough_queue->enqueue_order( $order );
		if ( ! is_array( $queue_result ) || empty( $queue_result['queued'] ) ) {
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::BOOKTHROUGH_BATCH_BLOCKED, __( 'De factuur kon niet veilig in de gebundelde doorboekwachtrij worden geplaatst.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}
		if ( empty( $queue_result['scheduled'] ) ) {
			$order->update_meta_data( '_bros_octopus_free_bookthrough_status', 'SCHEDULING REQUIRED' );
			$order->update_meta_data( '_bros_octopus_free_bookthrough_comment', __( 'The invoice is queued, but no automatic batch action is scheduled.', 'bros-webshop-connector-for-octopus' ) );
			$order->save();
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::BOOKTHROUGH_BATCH_BLOCKED, __( 'The invoice is safely queued, but the automatic book-through batch could not be scheduled. No invoice was recreated or sent. Administrator action is required.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$order->update_meta_data( '_bros_octopus_free_status', 'WAITING_BOOKTHROUGH_BATCH' );
		$order->update_meta_data( '_bros_octopus_free_bookthrough_status', 'WACHT OP BATCH' );
		$order->update_meta_data( '_bros_octopus_free_bookthrough_comment', __( 'Factuur staat in de gebundelde doorboekwachtrij.', 'bros-webshop-connector-for-octopus' ) );
		$order->update_meta_data( '_bros_octopus_free_dms_attachment_status', 'WACHT OP BATCH' );
		$order->update_meta_data( '_bros_octopus_free_dms_attachment_mode', 'OCTOPUS_NATIVE_ATTACH_UBL' );
		$order->update_meta_data( '_bros_octopus_free_dms_attachment_comment', __( 'Native DMS-koppeling volgt samen met de gebundelde Octopus-doorboeking (attachUbl=true).', 'bros-webshop-connector-for-octopus' ) );
		$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Octopus-factuur is aangemaakt, PDF is beschikbaar en het bedrag is exact teruggelezen. De factuur wacht nu op de volgende gebundelde doorboekactie.', 'bros-webshop-connector-for-octopus' ) );
		$order->save();
	}

	/**
	 * Repair queue routes that lost their Action Scheduler row.
	 *
	 * This runs only after Action Scheduler has initialized. Failed repairs are
	 * made visible on the affected WooCommerce records without recreating or
	 * sending an invoice/credit note.
	 */
	public function reconcile_bookthrough_queue() {
		$results = $this->bookthrough_queue->reconcile();
		foreach ( $results as $result ) {
			if ( ! is_array( $result ) || ! empty( $result['scheduled'] ) ) {
				continue;
			}
			$this->mark_route_scheduling_required(
				isset( $result['dossier_id'] ) ? $result['dossier_id'] : 0,
				isset( $result['bookyear_id'] ) ? $result['bookyear_id'] : 0,
				isset( $result['journal'] ) ? $result['journal'] : ''
			);
		}
		$this->recover_overdue_bookthrough_routes();
		return $results;
	}

	/**
	 * 1.0.45-test: moved out of OrderStatusBox::ajax_refresh_status_panel().
	 * That AJAX handler used to be able to trigger process_bookthrough_batch()
	 * as a side effect of a browser status-poll while an administrator
	 * happened to have an order screen open. This method now runs the same
	 * detection from the request-independent path this class already uses
	 * for queue reconciliation (every plugins_loaded, see Plugin::boot()),
	 * so automatic admin polling can no longer itself cause any write.
	 *
	 * A route is "overdue" when Action Scheduler already holds a scheduled
	 * book-through action for it, but that action's own due time is more
	 * than 60 seconds in the past -- i.e. nothing has picked it up yet. This
	 * NEVER calls process_bookthrough_batch() directly and never touches the
	 * queue contents or order meta: it only re-schedules the existing Action
	 * Scheduler action for the route via BookThroughQueue::schedule_recovery_route()
	 * -- the same public method already used, above, for the "no action
	 * scheduled at all" case. The actual write only ever happens afterwards,
	 * through the normal, already-registered BookThroughQueue::BATCH_HOOK
	 * callback -- the identical path normal automatic processing uses. A
	 * per-route 5-minute transient (same shape as the removed OrderStatusBox
	 * watchdog) prevents this from re-issuing the reschedule on every single
	 * request while a route remains overdue.
	 */
	private function recover_overdue_bookthrough_routes() {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}

		$routes = array();
		foreach ( $this->bookthrough_queue->all() as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['dossier_id'] ) || empty( $entry['bookyear_id'] ) || empty( $entry['journal'] ) ) {
				continue;
			}
			$dossier_id  = absint( $entry['dossier_id'] );
			$bookyear_id = absint( $entry['bookyear_id'] );
			$journal     = strtoupper( sanitize_text_field( (string) $entry['journal'] ) );
			$routes[ $dossier_id . '|' . $bookyear_id . '|' . $journal ] = array( $dossier_id, $bookyear_id, $journal );
		}

		foreach ( $routes as $route ) {
			list( $dossier_id, $bookyear_id, $journal ) = $route;
			if ( $this->bookthrough_queue->count_for( $dossier_id, $bookyear_id, $journal ) <= 0 ) {
				continue;
			}
			if ( ! $this->gate->can_bookthrough_dossier( $dossier_id ) ) {
				continue;
			}

			$next_ts = $this->bookthrough_queue->next_scheduled_timestamp( $dossier_id, $bookyear_id, $journal );
			if ( $next_ts <= 0 || $next_ts > ( time() - 60 ) ) {
				// No action at all: already handled above by
				// BookThroughQueue::reconcile(). Not yet overdue: nothing to do.
				continue;
			}

			$watchdog_key = 'bros_octopus_free_batch_watchdog_' . md5( $dossier_id . '|' . $bookyear_id . '|' . $journal );
			if ( get_transient( $watchdog_key ) ) {
				continue;
			}
			set_transient( $watchdog_key, (string) time(), 5 * MINUTE_IN_SECONDS );

			$this->bookthrough_queue->schedule_recovery_route( $dossier_id, $bookyear_id, $journal );
			$this->logger->info(
				'Overdue book-through route rescheduled by the request-independent recovery pass.',
				array( 'dossier_id' => $dossier_id, 'bookyear_id' => $bookyear_id, 'journal' => $journal )
			);
		}
	}

	/**
	 * Return the active blocker for a route. Stored batch diagnostics are used
	 * when available; legacy/current queues are recovered read-only from the
	 * first ACTION_REQUIRED entry so existing test data is immediately visible.
	 */
	public function bookthrough_blocker_for_route( $dossier_id, $bookyear_id, $journal_key ) {
		$dossier_id  = absint( $dossier_id );
		$bookyear_id = absint( $bookyear_id );
		$journal_key = strtoupper( sanitize_text_field( (string) $journal_key ) );
		$entries     = $this->bookthrough_queue->pending_for( $dossier_id, $bookyear_id, $journal_key );
		if ( empty( $entries ) ) {
			return array();
		}

		$stored = $this->bookthrough_queue->route_blocker( $dossier_id, $bookyear_id, $journal_key );
		if ( ! empty( $stored ) ) {
			foreach ( $entries as $entry ) {
				if (
					absint( $entry['order_id'] ) === absint( $stored['order_id'] )
					&& absint( $entry['document_nr'] ) === absint( $stored['document_nr'] )
				) {
					return $stored;
				}
			}
		}

		$entry = reset( $entries );
		if ( ! is_array( $entry ) ) {
			return array();
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $entry['order_id'] ) ) : false;
		if ( ! $order ) {
			return array();
		}

		if ( 'refund' === sanitize_key( (string) $entry['type'] ) ) {
			$refund = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $entry['refund_id'] ) ) : false;
			if ( ! $refund || 'ACTION_REQUIRED' !== strtoupper( (string) $refund->get_meta( '_bros_octopus_free_credit_status', true ) ) ) {
				return array();
			}
			$support_code = (string) $refund->get_meta( '_bros_octopus_free_credit_support_code', true );
			$reason       = (string) $refund->get_meta( '_bros_octopus_free_credit_last_message', true );
			$last_attempt = (string) $refund->get_meta( '_bros_octopus_free_credit_last_attempt_at', true );
		} else {
			if ( 'ACTION_REQUIRED' !== strtoupper( (string) $order->get_meta( '_bros_octopus_free_status', true ) ) ) {
				return array();
			}
			$support_code = (string) $order->get_meta( '_bros_octopus_free_support_code', true );
			$reason       = (string) $order->get_meta( '_bros_octopus_free_last_message', true );
			$last_attempt = (string) $order->get_meta( '_bros_octopus_free_last_attempt_at', true );
		}

		return array(
			'dossier_id'      => $dossier_id,
			'bookyear_id'     => $bookyear_id,
			'journal'         => $journal_key,
			'order_id'        => absint( $entry['order_id'] ),
			'refund_id'       => isset( $entry['refund_id'] ) ? absint( $entry['refund_id'] ) : 0,
			'document_nr'     => absint( $entry['document_nr'] ),
			'support_code'    => sanitize_text_field( $support_code ),
			'reason'          => sanitize_text_field( $reason ),
			'last_attempt_at' => sanitize_text_field( $last_attempt ),
		);
	}

	/**
	 * Validate the immutable identity and queue state required for an explicit
	 * invoice queue recovery. No Octopus or delivery service is called here.
	 */
	public function bookthrough_recovery_eligibility( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return array( 'eligible' => false, 'reason' => 'invalid_order' );
		}
		if ( 'ACTION_REQUIRED' !== strtoupper( (string) $order->get_meta( '_bros_octopus_free_status', true ) ) ) {
			return array( 'eligible' => false, 'reason' => 'status_not_action_required' );
		}
		if ( SupportCode::BOOKTHROUGH_UNCERTAIN !== (string) $order->get_meta( '_bros_octopus_free_support_code', true ) ) {
			return array( 'eligible' => false, 'reason' => 'not_manual_post_confirmation_case' );
		}
		if ( 'DOORGEBOEKT' === strtoupper( (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true ) ) ) {
			return array( 'eligible' => false, 'reason' => 'already_booked' );
		}

		$dossier_id  = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		$bookyear_id = absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) );
		$document_nr = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 ) {
			return array( 'eligible' => false, 'reason' => 'invalid_invoice_identity' );
		}

		$entry = $this->bookthrough_queue->order_entry( $order->get_id() );
		if (
			empty( $entry )
			|| absint( $entry['dossier_id'] ) !== $dossier_id
			|| absint( $entry['bookyear_id'] ) !== $bookyear_id
			|| strtoupper( sanitize_text_field( (string) $entry['journal'] ) ) !== $journal_key
			|| absint( $entry['document_nr'] ) !== $document_nr
		) {
			return array( 'eligible' => false, 'reason' => 'queue_entry_mismatch' );
		}

		return array(
			'eligible'    => true,
			'reason'      => 'eligible',
			'dossier_id'  => $dossier_id,
			'bookyear_id' => $bookyear_id,
			'journal'     => $journal_key,
			'document_nr' => $document_nr,
			'entry'       => $entry,
		);
	}

	/**
	 * Explicit administrator recovery: remove one write-queue entry, preserve
	 * the existing order/invoice identity and schedule the remaining route
	 * once.
	 *
	 * 1.0.50-test (root cause: WooCommerce order #210 / Octopus V5/11 -
	 * B.R.O.S. showed "Doorgeboekt" for a credit note that Octopus itself
	 * never posted; the identical, older invoice route analysed here shares
	 * the exact same design). Human confirmation of "I ran F12" is no longer,
	 * by itself, sufficient to set BOOKED/DOORGEBOEKT. A mandatory read-only
	 * check (attempt_bookthrough_reconciliation(), shared with the normal
	 * batch-reconciliation path, GET /buysellbookings only, never a write)
	 * now runs first:
	 *   - not found (404)      -> refused outright, nothing changes.
	 *   - inconclusive/limited -> nothing changes, try again later.
	 *   - found + exact match  -> proceeds, but only ever as far as
	 *     MANUAL_CONFIRMED_UNVERIFIED (see bottom of this method and
	 *     OrderStatusProjector::bucket()) - never BOOKED/DOORGEBOEKT. That
	 *     endpoint's schema documents no posted-status field, so a positive
	 *     result here is still not proof; only bookingStatusList[].success
	 *     from a real book_through() response may ever set BOOKED.
	 */
	public function recover_bookthrough_queue_entry( $order, $actor_id = 0 ) {
		$eligibility = $this->bookthrough_recovery_eligibility( $order );
		if ( empty( $eligibility['eligible'] ) ) {
			return array( 'ok' => false, 'reason' => isset( $eligibility['reason'] ) ? $eligibility['reason'] : 'not_eligible' );
		}

		$dossier_id  = $eligibility['dossier_id'];
		$bookyear_id = $eligibility['bookyear_id'];
		$journal_key = $eligibility['journal'];
		$document_nr = $eligibility['document_nr'];
		$lock        = $this->locks->acquire( $dossier_id, $bookyear_id, $journal_key );
		if ( '' === $lock ) {
			return array( 'ok' => false, 'reason' => 'route_locked' );
		}

		try {
			$token = $this->tokens->get_dossier_token();
			if ( '' === $token ) {
				$token = $this->restore_dossier_session( $dossier_id );
			}
			if ( '' === $token ) {
				return array( 'ok' => false, 'reason' => 'auth_required' );
			}

			$reconciliation = $this->attempt_bookthrough_reconciliation( $order, $dossier_id, $bookyear_id, $journal_key, $document_nr, $token );
			if ( empty( $reconciliation['confirmed'] ) ) {
				$reason = isset( $reconciliation['reason'] ) ? sanitize_key( (string) $reconciliation['reason'] ) : 'unexpected';
				if ( 'not_found' === $reason ) {
					$order->add_order_note(
						sprintf(
							/* translators: 1: journal, 2: document number. */
							__( 'B.R.O.S. herstel geweigerd: Octopus meldt dat boeking %1$s/%2$d niet bestaat (GET /buysellbookings: niet gevonden). Uitvoeren (F12) is blijkbaar niet gelukt. Er is niets bevestigd, niets gewijzigd en de wachtrij blijft intact.', 'bros-webshop-connector-for-octopus' ),
							$journal_key,
							$document_nr
						)
					);
				} else {
					$order->add_order_note(
						sprintf(
							/* translators: 1: journal, 2: document number, 3: technical reason. */
							__( 'B.R.O.S. herstel niet afgerond: de verplichte technische controle bij Octopus voor boeking %1$s/%2$d kon geen uitsluitsel geven (%3$s). Er is niets bevestigd en niets gewijzigd; probeer het later opnieuw.', 'bros-webshop-connector-for-octopus' ),
							$journal_key,
							$document_nr,
							$reason
						)
					);
				}
				$this->logger->warning(
					'Manual F12 recovery refused: mandatory read-only GET /buysellbookings check did not confirm an exact match.',
					array(
						'actor_user_id'          => absint( $actor_id ),
						'route'                  => array( 'dossier_id' => $dossier_id, 'bookyear_id' => $bookyear_id, 'journal' => $journal_key ),
						'order_id'               => absint( $order->get_id() ),
						'document_nr'            => $document_nr,
						'reconciliation_reason'  => $reason,
					)
				);
				return array( 'ok' => false, 'reason' => 'not_found' === $reason ? 'not_found_in_octopus' : $reason );
			}

			/*
			 * Confirmed (found + exact match). The administrator's claim is no
			 * longer unverified guesswork, but it is still not definitive proof
			 * (see method docblock) - the local bookkeeping state and write
			 * queue are updated, exactly as before, but the resulting status is
			 * MANUAL_CONFIRMED_UNVERIFIED, never BOOKED/DOORGEBOEKT.
			 */
			$removed = $this->bookthrough_queue->remove_order_for_recovery( $order->get_id(), $dossier_id, $bookyear_id, $journal_key, $document_nr );
			if ( empty( $removed['removed'] ) ) {
				return array( 'ok' => false, 'reason' => isset( $removed['reason'] ) ? $removed['reason'] : 'queue_remove_failed' );
			}

			$now = current_time( 'mysql', true );
			$order->update_meta_data( '_bros_octopus_free_status', 'MANUAL_CONFIRMED_UNVERIFIED' );
			$order->update_meta_data( '_bros_octopus_free_bookthrough_status', 'MANUAL_CONFIRMED_UNVERIFIED' );
			$order->update_meta_data( '_bros_octopus_free_bookthrough_comment', __( 'Handmatige Octopus-doorboeking door beheerder bevestigd en technisch teruggelezen (gevonden, exacte match bij GET /buysellbookings). Dit is geen bewijs van boeking.', 'bros-webshop-connector-for-octopus' ) );
			$order->update_meta_data( '_bros_octopus_free_bookthrough_at', $now );
			$order->update_meta_data( '_bros_octopus_free_manual_bookthrough_confirmed_at', $now );
			$order->update_meta_data( '_bros_octopus_free_manual_bookthrough_confirmed_by', absint( $actor_id ) );
			$order->delete_meta_data( '_bros_octopus_free_support_code' );
			$order->update_meta_data( '_bros_octopus_free_last_message', __( 'De bestaande Octopus-factuur is door de beheerder als handmatig doorgeboekt bevestigd en door B.R.O.S. teruggelezen bij Octopus (gevonden, exacte match). Dit is een technische aanwijzing, geen bewijs van boeking - de status blijft daarom "Handmatig uitgevoerd - niet technisch geverifieerd" tot een echte doorboek-respons dit bevestigt.', 'bros-webshop-connector-for-octopus' ) );

			// Manual F12 does not prove that attachUbl=true ran through our API.
			// Request the existing safe post-booking DMS backfill path instead of
			// falsely claiming a native attachment already exists.
			$order->update_meta_data( '_bros_octopus_free_dms_attachment_status', 'WACHT OP BACKFILL' );
			$order->update_meta_data( '_bros_octopus_free_dms_attachment_mode', '' );
			$order->update_meta_data( '_bros_octopus_free_dms_backfill_requested', 'yes' );
			$order->save();

			$this->bookthrough_queue->clear_route_blocker( $dossier_id, $bookyear_id, $journal_key, $order->get_id() );
			$this->bookthrough_queue->register_manual_unverified( 'order', $order->get_id(), 0, $dossier_id, $bookyear_id, $journal_key, $document_nr );
		} finally {
			$this->locks->release( $dossier_id, $bookyear_id, $journal_key, $lock );
		}

		$remaining = $this->bookthrough_queue->count_for( $dossier_id, $bookyear_id, $journal_key );
		$schedule  = $remaining > 0
			? $this->bookthrough_queue->schedule_recovery_route( $dossier_id, $bookyear_id, $journal_key )
			: array( 'scheduled' => false, 'existing' => false, 'action_id' => 0, 'reason' => 'queue_empty' );
		if ( $remaining > 0 && empty( $schedule['scheduled'] ) ) {
			$this->mark_route_scheduling_required( $dossier_id, $bookyear_id, $journal_key );
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: journal, 2: document number, 3: order ID. */
				__( 'B.R.O.S. herstel: beheerder bevestigde dat bestaande Octopus-factuur %1$s/%2$d voor WooCommerce-order #%3$d handmatig met F12 is doorgeboekt. B.R.O.S. vond bij Octopus een exact overeenkomende boeking (GET /buysellbookings), maar dat is geen technisch bewijs van boeking. Status: "Handmatig uitgevoerd - niet technisch geverifieerd". Alleen de lokale B.R.O.S.-status en wachtrij zijn bijgewerkt; er is geen nieuwe factuur gemaakt en geen tweede doorboek-write uitgevoerd. B.R.O.S. blijft dit document periodiek read-only controleren.', 'bros-webshop-connector-for-octopus' ),
				$journal_key,
				$document_nr,
				absint( $order->get_id() )
			)
		);

		$this->logger->info(
			'Manual Octopus F12 posting confirmed by administrator and technically confirmed as found (exact match); local queue state recovered without a book-through write. Status set to MANUAL_CONFIRMED_UNVERIFIED, not BOOKED.',
			array(
				'actor_user_id' => absint( $actor_id ),
				'route'         => array( 'dossier_id' => $dossier_id, 'bookyear_id' => $bookyear_id, 'journal' => $journal_key ),
				'order_id'      => absint( $order->get_id() ),
				'document_nr'   => $document_nr,
				'remaining'     => $remaining,
			)
		);

		// Continue the existing post-booking pipeline. maybe_bookthrough() is a
		// no-op because the local status is no longer eligible for automatic
		// book-through; the requested DMS backfill and normal delivery checks
		// can safely continue exactly as before this change.
		$this->ensure_post_invoice_pipeline( $order );

		return array( 'ok' => true, 'reason' => 'manual_confirmed_unverified', 'remaining' => $remaining, 'scheduled' => ! empty( $schedule['scheduled'] ) );
	}

	/**
	 * 1.0.49-test: refund-scoped mirror of bookthrough_recovery_eligibility(),
	 * for the credit-note manual bookthrough recovery route (BROS-OCT-INV-210
	 * equivalent for credit notes). Gated on the refund's own
	 * `_bros_octopus_free_credit_bookthrough_status` -- the ONLY value
	 * refund_manual_bookthrough_required() ever sets it to for this case --
	 * plus a matching, still-present BookThroughQueue entry for this refund.
	 */
	public function credit_bookthrough_recovery_eligibility( $order, $refund ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) || ! is_object( $refund ) || ! method_exists( $refund, 'get_id' ) ) {
			return array( 'eligible' => false, 'reason' => 'invalid_order' );
		}
		if ( 'MANUAL_BOOKTHROUGH_REQUIRED' !== strtoupper( (string) $refund->get_meta( '_bros_octopus_free_credit_bookthrough_status', true ) ) ) {
			return array( 'eligible' => false, 'reason' => 'not_manual_post_confirmation_case' );
		}

		$dossier_id  = absint( $refund->get_meta( '_bros_octopus_free_credit_dossier_id', true ) );
		$bookyear_id = absint( $refund->get_meta( '_bros_octopus_free_credit_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $refund->get_meta( '_bros_octopus_free_credit_journal', true ) ) );
		$document_nr = absint( $refund->get_meta( '_bros_octopus_free_credit_document_nr', true ) );
		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 ) {
			return array( 'eligible' => false, 'reason' => 'invalid_invoice_identity' );
		}

		$entry = $this->bookthrough_queue->refund_entry( $refund->get_id() );
		if (
			empty( $entry )
			|| absint( $entry['dossier_id'] ) !== $dossier_id
			|| absint( $entry['bookyear_id'] ) !== $bookyear_id
			|| strtoupper( sanitize_text_field( (string) $entry['journal'] ) ) !== $journal_key
			|| absint( $entry['document_nr'] ) !== $document_nr
		) {
			return array( 'eligible' => false, 'reason' => 'queue_entry_mismatch' );
		}

		return array(
			'eligible'    => true,
			'reason'      => 'eligible',
			'dossier_id'  => $dossier_id,
			'bookyear_id' => $bookyear_id,
			'journal'     => $journal_key,
			'document_nr' => $document_nr,
			'entry'       => $entry,
		);
	}

	/**
	 * 1.0.49-test: refund-scoped mirror of recover_bookthrough_queue_entry(),
	 * for the credit-note manual bookthrough recovery route.
	 *
	 * Root cause this exists for: once a credit note is posted directly in
	 * Octopus's own UI via Uitvoeren (F12), a subsequent book_through() call
	 * (the live "Opnieuw controleren" re-check, process_bookthrough_batch())
	 * has nothing left to report for that document -- there is nothing left
	 * to book -- so it keeps returning the same BOOKTHROUGH_UNCERTAIN result
	 * forever, and refund_manual_bookthrough_required() keeps re-writing the
	 * identical MANUAL_BOOKTHROUGH_REQUIRED state. This mirrors exactly what
	 * recover_bookthrough_queue_entry() already does for invoices: remove the
	 * matching queue entry, record the explicit administrator confirmation,
	 * and never call create() or book_through() again for this document.
	 *
	 * 1.0.50-test correction (root cause: WooCommerce order #210 / refund #211
	 * / Octopus V5/11 - this exact route showed "Creditnota doorgeboekt" for a
	 * credit note Octopus never posted, because the F12 the administrator
	 * believed had succeeded had not). The paragraph that used to be here
	 * claimed human confirmation alone was sufficient authority; that was the
	 * bug. GET /buysellbookings still cannot independently prove a posted
	 * state (no such field exists in its schema), but it CAN prove the
	 * opposite - a 404 is unambiguous non-existence - so it is now a mandatory
	 * gate: see attempt_bookthrough_reconciliation() below, reused here
	 * unchanged. A 404 refuses the claim outright; an inconclusive result
	 * changes nothing; only "found + exact match" proceeds, and even then only
	 * as far as MANUAL_CONFIRMED_UNVERIFIED, never CREDIT_NOTE_BOOKED.
	 */
	public function recover_credit_bookthrough_queue_entry( $order, $refund, $actor_id = 0 ) {
		$eligibility = $this->credit_bookthrough_recovery_eligibility( $order, $refund );
		if ( empty( $eligibility['eligible'] ) ) {
			return array( 'ok' => false, 'reason' => isset( $eligibility['reason'] ) ? $eligibility['reason'] : 'not_eligible' );
		}

		$dossier_id  = $eligibility['dossier_id'];
		$bookyear_id = $eligibility['bookyear_id'];
		$journal_key = $eligibility['journal'];
		$document_nr = $eligibility['document_nr'];
		$lock        = $this->locks->acquire( $dossier_id, $bookyear_id, $journal_key );
		if ( '' === $lock ) {
			return array( 'ok' => false, 'reason' => 'route_locked' );
		}

		try {
			/*
			 * 1.0.50-test (root cause: WooCommerce order #210 / refund #211 /
			 * Octopus V5/11 - the incident this whole route was audited over).
			 * Same mandatory gate as recover_bookthrough_queue_entry() above,
			 * reusing the identical shared read-only check
			 * (attempt_bookthrough_reconciliation() - GET /buysellbookings
			 * only, never a write). The reconciliation cooldown/timestamp is
			 * tracked on the refund object here, not the parent order, so it
			 * never collides with the order's own (separate) invoice
			 * reconciliation cooldown.
			 */
			$token = $this->tokens->get_dossier_token();
			if ( '' === $token ) {
				$token = $this->restore_dossier_session( $dossier_id );
			}
			if ( '' === $token ) {
				return array( 'ok' => false, 'reason' => 'auth_required' );
			}

			$reconciliation = $this->attempt_bookthrough_reconciliation( $refund, $dossier_id, $bookyear_id, $journal_key, $document_nr, $token );
			if ( empty( $reconciliation['confirmed'] ) ) {
				$reason = isset( $reconciliation['reason'] ) ? sanitize_key( (string) $reconciliation['reason'] ) : 'unexpected';
				if ( 'not_found' === $reason ) {
					$order->add_order_note(
						sprintf(
							/* translators: 1: journal, 2: document number. */
							__( 'B.R.O.S. herstel geweigerd: Octopus meldt dat boeking %1$s/%2$d niet bestaat (GET /buysellbookings: niet gevonden). Uitvoeren (F12) is blijkbaar niet gelukt. Er is niets bevestigd, niets gewijzigd en de wachtrij blijft intact.', 'bros-webshop-connector-for-octopus' ),
							$journal_key,
							$document_nr
						)
					);
				} else {
					$order->add_order_note(
						sprintf(
							/* translators: 1: journal, 2: document number, 3: technical reason. */
							__( 'B.R.O.S. herstel niet afgerond: de verplichte technische controle bij Octopus voor boeking %1$s/%2$d kon geen uitsluitsel geven (%3$s). Er is niets bevestigd en niets gewijzigd; probeer het later opnieuw.', 'bros-webshop-connector-for-octopus' ),
							$journal_key,
							$document_nr,
							$reason
						)
					);
				}
				$this->logger->warning(
					'Manual F12 credit-note recovery refused: mandatory read-only GET /buysellbookings check did not confirm an exact match.',
					array(
						'actor_user_id'         => absint( $actor_id ),
						'route'                 => array( 'dossier_id' => $dossier_id, 'bookyear_id' => $bookyear_id, 'journal' => $journal_key ),
						'order_id'              => absint( $order->get_id() ),
						'refund_id'             => absint( $refund->get_id() ),
						'document_nr'           => $document_nr,
						'reconciliation_reason' => $reason,
					)
				);
				return array( 'ok' => false, 'reason' => 'not_found' === $reason ? 'not_found_in_octopus' : $reason );
			}

			$removed = $this->bookthrough_queue->remove_refund_for_recovery( $refund->get_id(), $dossier_id, $bookyear_id, $journal_key, $document_nr );
			if ( empty( $removed['removed'] ) ) {
				return array( 'ok' => false, 'reason' => isset( $removed['reason'] ) ? $removed['reason'] : 'queue_remove_failed' );
			}

			$now = current_time( 'mysql', true );
			$refund->update_meta_data( '_bros_octopus_free_credit_status', 'MANUAL_CONFIRMED_UNVERIFIED' );
			$refund->update_meta_data( '_bros_octopus_free_credit_bookthrough_status', 'MANUAL_CONFIRMED_UNVERIFIED' );
			$refund->update_meta_data( '_bros_octopus_free_credit_bookthrough_at', $now );
			$refund->update_meta_data( '_bros_octopus_free_credit_manual_bookthrough_confirmed_at', $now );
			$refund->update_meta_data( '_bros_octopus_free_credit_manual_bookthrough_confirmed_by', absint( $actor_id ) );
			$refund->delete_meta_data( '_bros_octopus_free_credit_support_code' );
			$refund->update_meta_data( '_bros_octopus_free_credit_last_message', __( 'De bestaande Octopus-creditnota is door de beheerder als handmatig doorgeboekt bevestigd en door B.R.O.S. teruggelezen bij Octopus (gevonden, exacte match bij GET /buysellbookings). Dit is geen bewijs van boeking.', 'bros-webshop-connector-for-octopus' ) );

			// Manual F12 does not prove that attachUbl=true ran through our API
			// -- same reasoning as the invoice route above. Request the existing
			// safe post-booking DMS backfill path instead of claiming a native
			// attachment that cannot be proven.
			$refund->update_meta_data( '_bros_octopus_free_credit_dms_status', 'WACHT OP BACKFILL' );
			$refund->update_meta_data( '_bros_octopus_free_credit_dms_mode', '' );
			$refund->save();

			if ( is_object( $order ) && method_exists( $order, 'update_meta_data' ) ) {
				$order->update_meta_data( '_bros_octopus_free_status', 'CREDIT_NOTE_MANUAL_CONFIRMED_UNVERIFIED' );
				$order->update_meta_data( '_bros_octopus_free_credit_note_status', 'MANUAL_CONFIRMED_UNVERIFIED' );
				$order->update_meta_data( '_bros_octopus_free_credit_note_bookthrough_status', 'MANUAL_CONFIRMED_UNVERIFIED' );
				$order->update_meta_data( '_bros_octopus_free_credit_note_dms_status', 'WACHT OP BACKFILL' );
				$order->update_meta_data( '_bros_octopus_free_credit_note_processed_at', $now );
				$order->delete_meta_data( '_bros_octopus_free_support_code' );
				$order->update_meta_data( '_bros_octopus_free_last_message', __( 'De bestaande Octopus-creditnota is door de beheerder als handmatig doorgeboekt bevestigd en door B.R.O.S. teruggelezen bij Octopus (gevonden, exacte match). Dit is een technische aanwijzing, geen bewijs van boeking - de status blijft daarom "Handmatig uitgevoerd - niet technisch geverifieerd" tot een echte doorboek-respons dit bevestigt.', 'bros-webshop-connector-for-octopus' ) );
				$order->save();
			}

			$this->bookthrough_queue->clear_route_blocker( $dossier_id, $bookyear_id, $journal_key, $order->get_id() );
			$this->bookthrough_queue->register_manual_unverified( 'refund', $order->get_id(), $refund->get_id(), $dossier_id, $bookyear_id, $journal_key, $document_nr );
		} finally {
			$this->locks->release( $dossier_id, $bookyear_id, $journal_key, $lock );
		}

		$remaining = $this->bookthrough_queue->count_for( $dossier_id, $bookyear_id, $journal_key );
		$schedule  = $remaining > 0
			? $this->bookthrough_queue->schedule_recovery_route( $dossier_id, $bookyear_id, $journal_key )
			: array( 'scheduled' => false, 'existing' => false, 'action_id' => 0, 'reason' => 'queue_empty' );
		if ( $remaining > 0 && empty( $schedule['scheduled'] ) ) {
			$this->mark_route_scheduling_required( $dossier_id, $bookyear_id, $journal_key );
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: journal, 2: document number, 3: order ID. */
				__( 'B.R.O.S. herstel: beheerder bevestigde dat bestaande Octopus-creditnota %1$s/%2$d voor WooCommerce-order #%3$d handmatig met F12 is doorgeboekt. B.R.O.S. vond bij Octopus een exact overeenkomende boeking (GET /buysellbookings), maar dat is geen technisch bewijs van boeking. Status: "Handmatig uitgevoerd - niet technisch geverifieerd". Alleen de lokale B.R.O.S.-status en wachtrij zijn bijgewerkt; er is geen nieuwe creditnota gemaakt en geen tweede doorboek-write uitgevoerd. B.R.O.S. blijft dit document periodiek read-only controleren.', 'bros-webshop-connector-for-octopus' ),
				$journal_key,
				$document_nr,
				absint( $order->get_id() )
			)
		);

		$this->logger->info(
			'Manual Octopus F12 credit-note posting confirmed by administrator and technically confirmed as found (exact match); local queue state recovered without a book-through write. Status set to CREDIT_NOTE_MANUAL_CONFIRMED_UNVERIFIED, not CREDIT_NOTE_BOOKED.',
			array(
				'actor_user_id' => absint( $actor_id ),
				'route'         => array( 'dossier_id' => $dossier_id, 'bookyear_id' => $bookyear_id, 'journal' => $journal_key ),
				'order_id'      => absint( $order->get_id() ),
				'refund_id'     => absint( $refund->get_id() ),
				'document_nr'   => $document_nr,
				'remaining'     => $remaining,
			)
		);

		// Continue the existing post-booking pipeline (PDF/DMS backfill etc.).
		// maybe_bookthrough_credit_note() is a no-op because the local status
		// is no longer eligible for automatic book-through.
		$this->ensure_credit_note_pipeline( $order, $refund );

		return array( 'ok' => true, 'reason' => 'manual_confirmed_unverified', 'remaining' => $remaining, 'scheduled' => ! empty( $schedule['scheduled'] ) );
	}

	/**
	 * Validate the immutable identity and current delivery state required for
	 * an explicit "skip local invoice delivery" administrator recovery. No
	 * Octopus, Peppol or mail call is made here.
	 */
	public function b2c_delivery_skip_eligibility( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return array( 'eligible' => false, 'reason' => 'invalid_order' );
		}

		$dossier_id  = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		$bookyear_id = absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) );
		$document_nr = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 ) {
			return array( 'eligible' => false, 'reason' => 'invalid_invoice_identity' );
		}

		if ( 'yes' !== (string) $order->get_meta( '_bros_octopus_free_b2c_delivery_required', true ) ) {
			return array( 'eligible' => false, 'reason' => 'delivery_not_required' );
		}

		$email_status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_b2c_email_status', true ) );
		if ( 'SENT' === $email_status ) {
			return array( 'eligible' => false, 'reason' => 'already_sent' );
		}
		if ( 'MANUALLY_SKIPPED' === $email_status ) {
			return array( 'eligible' => false, 'reason' => 'already_skipped' );
		}

		return array(
			'eligible'    => true,
			'reason'      => 'eligible',
			'dossier_id'  => $dossier_id,
			'bookyear_id' => $bookyear_id,
			'journal'     => $journal_key,
			'document_nr' => $document_nr,
		);
	}

	/**
	 * Explicit administrator recovery: marks an order's local PDF invoice
	 * e-mail as manually handled so it no longer blocks later invoices in
	 * the same dossier/bookyear/journal route via DeliverySequenceGuard.
	 * This never claims the invoice was actually sent, never touches the
	 * invoice identity or accounting status, and never contacts Octopus,
	 * Peppol or the mail transport.
	 */
	public function skip_b2c_delivery( $order, $actor_id = 0 ) {
		$eligibility = $this->b2c_delivery_skip_eligibility( $order );
		if ( empty( $eligibility['eligible'] ) ) {
			return array( 'ok' => false, 'reason' => isset( $eligibility['reason'] ) ? $eligibility['reason'] : 'not_eligible' );
		}

		$previous_status      = strtoupper( (string) $order->get_meta( '_bros_octopus_free_b2c_email_status', true ) );
		$current_support_code = (string) $order->get_meta( '_bros_octopus_free_support_code', true );

		$order->update_meta_data( '_bros_octopus_free_b2c_email_status', 'MANUALLY_SKIPPED' );
		$order->update_meta_data( '_bros_octopus_free_b2c_delivery_required', 'no' );
		$order->update_meta_data( '_bros_octopus_free_b2c_delivery_skipped_at', current_time( 'mysql', true ) );
		$order->update_meta_data( '_bros_octopus_free_b2c_delivery_skipped_by', absint( $actor_id ) );

		// 1.0.43-test: this explicit recovery action resolves the local-delivery
		// problem itself. Do not leave an old SEND-201..SEND-207 support code or
		// stale predecessor metadata behind after the administrator has confirmed
		// that local delivery is handled. Accounting remains authoritative and is
		// never changed by this action; only when the invoice was already posted do
		// we restore the overall visual status from ACTION_REQUIRED to BOOKED.
		$local_delivery_codes = array(
			SupportCode::B2C_EMAIL_INVALID,
			SupportCode::B2C_EMAIL_FAILED,
			SupportCode::B2C_EMAIL_UNCERTAIN,
			SupportCode::DELIVERY_SEQUENCE_BLOCKED,
			SupportCode::B2C_DELIVERY_BLOCKED,
			SupportCode::DELIVERY_RETRY_SCHEDULING_FAILED,
			SupportCode::DELIVERY_RETRY_EXHAUSTED,
		);
		if ( in_array( $current_support_code, $local_delivery_codes, true ) ) {
			$order->delete_meta_data( '_bros_octopus_free_support_code' );
			$order->delete_meta_data( '_bros_octopus_free_b2c_sequence_blocking_order' );
			$order->delete_meta_data( '_bros_octopus_free_b2c_sequence_blocking_doc' );
			$order->delete_meta_data( '_bros_octopus_free_b2c_sequence_wait_count' );
			$order->delete_meta_data( '_bros_octopus_free_b2c_sequence_recovered_from_order' );
			$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Local invoice delivery manually skipped. Later invoices in this route are no longer blocked by it.', 'bros-webshop-connector-for-octopus' ) );

			if ( 'DOORGEBOEKT' === strtoupper( (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true ) ) ) {
				$order->update_meta_data( '_bros_octopus_free_status', 'BOOKED' );
			}
		}

		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: 1: journal, 2: document number, 3: previous local delivery status. */
				__( 'B.R.O.S. audit: local invoice delivery for %1$s/%2$d was manually marked as handled (previous status: %3$s). This does not mean the invoice was actually sent by this action; nothing was created, deleted, booked or sent.', 'bros-webshop-connector-for-octopus' ),
				$eligibility['journal'],
				$eligibility['document_nr'],
				'' !== $previous_status ? $previous_status : '-'
			)
		);

		$this->logger->info(
			'Local B2C invoice delivery manually marked as handled by an administrator.',
			array(
				'actor_user_id'   => absint( $actor_id ),
				'order_id'        => absint( $order->get_id() ),
				'document_nr'     => $eligibility['document_nr'],
				'journal'         => $eligibility['journal'],
				'previous_status' => $previous_status,
				'new_status'      => 'MANUALLY_SKIPPED',
			)
		);

		$this->wake_delivery_chain_after_resolution( $order );

		return array( 'ok' => true, 'reason' => 'skipped' );
	}

	/**
	 * Eligibility for the "Octopus-verzending opnieuw proberen" recovery
	 * action (BROS-OCT-PEPPOL-202 / WooCommerce #47914 live incident).
	 * Deliberately narrow: only a DEFINITIVE, non-uncertain NOT_SENT result
	 * (maybe_send_via_octopus() sets exactly this status/code combination)
	 * is eligible. Any uncertain, in-flight or already-delivered status
	 * (REQUEST_UNCERTAIN, SENDING, REQUESTED, WAITING_DELIVERY,
	 * DELIVERED_PEPPOL, DELIVERED_EMAIL, READY_RETRY) is excluded, because
	 * Octopus support confirmed a Peppol send cannot safely be repeated once
	 * it may have reached Octopus.
	 */
	public function octopus_send_retry_eligibility( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return array( 'eligible' => false, 'reason' => 'invalid_order' );
		}

		if ( 'DOORGEBOEKT' !== strtoupper( (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true ) ) ) {
			return array( 'eligible' => false, 'reason' => 'not_booked' );
		}

		if ( 'FAILED' !== strtoupper( (string) $order->get_meta( '_bros_octopus_free_octopus_send_status', true ) ) ) {
			return array( 'eligible' => false, 'reason' => 'send_status_not_failed' );
		}

		if ( SupportCode::PEPPOL_SEND_FAILED !== (string) $order->get_meta( '_bros_octopus_free_support_code', true ) ) {
			return array( 'eligible' => false, 'reason' => 'support_code_mismatch' );
		}

		$dossier_id  = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		$bookyear_id = absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) );
		$document_nr = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 ) {
			return array( 'eligible' => false, 'reason' => 'invalid_invoice_identity' );
		}

		return array(
			'eligible'    => true,
			'reason'      => 'eligible',
			'dossier_id'  => $dossier_id,
			'bookyear_id' => $bookyear_id,
			'journal'     => $journal_key,
			'document_nr' => $document_nr,
		);
	}

	/**
	 * Makes a definitively-NOT_SENT Octopus delivery retryable and
	 * immediately re-runs the existing, unmodified post-invoice pipeline so
	 * the existing maybe_send_via_octopus()/send_invoice() code path is
	 * reused as-is. Never creates an invoice, never books, never touches
	 * reconciliation, DMS status or order amounts, and never changes the
	 * Octopus relation. Re-validates eligibility itself (never trusts a
	 * caller's earlier check), so this is safe to call directly.
	 */
	public function retry_octopus_send( $order, $actor_id = 0 ) {
		$eligibility = $this->octopus_send_retry_eligibility( $order );
		if ( empty( $eligibility['eligible'] ) ) {
			return array( 'ok' => false, 'reason' => isset( $eligibility['reason'] ) ? $eligibility['reason'] : 'not_eligible' );
		}

		$order->delete_meta_data( '_bros_octopus_free_octopus_send_status' );
		$order->delete_meta_data( '_bros_octopus_free_support_code' );
		$order->update_meta_data( '_bros_octopus_free_send_retry_requested_at', current_time( 'mysql', true ) );
		$order->update_meta_data( '_bros_octopus_free_send_retry_requested_by', absint( $actor_id ) );
		$order->save();

		$order->add_order_note(
			__( 'B.R.O.S. herstelactie: beheerder bevestigde dat de oorzaak van de eerdere NOT_SENT-verzending is verholpen. Octopus-verzending wordt eenmalig opnieuw geprobeerd.', 'bros-webshop-connector-for-octopus' )
		);

		$this->logger->info(
			'Administrator manually cleared a definitive NOT_SENT Octopus send failure and requested one retry.',
			array(
				'actor_user_id' => absint( $actor_id ),
				'order_id'      => absint( $order->get_id() ),
				'dossier_id'    => $eligibility['dossier_id'],
				'journal'       => $eligibility['journal'],
				'document_nr'   => $eligibility['document_nr'],
			)
		);

		// Reuses the existing, unmodified pipeline: process() already routes
		// an order with an existing invoice identity through the duplicate
		// guard straight to ensure_post_invoice_pipeline(), which is what
		// calls maybe_send_via_octopus() -> send_invoice(). No new send code.
		$this->process( $order );

		// 1.0.54-test: process() operates on this same $order instance, so its
		// in-memory meta already reflects the outcome of this retry. Without
		// this check the caller could only ever report "retried", even when
		// Octopus rejected the retry again with the exact same NOT_SENT cause
		// (e.g. the relation still is not set up for electronic delivery).
		$retry_status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_octopus_send_status', true ) );
		$retry_code   = (string) $order->get_meta( '_bros_octopus_free_support_code', true );
		if ( 'FAILED' === $retry_status && SupportCode::PEPPOL_SEND_FAILED === $retry_code ) {
			return array( 'ok' => true, 'reason' => 'retried_still_failed' );
		}

		return array( 'ok' => true, 'reason' => 'retried' );
	}

	/**
	 * For an order that may be waiting behind an earlier, undelivered local
	 * invoice (WAITING_DELIVERY_SEQUENCE / BROS-OCT-SEND-204), re-checks the
	 * blocking order's CURRENT state live (never a stale cached value) so
	 * the admin screen stops showing the blocker the moment it is resolved,
	 * independently of when the blocked order's own retry next runs.
	 */
	public function b2c_delivery_blocker_for_order( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return array();
		}

		$blocking_order_id = absint( $order->get_meta( '_bros_octopus_free_b2c_sequence_blocking_order', true ) );
		$blocking_doc       = absint( $order->get_meta( '_bros_octopus_free_b2c_sequence_blocking_doc', true ) );
		if ( $blocking_order_id <= 0 ) {
			return array();
		}

		$blocking_order = function_exists( 'wc_get_order' ) ? wc_get_order( $blocking_order_id ) : false;
		if ( ! $blocking_order ) {
			return array();
		}

		if ( 'yes' !== (string) $blocking_order->get_meta( '_bros_octopus_free_b2c_delivery_required', true ) ) {
			return array();
		}

		$blocking_status = strtoupper( (string) $blocking_order->get_meta( '_bros_octopus_free_b2c_email_status', true ) );
		if ( in_array( $blocking_status, array( 'SENT', 'MANUALLY_SKIPPED' ), true ) ) {
			return array();
		}

		return array(
			'blocking_order_id' => $blocking_order_id,
			'blocking_doc'      => $blocking_doc,
			'blocking_journal'  => strtoupper( (string) $blocking_order->get_meta( '_bros_octopus_free_invoice_journal', true ) ),
			'blocking_status'   => $blocking_status,
			'edit_url'          => $this->order_edit_url( $blocking_order, $blocking_order_id ),
		);
	}

	/**
	 * Storage-model-agnostic admin edit URL for an order: delegates to
	 * WooCommerce's own `WC_Order::get_edit_order_url()`, which resolves
	 * correctly for both HPOS and legacy (post-based) storage without this
	 * plugin needing to know or assume which one is active - this primary
	 * route is unchanged.
	 *
	 * v1.0.4 round 2: the fallback (only used when that method is
	 * unavailable, e.g. a very old WooCommerce version) previously
	 * hand-built an HPOS-only URL even on legacy storage. It now checks
	 * WooCommerce's own storage-detection API and builds the matching
	 * legacy post-edit URL instead when custom order tables are not active.
	 */
	private function order_edit_url( $order, $order_id ) {
		if ( is_object( $order ) && method_exists( $order, 'get_edit_order_url' ) ) {
			$url = $order->get_edit_order_url();
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}

		if ( ! function_exists( 'admin_url' ) ) {
			return '';
		}

		if ( $this->hpos_storage_active() ) {
			return admin_url( 'admin.php?page=wc-orders&action=edit&id=' . absint( $order_id ) );
		}

		return admin_url( 'post.php?post=' . absint( $order_id ) . '&action=edit' );
	}

	/**
	 * Find one older B.R.O.S.-managed invoice in the same accounting route
	 * that is locally still awaiting book-through but is missing from the
	 * current eligible queue prefix. Such a row indicates queue-state drift
	 * and must stop the write before a later document can overtake it.
	 *
	 * The lookup is route-scoped, capped at one row and storage-aware. It
	 * never treats historical rows with no explicit book-through state as
	 * blockers.
	 */
	private function find_unqueued_bookthrough_predecessor( $dossier_id, $bookyear_id, $journal_key, $to_document_nr, array $eligible ) {
		$dossier_id     = absint( $dossier_id );
		$bookyear_id    = absint( $bookyear_id );
		$journal_key    = strtoupper( sanitize_text_field( (string) $journal_key ) );
		$to_document_nr = absint( $to_document_nr );
		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal_key || $to_document_nr <= 1 ) {
			return null;
		}

		$eligible_order_ids = array();
		foreach ( $eligible as $entry ) {
			if ( is_array( $entry ) && isset( $entry['order_id'] ) ) {
				$eligible_order_ids[] = absint( $entry['order_id'] );
			}
		}
		$eligible_order_ids = array_values( array_unique( array_filter( $eligible_order_ids ) ) );

		$meta_query = array(
			'relation' => 'AND',
			array( 'key' => '_bros_octopus_free_invoice_dossier_id', 'value' => $dossier_id, 'compare' => '=', 'type' => 'NUMERIC' ),
			array( 'key' => '_bros_octopus_free_invoice_bookyear_id', 'value' => $bookyear_id, 'compare' => '=', 'type' => 'NUMERIC' ),
			array( 'key' => '_bros_octopus_free_invoice_journal', 'value' => $journal_key, 'compare' => '=' ),
			array( 'key' => '_bros_octopus_free_invoice_document_nr', 'value' => $to_document_nr, 'compare' => '<', 'type' => 'NUMERIC' ),
			array(
				'key'     => '_bros_octopus_free_bookthrough_status',
				'value'   => array( 'WACHT OP BATCH', 'SCHEDULING REQUIRED', 'BLOKKEERD BEDRAG' ),
				'compare' => 'IN',
			),
		);

		$candidate = false;
		if ( $this->hpos_storage_active() && function_exists( 'wc_get_orders' ) ) {
			$args = array(
				'limit'      => 1,
				'return'     => 'objects',
				'orderby'    => 'meta_value_num',
				'meta_key'   => '_bros_octopus_free_invoice_document_nr', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- narrow route-scoped integrity lookup capped at one row.
				'order'      => 'ASC',
				'meta_query' => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- narrow route-scoped integrity lookup capped at one row.
			);
			if ( ! empty( $eligible_order_ids ) ) {
				$args['exclude'] = $eligible_order_ids;
			}
			$orders    = wc_get_orders( $args );
			$candidate = is_array( $orders ) && ! empty( $orders ) ? reset( $orders ) : false;
		} elseif ( function_exists( 'get_posts' ) && function_exists( 'wc_get_order' ) ) {
			$args = array(
				'post_type'      => 'shop_order',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'orderby'        => 'meta_value_num',
				'meta_key'       => '_bros_octopus_free_invoice_document_nr', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- narrow route-scoped integrity lookup capped at one row.
				'order'          => 'ASC',
				'meta_query'     => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- narrow route-scoped integrity lookup capped at one row.
			);
			if ( ! empty( $eligible_order_ids ) ) {
				$args['post__not_in'] = $eligible_order_ids;
			}
			$ids = get_posts( $args );
			if ( is_array( $ids ) && ! empty( $ids ) ) {
				$candidate = wc_get_order( absint( reset( $ids ) ) );
			}
		}

		if ( ! is_object( $candidate ) || ! method_exists( $candidate, 'get_meta' ) || ! method_exists( $candidate, 'get_id' ) ) {
			return null;
		}
		$candidate_doc    = absint( $candidate->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		$candidate_status = strtoupper( sanitize_text_field( (string) $candidate->get_meta( '_bros_octopus_free_bookthrough_status', true ) ) );
		if (
			$candidate_doc <= 0
			|| $candidate_doc >= $to_document_nr
			|| ! in_array( $candidate_status, array( 'WACHT OP BATCH', 'SCHEDULING REQUIRED', 'BLOKKEERD BEDRAG' ), true )
			|| absint( $candidate->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) ) !== $dossier_id
			|| absint( $candidate->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) ) !== $bookyear_id
			|| strtoupper( (string) $candidate->get_meta( '_bros_octopus_free_invoice_journal', true ) ) !== $journal_key
		) {
			return null;
		}

		return $candidate;
	}

	/**
	 * Same WooCommerce storage-detection API used by DeliverySequenceGuard,
	 * kept here as its own private check because this fallback must not
	 * depend on the delivery-sequence collaborator.
	 */
	private function hpos_storage_active() {
		if (
			class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' )
		) {
			return (bool) \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		}
		return false;
	}

	/**
	 * Process one sequential Octopus book-through range for a dossier/journal.
	 * One call may book many queued invoices/credit notes. The queue deliberately
	 * stops before the first locally blocked document because Octopus processes
	 * this endpoint sequentially through toDocumentSeqNr.
	 */
	public function process_bookthrough_batch( $dossier_id = 0, $bookyear_id = 0, $journal_key = '' ) {
		$dossier_id  = absint( $dossier_id );
		$bookyear_id = absint( $bookyear_id );
		$journal_key = strtoupper( sanitize_text_field( (string) $journal_key ) );
		$queued      = $this->bookthrough_queue->pending_for( $dossier_id, $bookyear_id, $journal_key );
		$queued_before = count( $queued );
		$this->logger->info(
			'Book-through batch started.',
			array(
				'route'         => array( 'dossier_id' => $dossier_id, 'bookyear_id' => $bookyear_id, 'journal' => $journal_key ),
				'queued_before' => $queued_before,
			)
		);

		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal_key || ! $this->gate->can_bookthrough_dossier( $dossier_id ) || ! TestDossierPolicy::is_allowed( $dossier_id ) ) {
			$result = array( 'status' => 'blocked', 'message' => __( 'Batch geblokkeerd: dossier, boekjaar, dagboek of runtime-toestemming is niet geldig.', 'bros-webshop-connector-for-octopus' ), 'queued_before' => $queued_before, 'processed_count' => 0, 'api_called' => false );
			return $this->finish_bookthrough_batch( $dossier_id, $bookyear_id, $journal_key, $result );
		}
		if ( 0 === $queued_before ) {
			$result = array( 'status' => 'empty', 'message' => __( 'Geen facturen of creditnota’s wachten op doorboeken.', 'bros-webshop-connector-for-octopus' ), 'queued_before' => 0, 'processed_count' => 0, 'api_called' => false );
			return $this->finish_bookthrough_batch( $dossier_id, $bookyear_id, $journal_key, $result );
		}
		if ( ! $this->bookthrough_queue->can_call( $dossier_id ) ) {
			$result = array( 'status' => 'limit', 'message' => __( 'B.R.O.S. veiligheidsgrens voor Book through Invoices is vandaag bereikt. De wachtrij blijft intact.', 'bros-webshop-connector-for-octopus' ), 'queued_before' => $queued_before, 'processed_count' => 0, 'api_called' => false );
			return $this->finish_bookthrough_batch( $dossier_id, $bookyear_id, $journal_key, $result );
		}

		$lock = $this->locks->acquire( $dossier_id, $bookyear_id, $journal_key );
		if ( '' === $lock ) {
			$result = array( 'status' => 'locked', 'message' => __( 'Het verkoopdagboek is momenteel in gebruik. Er is geen Octopus-call uitgevoerd.', 'bros-webshop-connector-for-octopus' ), 'queued_before' => $queued_before, 'processed_count' => 0, 'api_called' => false );
			return $this->finish_bookthrough_batch( $dossier_id, $bookyear_id, $journal_key, $result );
		}

		$token = $this->tokens->get_dossier_token();
		if ( '' === $token ) {
			$token = $this->restore_dossier_session( $dossier_id );
		}
		if ( '' === $token ) {
			$this->locks->release( $dossier_id, $bookyear_id, $journal_key, $lock );
			$result = array( 'status' => 'auth', 'message' => __( 'De Octopus-dossiersessie kon niet worden hersteld. De wachtrij blijft intact.', 'bros-webshop-connector-for-octopus' ), 'queued_before' => $queued_before, 'processed_count' => 0, 'api_called' => false );
			return $this->finish_bookthrough_batch( $dossier_id, $bookyear_id, $journal_key, $result );
		}

		$eligible = array();
		$stale_keys = array();
		foreach ( $queued as $entry ) {
			if ( 'refund' === sanitize_key( (string) $entry['type'] ) ) {
				$refund = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $entry['refund_id'] ) ) : false;
				$order  = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $entry['order_id'] ) ) : false;
				if ( ! $refund || ! $order ) { break; }
				if ( 'DOORGEBOEKT' === strtoupper( (string) $refund->get_meta( '_bros_octopus_free_credit_bookthrough_status', true ) ) ) { $stale_keys[] = $entry['_queue_key']; continue; }
				if ( ! $this->ensure_refund_amount_readback( $order, $refund, $token ) ) { break; }
			} else {
				$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $entry['order_id'] ) ) : false;
				if ( ! $order ) { break; }
				if ( 'DOORGEBOEKT' === strtoupper( (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true ) ) ) { $stale_keys[] = $entry['_queue_key']; continue; }
				if ( ! $this->ensure_order_amount_readback( $order, $token ) ) { break; }
			}
			$eligible[] = $entry;
		}
		if ( ! empty( $stale_keys ) ) { $this->bookthrough_queue->remove_keys( $stale_keys ); }
		if ( empty( $eligible ) ) {
			$this->locks->release( $dossier_id, $bookyear_id, $journal_key, $lock );
			$result = array( 'status' => 'blocked', 'message' => __( 'De eerste wachtende documentregel is niet financieel exact of niet leesbaar. Er is geen doorboek-call uitgevoerd.', 'bros-webshop-connector-for-octopus' ), 'queued_before' => $queued_before, 'processed_count' => 0, 'api_called' => false );
			return $this->finish_bookthrough_batch( $dossier_id, $bookyear_id, $journal_key, $result );
		}

		$last = end( $eligible );
		$to_document_nr = absint( $last['document_nr'] );

		/*
		 * 1.0.38-test sequence-integrity guard.
		 *
		 * A later invoice may never be sent to Octopus while B.R.O.S. still
		 * knows about an older, not-yet-booked invoice in the same
		 * dossier/bookyear/journal that has accidentally fallen out of the
		 * persistent queue. This check runs BEFORE the write call. Normal
		 * queued documents can still share one toDocumentSeqNr batch; only an
		 * orphaned predecessor blocks and is repaired into the queue.
		 */
		$orphan_predecessor = $this->find_unqueued_bookthrough_predecessor( $dossier_id, $bookyear_id, $journal_key, $to_document_nr, $eligible );
		if ( $orphan_predecessor ) {
			$blocking_order_id = absint( $orphan_predecessor->get_id() );
			$blocking_doc      = absint( $orphan_predecessor->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
			$blocking_status   = strtoupper( sanitize_text_field( (string) $orphan_predecessor->get_meta( '_bros_octopus_free_bookthrough_status', true ) ) );
			$repair            = array( 'queued' => false, 'scheduled' => false );

			if ( in_array( $blocking_status, array( 'WACHT OP BATCH', 'SCHEDULING REQUIRED', 'BLOKKEERD BEDRAG' ), true ) ) {
				$repair = $this->bookthrough_queue->enqueue_order( $orphan_predecessor );
			}

			$message = sprintf(
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				__( 'Doorboeken is vóór de Octopus-write gestopt: een eerdere factuur %1$s/%2$d (WooCommerce-order #%3$d) is lokaal nog niet als doorgeboekt bevestigd. B.R.O.S. laat een later document deze factuur niet inhalen. De eerdere factuur is waar mogelijk opnieuw veilig in de wachtrij geplaatst.', 'bros-webshop-connector-for-octopus' ),
				$journal_key,
				$blocking_doc,
				$blocking_order_id
			);

			$this->bookthrough_queue->set_route_blocker(
				$dossier_id,
				$bookyear_id,
				$journal_key,
				array(
					'order_id'        => $blocking_order_id,
					'refund_id'       => 0,
					'document_nr'     => $blocking_doc,
					'support_code'    => SupportCode::BOOKTHROUGH_BATCH_BLOCKED,
					'reason'          => $message,
					'last_attempt_at' => current_time( 'mysql', true ),
				)
			);

			$this->logger->warning(
				'Book-through write prevented by orphaned predecessor guard.',
				array(
					'route'                  => array( 'dossier_id' => $dossier_id, 'bookyear_id' => $bookyear_id, 'journal' => $journal_key ),
					'blocking_order_id'      => $blocking_order_id,
					'blocking_document_nr'   => $blocking_doc,
					'blocking_status'        => $blocking_status,
					'queue_repair_queued'    => ! empty( $repair['queued'] ),
					'queue_repair_scheduled' => ! empty( $repair['scheduled'] ),
					'requested_to_document'  => $to_document_nr,
				)
			);

			$this->locks->release( $dossier_id, $bookyear_id, $journal_key, $lock );
			$result = array(
				'status'               => 'blocked',
				'message'              => $message,
				'queued_before'        => $queued_before,
				'processed_count'      => 0,
				'api_called'           => false,
				'blocking_order_id'    => $blocking_order_id,
				'blocking_document_nr' => $blocking_doc,
				'support_code'         => SupportCode::BOOKTHROUGH_BATCH_BLOCKED,
			);
			return $this->finish_bookthrough_batch( $dossier_id, $bookyear_id, $journal_key, $result );
		}

		/*
		 * Order #141 herstelfix (root cause: lastBookedDocumentNr-guard gaf een
		 * false-positive DOORGEBOEKT terwijl het document in Octopus zelf nog
		 * onder Facturatie > Doorboeken stond met lege Boeking Status). Het
		 * journal-pointerveld lastBookedDocumentNr is BEWEZEN DOOR LIVE DATA niet
		 * gelijk aan "echt doorgeboekt naar de boekhouding" en mag daarom nooit
		 * meer een POST /invoices/book overslaan of een document lokaal als
		 * DOORGEBOEKT markeren. De enige toegestane succesbron is voortaan
		 * bookingStatusList[].success uit de echte doorboek-respons hieronder.
		 */
		$this->bookthrough_queue->increment_usage( $dossier_id );
		$api = $this->invoices->book_through( $dossier_id, $bookyear_id, $journal_key, $to_document_nr, $token, true );

		/*
		 * 1.0.59-test fix (root cause proven live: WooCommerce order 47971,
		 * Octopus V1/5, HTTP 401 on this exact call, zero session-restore
		 * activity anywhere in the log). This is the actual book_through()
		 * WRITE call - unlike every other Octopus write/read call site in this
		 * class, it previously had no direct auth-failure check of its own.
		 * A stale/expired dossier token fell straight through into the
		 * per-document classification below and was misreported as
		 * BOOKTHROUGH_UNCERTAIN (BROS-OCT-INV-210) - a document/data problem,
		 * not what it actually was. This mirrors the exact is_auth_failure()/
		 * restore_dossier_session() pattern already used everywhere else in
		 * this class (e.g. the token-acquisition 'auth' branch further above,
		 * and maybe_send_via_octopus()/poll_octopus_credit_delivery()),
		 * checked directly on this call's own result, before any document is
		 * classified. The freshly restored token is deliberately NEVER used
		 * to retry book_through() inline here - exactly one new batch
		 * attempt is scheduled instead, via the existing follow-up mechanism.
		 */
		if ( $this->is_auth_failure( $api ) ) {
			$this->locks->release( $dossier_id, $bookyear_id, $journal_key, $lock );

			if ( '' !== $this->restore_dossier_session( $dossier_id ) ) {
				$result = array(
					'status'          => 'auth_retry',
					'message'         => __( 'De Octopus-dossiersessie was verlopen tijdens het doorboeken. De sessie is automatisch hersteld; de batch wordt eenmalig opnieuw geprobeerd. Er is niets doorgeboekt.', 'bros-webshop-connector-for-octopus' ),
					'queued_before'   => $queued_before,
					'processed_count' => 0,
					'api_called'      => true,
				);
				return $this->finish_bookthrough_batch( $dossier_id, $bookyear_id, $journal_key, $result );
			}

			$this->tokens->clear_dossier_token();
			$this->bookthrough_queue->set_route_blocker(
				$dossier_id,
				$bookyear_id,
				$journal_key,
				array(
					'order_id'        => 0,
					'refund_id'       => 0,
					'document_nr'     => $to_document_nr,
					'support_code'    => SupportCode::RUNTIME_AUTH_REQUIRED,
					'reason'          => __( 'De Octopus-dossiersessie kon niet automatisch worden hersteld tijdens het doorboeken. Verbind opnieuw; er is niets doorgeboekt.', 'bros-webshop-connector-for-octopus' ),
					'last_attempt_at' => current_time( 'mysql', true ),
				)
			);
			$result = array(
				'status'          => 'auth',
				'message'         => __( 'De Octopus-dossiersessie kon niet automatisch worden hersteld tijdens het doorboeken. Er is niets doorgeboekt.', 'bros-webshop-connector-for-octopus' ),
				'queued_before'   => $queued_before,
				'processed_count' => 0,
				'api_called'      => true,
				'support_code'    => SupportCode::RUNTIME_AUTH_REQUIRED,
			);
			return $this->finish_bookthrough_batch( $dossier_id, $bookyear_id, $journal_key, $result );
		}

		$status_map = $this->bookthrough_status_map( isset( $api['status_list'] ) && is_array( $api['status_list'] ) ? $api['status_list'] : array(), $journal_key );
		$successful = array();
		$failed = false;
		$manual_intervention = false;
		$blocking_order_id = 0;
		$blocking_document_nr = 0;
		$blocking_support_code = '';
		$current_order_id = 0;
		$current_document_nr = 0;
		$normalized_api_status = $this->normalized_bookthrough_api_status( $api );
		$target_status_found = array_key_exists( 'target_success', $api );

		foreach ( $eligible as $entry ) {
			$doc = absint( $entry['document_nr'] );
			$is_refund_entry = 'refund' === sanitize_key( (string) $entry['type'] );
			$explicit = isset( $status_map[ $doc ] ) ? $status_map[ $doc ] : null;
			$success = is_array( $explicit ) ? ! empty( $explicit['success'] ) : ( ! empty( $api['ok'] ) && $doc === $to_document_nr );
			$current_order_id = absint( $entry['order_id'] );
			$current_document_nr = $doc;
			$failure_code = '';
			if ( ! $success ) {
				/*
				 * BROS-OCT-INV-209 misclassification fix (WooCommerce #47914 /
				 * Octopus V3/14, proven booked in Octopus's own ledger): the
				 * batch-level $api['uncertain'] flag describes only whether a
				 * row was found for the BATCH's own to_document_nr - it says
				 * nothing about whether THIS document has its own row. A
				 * document with no own bookingStatusList row (null === $explicit)
				 * must always be BOOKTHROUGH_UNCERTAIN, regardless of whether
				 * the batch as a whole matched its target, so the existing
				 * read-only reconciliation below gets a chance to run.
				 * BOOKTHROUGH_FAILED is reserved exclusively for a document
				 * that has its OWN explicit bookingStatusList row with
				 * success=false - never for a merely absent row.
				 */
				$failure_code = ! empty( $api['right_missing'] )
					? SupportCode::BOOKTHROUGH_RIGHT_MISSING
					: ( ( null === $explicit || ! empty( $api['uncertain'] ) ) ? SupportCode::BOOKTHROUGH_UNCERTAIN : SupportCode::BOOKTHROUGH_FAILED );
			}

			/*
			 * Order #141 herstelfix: GET /buysellbookings blijft uitsluitend
			 * diagnostisch. BuySellBookingServiceData bevat geen enkel
			 * geboekt/posted-statusveld (BEWEZEN DOOR OFFICIËLE DOCUMENTATIE) --
			 * een gevonden record bewijst dus nooit dat dit document echt naar
			 * de boekhouding is doorgeboekt. Deze call mag daarom nooit meer
			 * $success op true zetten of een document als DOORGEBOEKT
			 * markeren; het resultaat wordt alleen in de diagnostische notitie
			 * en logging opgenomen. auth_failed blijft een eigen, aparte
			 * foutclassificatie (geen bewijs, wel een ander probleem). Dit
			 * blok roept nooit book_through() opnieuw aan en raakt geen
			 * refunds/credit notes.
			 */
			$reconciliation = null;
			if ( ! $success && ! $is_refund_entry && null === $explicit && SupportCode::BOOKTHROUGH_UNCERTAIN === $failure_code ) {
				$reconciliation_order = wc_get_order( absint( $entry['order_id'] ) );
				if ( $reconciliation_order ) {
					if ( $this->reconciliation_cooldown_active( $reconciliation_order ) ) {
						$reconciliation = array( 'attempted' => false, 'confirmed' => false, 'reason' => 'cooldown', 'http_status' => 0, 'exact_match' => null );
					} else {
						$reconciliation = $this->attempt_bookthrough_reconciliation( $reconciliation_order, $dossier_id, $bookyear_id, $journal_key, $doc, $token );
					}
					if ( ! empty( $reconciliation['auth_failed'] ) ) {
						$failure_code = SupportCode::RUNTIME_AUTH_REQUIRED;
					}
				}
			}

			$document_log_context = array(
				'route'               => array( 'dossier_id' => $dossier_id, 'bookyear_id' => $bookyear_id, 'journal' => $journal_key ),
				'queued_before'       => $queued_before,
				'order_id'            => $current_order_id,
				'refund_id'           => isset( $entry['refund_id'] ) ? absint( $entry['refund_id'] ) : 0,
				'document_nr'         => $doc,
				'http_status'         => isset( $api['status'] ) ? absint( $api['status'] ) : 0,
				'normalized_api_status' => $normalized_api_status,
				'target_status_found' => $target_status_found,
				'target_success'      => $target_status_found ? ! empty( $api['target_success'] ) : null,
				'document_status_found' => is_array( $explicit ),
				'document_success'    => (bool) $success,
				'octopus_message'     => isset( $api['message'] ) ? $this->safe_bookthrough_log_message( $api['message'] ) : '',
				'processed_count'     => isset( $api['processed_count'] ) ? absint( $api['processed_count'] ) : 0,
				'support_code'        => $failure_code,
				'reconciliation_attempted'   => is_array( $reconciliation ) && ! empty( $reconciliation['attempted'] ),
				'reconciliation_reason'      => is_array( $reconciliation ) && isset( $reconciliation['reason'] ) ? sanitize_key( (string) $reconciliation['reason'] ) : '',
				'reconciliation_http_status' => is_array( $reconciliation ) && isset( $reconciliation['http_status'] ) ? absint( $reconciliation['http_status'] ) : 0,
				'reconciliation_exact_match' => is_array( $reconciliation ) && isset( $reconciliation['exact_match'] ) ? $reconciliation['exact_match'] : null,
				'booking_found'              => is_array( $reconciliation ) && ! empty( $reconciliation['confirmed'] ),
				'confirmed_via'              => $success ? 'bookthrough' : '',
			);
			if ( $success ) {
				$this->logger->info( 'Book-through batch document evaluated.', $document_log_context );
			} else {
				$this->logger->warning( 'Book-through batch document blocked processing.', $document_log_context );
			}
			if ( ! $success ) {
				$failed = true;
				$failure_message = ! empty( $api['uncertain'] )
					? __( 'De gebundelde Octopus-doorboekcall eindigde technisch onzeker. Dit document blijft in de wachtrij en wordt niet blind als verwerkt gemarkeerd.', 'bros-webshop-connector-for-octopus' )
					: __( 'Octopus bevestigde dit document niet als doorgeboekt. De wachtrij stopt hier omdat de doorboekfunctie sequentieel werkt.', 'bros-webshop-connector-for-octopus' );
				if ( SupportCode::RUNTIME_AUTH_REQUIRED === $failure_code ) {
					$failure_message = __( 'De Octopus-dossiersessie kon niet automatisch worden hersteld tijdens de read-only reconciliation-controle. Verbind opnieuw; er is niets doorgeboekt of verzonden.', 'bros-webshop-connector-for-octopus' );
				}

				$result_label = SupportCode::BOOKTHROUGH_RIGHT_MISSING === $failure_code
					? 'RECHT ONTBREEKT'
					: ( SupportCode::RUNTIME_AUTH_REQUIRED === $failure_code
						? 'AUTH_REQUIRED'
						: ( is_array( $explicit ) ? 'MISLUKT (Octopus bevestigde succes=nee)' : 'UNCERTAIN' ) );

				// RC23/1.0.5 diagnose: current-document facts are always kept
				// strictly separate from batch-target facts (see BROS-OCT-INV-210
				// investigation: mixing the two previously suggested a document
				// was confirmed when only the batch's highest document was).
				$diagnostic_note = $this->build_bookthrough_diagnostic_note( $current_order_id, $journal_key, $doc, $to_document_nr, $api, is_array( $explicit ), $result_label, $reconciliation );

				if ( $is_refund_entry ) {
					$refund = wc_get_order( absint( $entry['refund_id'] ) );
					$order  = wc_get_order( absint( $entry['order_id'] ) );
					if ( $refund && $order ) {
						$order->add_order_note( $diagnostic_note );
						if ( SupportCode::BOOKTHROUGH_UNCERTAIN === $failure_code ) {
							$manual_intervention = true;
							$this->refund_manual_bookthrough_required(
								$order,
								$refund,
								$failure_code,
								__( 'De creditnota is in Octopus aangemaakt, maar de doorboeking is nog niet bevestigd. Open de bestaande creditnota in Octopus, kies Uitvoeren (F12) en gebruik daarna Opnieuw controleren in WooCommerce. Er wordt geen nieuwe creditnota aangemaakt.', 'bros-webshop-connector-for-octopus' )
							);
						} else {
							$this->refund_status( $order, $refund, 'ACTION_REQUIRED', $failure_code, $failure_message, false );
						}
					}
				} else {
					$order = wc_get_order( absint( $entry['order_id'] ) );
					if ( $order ) {
						$order->add_order_note( $diagnostic_note );
						$status_label = SupportCode::RUNTIME_AUTH_REQUIRED === $failure_code ? 'AUTH_REQUIRED' : 'ACTION_REQUIRED';
						$this->status( $order, $status_label, $failure_code, $failure_message, false );
					}
				}
				$blocking_order_id     = absint( $entry['order_id'] );
				$blocking_document_nr  = $doc;
				$blocking_support_code = $failure_code;
				$this->bookthrough_queue->set_route_blocker(
					$dossier_id,
					$bookyear_id,
					$journal_key,
					array(
						'order_id'        => $blocking_order_id,
						'refund_id'       => isset( $entry['refund_id'] ) ? absint( $entry['refund_id'] ) : 0,
						'document_nr'     => $blocking_document_nr,
						'support_code'    => $blocking_support_code,
						'reason'          => $failure_message,
						'last_attempt_at' => current_time( 'mysql', true ),
					)
				);
				break;
			}
			if ( $is_refund_entry ) {
				$refund = wc_get_order( absint( $entry['refund_id'] ) );
				$order  = wc_get_order( absint( $entry['order_id'] ) );
				if ( $refund && $order ) { $this->mark_refund_batch_booked( $order, $refund, $api ); $successful[] = $entry; }
			} else {
				$order = wc_get_order( absint( $entry['order_id'] ) );
				if ( $order ) {
					$this->mark_order_batch_booked( $order, $api );
					$successful[] = $entry;
				}
			}
		}
		if ( ! $failed ) {
			$this->bookthrough_queue->clear_route_blocker( $dossier_id, $bookyear_id, $journal_key );
		}

		if ( ! empty( $successful ) ) {
			$this->bookthrough_queue->remove_keys( array_map( static function ( $row ) { return $row['_queue_key']; }, $successful ) );
		}
		$this->locks->release( $dossier_id, $bookyear_id, $journal_key, $lock );

		// Delivery happens only after the accounting batch is conclusively booked.
		foreach ( $successful as $entry ) {
			$order = wc_get_order( absint( $entry['order_id'] ) );
			if ( ! $order ) { continue; }
			if ( 'refund' === sanitize_key( (string) $entry['type'] ) ) {
				$refund = wc_get_order( absint( $entry['refund_id'] ) );
				if ( $refund ) { $this->ensure_credit_note_pipeline( $order, $refund, $token ); }
			} else {
				$this->ensure_post_invoice_pipeline( $order, $token );
			}
		}

		$status = $failed || empty( $api['ok'] ) ? ( ! empty( $api['uncertain'] ) ? 'uncertain' : 'partial' ) : 'ok';
		$result = array(
			'status' => $status,
			'journal' => $journal_key,
			'bookyear_id' => $bookyear_id,
			'message' => 'ok' === $status ? __( 'Gebundelde Octopus-doorboeking is bevestigd.', 'bros-webshop-connector-for-octopus' ) : __( 'De batch is niet voor alle wachtende documenten eenduidig bevestigd. Alleen expliciet bevestigde documenten zijn lokaal als doorgeboekt gemarkeerd.', 'bros-webshop-connector-for-octopus' ),
			'queued_before' => $queued_before,
			'processed_count' => count( $successful ),
			'to_document_nr' => $to_document_nr,
			'api_called' => true,
			'current_order_id' => $current_order_id,
			'current_document_nr' => $current_document_nr,
			'http_status' => isset( $api['status'] ) ? absint( $api['status'] ) : 0,
			'normalized_api_status' => $normalized_api_status,
			'target_status_found' => $target_status_found,
			'target_success' => $target_status_found ? ! empty( $api['target_success'] ) : null,
			'octopus_message' => isset( $api['message'] ) ? $this->safe_bookthrough_log_message( $api['message'] ) : '',
			'api_processed_count' => isset( $api['processed_count'] ) ? absint( $api['processed_count'] ) : 0,
			'blocking_order_id' => $blocking_order_id,
			'blocking_document_nr' => $blocking_document_nr,
			'support_code' => $blocking_support_code,
			'manual_intervention' => $manual_intervention,
		);
		return $this->finish_bookthrough_batch( $dossier_id, $bookyear_id, $journal_key, $result );
	}

	private function finish_bookthrough_batch( $dossier_id, $bookyear_id, $journal_key, array $result ) {
		$this->bookthrough_queue->set_last_batch( $dossier_id, $result );
		$remaining = $this->bookthrough_queue->count_for( $dossier_id, $bookyear_id, $journal_key );
		if ( $remaining <= 0 ) {
			$this->bookthrough_queue->clear_route_blocker( $dossier_id, $bookyear_id, $journal_key );
			$result['follow_up'] = array( 'scheduled' => false, 'existing' => false, 'action_id' => 0, 'reason' => 'queue_empty' );
			$this->log_bookthrough_batch_result( $dossier_id, $bookyear_id, $journal_key, $result, 0 );
			return $result;
		}

		$status = isset( $result['status'] ) ? sanitize_key( (string) $result['status'] ) : '';
		if ( ! empty( $result['manual_intervention'] ) ) {
			$result['follow_up'] = array( 'scheduled' => false, 'existing' => false, 'action_id' => 0, 'reason' => 'manual_intervention' );
			$this->log_bookthrough_batch_result( $dossier_id, $bookyear_id, $journal_key, $result, $remaining );
			return $result;
		}

		$delay     = $this->bookthrough_follow_up_delay( $status );
		$follow_up = $this->bookthrough_queue->schedule_follow_up( $dossier_id, $bookyear_id, $journal_key, $delay );
		$result['follow_up'] = $follow_up;
		if ( empty( $follow_up['scheduled'] ) ) {
			$this->mark_route_scheduling_required( $dossier_id, $bookyear_id, $journal_key );
		}
		$this->log_bookthrough_batch_result( $dossier_id, $bookyear_id, $journal_key, $result, $remaining );
		return $result;
	}

	private function normalized_bookthrough_api_status( array $api ) {
		if ( ! empty( $api['right_missing'] ) ) {
			return 'right_missing';
		}
		if ( ! empty( $api['uncertain'] ) ) {
			return 'uncertain';
		}
		if ( ! empty( $api['ok'] ) ) {
			return 'success';
		}
		return 'failed';
	}

	private function safe_bookthrough_log_message( $message ) {
		$message = substr( sanitize_text_field( (string) $message ), 0, 500 );
		foreach ( array( 'token', 'password', 'passwd', 'authorization', 'secret', 'cookie' ) as $sensitive_fragment ) {
			if ( false !== stripos( $message, $sensitive_fragment ) ) {
				return '[REDACTED]';
			}
		}
		return $message;
	}

	private function log_bookthrough_batch_result( $dossier_id, $bookyear_id, $journal_key, array $result, $remaining ) {
		$entries = $this->bookthrough_queue->pending_for( $dossier_id, $bookyear_id, $journal_key );
		$first   = ! empty( $entries ) && is_array( $entries[0] ) ? $entries[0] : array();
		$blocker = $this->bookthrough_queue->route_blocker( $dossier_id, $bookyear_id, $journal_key );
		$status  = isset( $result['status'] ) ? sanitize_key( (string) $result['status'] ) : 'unknown';
		$context = array(
			'route'                 => array( 'dossier_id' => absint( $dossier_id ), 'bookyear_id' => absint( $bookyear_id ), 'journal' => strtoupper( sanitize_text_field( (string) $journal_key ) ) ),
			'queued_before'         => isset( $result['queued_before'] ) ? absint( $result['queued_before'] ) : 0,
			'order_id'              => isset( $result['current_order_id'] ) ? absint( $result['current_order_id'] ) : ( isset( $first['order_id'] ) ? absint( $first['order_id'] ) : 0 ),
			'document_nr'           => isset( $result['current_document_nr'] ) ? absint( $result['current_document_nr'] ) : ( isset( $first['document_nr'] ) ? absint( $first['document_nr'] ) : 0 ),
			'http_status'           => isset( $result['http_status'] ) ? absint( $result['http_status'] ) : 0,
			'normalized_api_status' => isset( $result['normalized_api_status'] ) ? sanitize_key( (string) $result['normalized_api_status'] ) : ( ! empty( $result['api_called'] ) ? 'unknown' : 'not_called' ),
			'target_status_found'   => ! empty( $result['target_status_found'] ),
			'target_success'        => array_key_exists( 'target_success', $result ) ? $result['target_success'] : null,
			'octopus_message'       => isset( $result['octopus_message'] ) ? sanitize_text_field( (string) $result['octopus_message'] ) : '',
			'api_processed_count'   => isset( $result['api_processed_count'] ) ? absint( $result['api_processed_count'] ) : 0,
			'processed_count'       => isset( $result['processed_count'] ) ? absint( $result['processed_count'] ) : 0,
			'remaining_count'       => absint( $remaining ),
			'batch_status'          => $status,
			'blocking_order_id'     => isset( $result['blocking_order_id'] ) && absint( $result['blocking_order_id'] ) > 0 ? absint( $result['blocking_order_id'] ) : ( isset( $blocker['order_id'] ) ? absint( $blocker['order_id'] ) : 0 ),
			'blocking_document_nr'  => isset( $result['blocking_document_nr'] ) && absint( $result['blocking_document_nr'] ) > 0 ? absint( $result['blocking_document_nr'] ) : ( isset( $blocker['document_nr'] ) ? absint( $blocker['document_nr'] ) : 0 ),
			'support_code'          => isset( $result['support_code'] ) && '' !== (string) $result['support_code'] ? sanitize_text_field( (string) $result['support_code'] ) : ( isset( $blocker['support_code'] ) ? sanitize_text_field( (string) $blocker['support_code'] ) : '' ),
			'follow_up'             => isset( $result['follow_up'] ) && is_array( $result['follow_up'] ) ? $result['follow_up'] : array(),
		);
		if ( in_array( $status, array( 'ok', 'empty' ), true ) ) {
			$this->logger->info( 'Book-through batch finished.', $context );
		} else {
			$this->logger->warning( 'Book-through batch finished with attention required.', $context );
		}
	}

	private function bookthrough_follow_up_delay( $status ) {
		switch ( sanitize_key( (string) $status ) ) {
			case 'locked':
				return 300; // A journal lock is temporary; retry after 5 minutes.
			case 'auth':
				return 1800; // Allow 30 minutes for a session/OAuth recovery.
			// 1.0.59-test: the session was ALREADY successfully restored by the
			// time this status is used (see process_bookthrough_batch()'s
			// book_through() auth-failure branch) - matches the existing
			// 10-second "session just restored, retry shortly" convention
			// already used elsewhere in this class (e.g. schedule_processing_retry()/
			// schedule_refund_retry() with their own delay_override of 10).
			case 'auth_retry':
				return 10;
			case 'limit':
				return 21600; // Avoid polling a daily Octopus limit aggressively.
			default:
				return BookThroughQueue::AUTO_DELAY_SECONDS;
		}
	}

	private function mark_route_scheduling_required( $dossier_id, $bookyear_id, $journal_key ) {
		$entries = $this->bookthrough_queue->pending_for( $dossier_id, $bookyear_id, $journal_key );
		foreach ( $entries as $entry ) {
			if ( 'refund' === sanitize_key( isset( $entry['type'] ) ? (string) $entry['type'] : '' ) ) {
				$refund = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $entry['refund_id'] ) ) : false;
				$order  = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $entry['order_id'] ) ) : false;
				if ( $refund && $order && 'DOORGEBOEKT' !== strtoupper( (string) $refund->get_meta( '_bros_octopus_free_credit_bookthrough_status', true ) ) ) {
					$refund->update_meta_data( '_bros_octopus_free_credit_bookthrough_status', 'SCHEDULING REQUIRED' );
					$refund->save();
					$order->update_meta_data( '_bros_octopus_free_credit_note_bookthrough_status', 'SCHEDULING REQUIRED' );
					$order->save();
					$this->refund_status( $order, $refund, 'ACTION_REQUIRED', SupportCode::BOOKTHROUGH_BATCH_BLOCKED, __( 'The credit note remains safely queued, but no automatic book-through batch is scheduled. No credit note was recreated or sent. Administrator action is required.', 'bros-webshop-connector-for-octopus' ), false );
				}
				continue;
			}

			$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $entry['order_id'] ) ) : false;
			if ( $order && 'DOORGEBOEKT' !== strtoupper( (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true ) ) ) {
				$order->update_meta_data( '_bros_octopus_free_bookthrough_status', 'SCHEDULING REQUIRED' );
				$order->update_meta_data( '_bros_octopus_free_bookthrough_comment', __( 'The invoice remains queued, but no automatic batch action is scheduled.', 'bros-webshop-connector-for-octopus' ) );
				$order->save();
				$this->status( $order, 'ACTION_REQUIRED', SupportCode::BOOKTHROUGH_BATCH_BLOCKED, __( 'The invoice remains safely queued, but no automatic book-through batch is scheduled. No invoice was recreated or sent. Administrator action is required.', 'bros-webshop-connector-for-octopus' ), false );
			}
		}
	}

	private function bookthrough_status_map( array $status_list, $journal_key ) {
		$map = array();
		$journal_key = strtoupper( sanitize_text_field( (string) $journal_key ) );
		foreach ( $status_list as $item ) {
			if ( ! is_array( $item ) || empty( $item['documentKey'] ) || ! is_array( $item['documentKey'] ) ) { continue; }
			$key = $item['documentKey'];
			$journal = isset( $key['journal'] ) ? strtoupper( sanitize_text_field( (string) $key['journal'] ) ) : '';
			$doc = isset( $key['documentSequenceNr'] ) ? absint( $key['documentSequenceNr'] ) : 0;
			if ( $journal_key === $journal && $doc > 0 ) { $map[ $doc ] = $item; }
		}
		return $map;
	}

	private function mark_order_batch_booked( $order, array $api ) {
		$now = current_time( 'mysql', true );
		$order->update_meta_data( '_bros_octopus_free_status', 'BOOKED' );
		$order->update_meta_data( '_bros_octopus_free_bookthrough_status', 'DOORGEBOEKT' );
		$order->update_meta_data( '_bros_octopus_free_bookthrough_comment', __( 'Gebundelde Octopus-doorboeking bevestigd.', 'bros-webshop-connector-for-octopus' ) );
		$order->update_meta_data( '_bros_octopus_free_bookthrough_processed_count', isset( $api['processed_count'] ) ? absint( $api['processed_count'] ) : 0 );
		$order->update_meta_data( '_bros_octopus_free_bookthrough_at', $now );
		$order->update_meta_data( '_bros_octopus_free_dms_attachment_status', 'NATIVE GEKOPPELD' );
		$order->update_meta_data( '_bros_octopus_free_dms_attachment_mode', 'OCTOPUS_NATIVE_ATTACH_UBL' );
		$order->update_meta_data( '_bros_octopus_free_dms_attachment_at', $now );
		$order->delete_meta_data( '_bros_octopus_free_support_code' );
		$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Octopus-factuur is via een gebundelde call doorgeboekt en native aan DMS gekoppeld.', 'bros-webshop-connector-for-octopus' ) );
		$this->clear_processing_retry_state( $order );
		$order->save();
	}

	private function mark_refund_batch_booked( $order, $refund, array $api ) {
		$now = current_time( 'mysql', true );
		$refund->update_meta_data( '_bros_octopus_free_credit_status', 'BOOKED' );
		$refund->update_meta_data( '_bros_octopus_free_credit_bookthrough_status', 'DOORGEBOEKT' );
		$refund->update_meta_data( '_bros_octopus_free_credit_bookthrough_at', $now );
		$refund->update_meta_data( '_bros_octopus_free_credit_dms_status', 'NATIVE GEKOPPELD' );
		$refund->update_meta_data( '_bros_octopus_free_credit_dms_mode', 'OCTOPUS_NATIVE_ATTACH_UBL' );
		$refund->update_meta_data( '_bros_octopus_free_credit_dms_at', $now );
		$refund->delete_meta_data( '_bros_octopus_free_credit_support_code' );
		$refund->delete_meta_data( '_bros_octopus_free_credit_last_message' );
		$refund->save();
		$order->update_meta_data( '_bros_octopus_free_status', 'CREDIT_NOTE_BOOKED' );
		$order->update_meta_data( '_bros_octopus_free_credit_note_status', 'DOORGEBOEKT' );
		$order->update_meta_data( '_bros_octopus_free_credit_note_bookthrough_status', 'DOORGEBOEKT' );
		$order->update_meta_data( '_bros_octopus_free_credit_note_dms_status', 'NATIVE GEKOPPELD' );
		$order->update_meta_data( '_bros_octopus_free_credit_note_processed_at', $now );
		$order->delete_meta_data( '_bros_octopus_free_support_code' );
		$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Octopus-creditnota is via een gebundelde call doorgeboekt en native aan DMS gekoppeld.', 'bros-webshop-connector-for-octopus' ) );
		$order->save();
	}

	/**
	 * Separate, minimal-footprint success path for a document confirmed only
	 * through read-only reconciliation (GET /buysellbookings), never through
	 * book_through()'s own bookingStatusList. Deliberately does NOT reuse
	 * mark_order_batch_booked(): that method also claims the PDF/UBL was
	 * natively attached to the booking, which this read-only check cannot
	 * prove (the official BuySellBookingServiceData schema has no
	 * attachment/UBL/Peppol field at all). The DMS attach mode is cleared
	 * (not left at OCTOPUS_NATIVE_ATTACH_UBL) so a later explicit DMS-backfill
	 * request is not wrongly refused by OrderEventSource::manual_dms_backfill()'s
	 * "already natively attached" guard.
	 */
	/**
	 * Whether a document has already had an automatic reconciliation attempt
	 * recently. Prevents the normal one-hour automatic batch retry from
	 * re-triggering GET /buysellbookings for the same still-unresolved
	 * incident every cycle, which could otherwise exhaust the endpoint's
	 * official 10-calls/day limit on a single stuck document.
	 */
	private function reconciliation_cooldown_active( $order ) {
		$last = (string) $order->get_meta( '_bros_octopus_free_reconciliation_last_attempt_at', true );
		if ( '' === $last ) {
			return false;
		}
		$last_ts = strtotime( $last . ' UTC' );
		if ( ! $last_ts ) {
			return false;
		}
		return ( time() - $last_ts ) < BookThroughQueue::RECONCILIATION_COOLDOWN_SECONDS;
	}

	/**
	 * Read-only reconciliation for one document that book-through left
	 * UNCERTAIN (no own bookingStatusList row). Calls ONLY
	 * InvoiceService::get_buy_sell_booking() (GET, never a write). Confirms
	 * the booking only on an exact dossier/bookyear/journal/document match;
	 * every other outcome (mismatch, 404, undocumented status, transport
	 * failure, local limit reached) fails closed and leaves the caller's
	 * existing UNCERTAIN handling in place. Never calls
	 * InvoiceService::create() or book_through().
	 */
	private function attempt_bookthrough_reconciliation( $order, $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token ) {
		$order->update_meta_data( '_bros_octopus_free_reconciliation_last_attempt_at', current_time( 'mysql', true ) );
		$order->save();

		if ( ! $this->bookthrough_queue->can_call_reconciliation( $dossier_id ) ) {
			return array( 'attempted' => false, 'confirmed' => false, 'auth_failed' => false, 'reason' => 'limit', 'http_status' => 0, 'exact_match' => null );
		}

		$this->bookthrough_queue->increment_reconciliation_usage( $dossier_id );
		$result       = $this->invoices->get_buy_sell_booking( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token );
		$auth_retried = false;

		if ( $this->is_auth_failure( $result ) ) {
			$auth_retried = true;
			$fresh_token  = $this->restore_dossier_session( $dossier_id );
			if ( '' === $fresh_token ) {
				return array( 'attempted' => true, 'confirmed' => false, 'auth_failed' => true, 'reason' => 'auth_failed', 'http_status' => 401, 'exact_match' => null, 'auth_retried' => $auth_retried );
			}
			if ( ! $this->bookthrough_queue->can_call_reconciliation( $dossier_id ) ) {
				return array( 'attempted' => true, 'confirmed' => false, 'auth_failed' => false, 'reason' => 'limit', 'http_status' => 401, 'exact_match' => null, 'auth_retried' => $auth_retried );
			}
			$this->bookthrough_queue->increment_reconciliation_usage( $dossier_id );
			$result = $this->invoices->get_buy_sell_booking( $dossier_id, $bookyear_id, $journal_key, $document_nr, $fresh_token );
			if ( $this->is_auth_failure( $result ) ) {
				return array( 'attempted' => true, 'confirmed' => false, 'auth_failed' => true, 'reason' => 'auth_failed', 'http_status' => 401, 'exact_match' => null, 'auth_retried' => $auth_retried );
			}
		}

		$http_status = isset( $result['status'] ) ? absint( $result['status'] ) : 0;

		if ( ! empty( $result['found'] ) && ! empty( $result['exact_match'] ) ) {
			return array( 'attempted' => true, 'confirmed' => true, 'auth_failed' => false, 'reason' => 'confirmed', 'http_status' => 200, 'exact_match' => true, 'auth_retried' => $auth_retried );
		}

		if ( ! empty( $result['found'] ) && empty( $result['exact_match'] ) ) {
			$this->logger->warning(
				'Reconciliation GET /buysellbookings returned a booking that does not match the expected document identity.',
				array(
					'dossier_id'  => absint( $dossier_id ),
					'bookyear_id' => absint( $bookyear_id ),
					'journal'     => sanitize_text_field( (string) $journal_key ),
					'document_nr' => absint( $document_nr ),
				)
			);
			return array( 'attempted' => true, 'confirmed' => false, 'auth_failed' => false, 'reason' => 'mismatch', 'http_status' => 200, 'exact_match' => false, 'auth_retried' => $auth_retried );
		}

		if ( 404 === $http_status ) {
			return array( 'attempted' => true, 'confirmed' => false, 'auth_failed' => false, 'reason' => 'not_found', 'http_status' => 404, 'exact_match' => null, 'auth_retried' => $auth_retried );
		}

		// 403 (this endpoint documents no 403), timeouts, WP_Error and 5xx all
		// land here: none of these are documented proof of anything, so the
		// document stays UNCERTAIN rather than being guessed either way.
		return array( 'attempted' => true, 'confirmed' => false, 'auth_failed' => false, 'reason' => 'unexpected', 'http_status' => $http_status, 'exact_match' => null, 'auth_retried' => $auth_retried );
	}

	/**
	 * 1.0.50-test: idempotent registration of the recurring manual-unverified
	 * follow-up sweep, mirroring the exact same
	 * did_action('action_scheduler_init')/as_has_scheduled_action() pattern
	 * already used elsewhere in this codebase (see
	 * OrderEventSource::ensure_missed_order_recovery_scheduled()).
	 */
	public function ensure_manual_unverified_followup_scheduled() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( as_has_scheduled_action( BookThroughQueue::MANUAL_UNVERIFIED_HOOK, array(), BookThroughQueue::MANUAL_UNVERIFIED_GROUP ) ) {
			return;
		}
		as_schedule_recurring_action(
			time() + BookThroughQueue::MANUAL_UNVERIFIED_SWEEP_INTERVAL_SECONDS,
			BookThroughQueue::MANUAL_UNVERIFIED_SWEEP_INTERVAL_SECONDS,
			BookThroughQueue::MANUAL_UNVERIFIED_HOOK,
			array(),
			BookThroughQueue::MANUAL_UNVERIFIED_GROUP,
			true
		);
	}

	/**
	 * 1.0.50-test: the permanent, read-only follow-up for every document a
	 * human confirmed as manually F12'd (recover_bookthrough_queue_entry() /
	 * recover_credit_bookthrough_queue_entry()). Runs on its own recurring
	 * Action Scheduler action, independent of any admin viewing an order
	 * screen. Calls ONLY attempt_bookthrough_reconciliation() (GET
	 * /buysellbookings) - never create() or book_through() - so this can
	 * never cause a second write for a document that already went through
	 * one of the two recovery routes above. A repeated "confirmed" result is
	 * recorded for audit only; it never promotes the status to
	 * BOOKED/CREDIT_NOTE_BOOKED (see BookThroughQueue::MANUAL_UNVERIFIED_OPTION
	 * docblock for why). A confirmed entry that later comes back "not found"
	 * is a regression and is flagged loudly, since Octopus's own data
	 * apparently changed after B.R.O.S. already told the merchant it found a
	 * match.
	 */
	public function run_manual_unverified_followup() {
		foreach ( $this->bookthrough_queue->manual_unverified_active() as $entry ) {
			$this->run_one_manual_unverified_check( $entry );
		}
	}

	private function run_one_manual_unverified_check( array $entry ) {
		$type        = isset( $entry['type'] ) ? sanitize_key( (string) $entry['type'] ) : '';
		$key         = isset( $entry['_key'] ) ? (string) $entry['_key'] : '';
		$dossier_id  = absint( $entry['dossier_id'] );
		$bookyear_id = absint( $entry['bookyear_id'] );
		$journal_key = strtoupper( sanitize_text_field( (string) $entry['journal'] ) );
		$document_nr = absint( $entry['document_nr'] );

		if ( '' === $key || ! in_array( $type, array( 'order', 'refund' ), true ) || $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 ) {
			return;
		}
		if ( ! $this->gate->can_bookthrough_dossier( $dossier_id ) || ! TestDossierPolicy::is_allowed( $dossier_id ) ) {
			return; // Dossier no longer armed; leave the entry untouched for a later sweep.
		}

		$subject = 'refund' === $type
			? ( function_exists( 'wc_get_order' ) ? wc_get_order( absint( $entry['refund_id'] ) ) : false )
			: ( function_exists( 'wc_get_order' ) ? wc_get_order( absint( $entry['order_id'] ) ) : false );
		if ( ! $subject ) {
			return;
		}
		if ( $this->reconciliation_cooldown_active( $subject ) ) {
			return; // Shared cooldown with the normal batch-reconciliation path; not due yet.
		}

		$token = $this->tokens->get_dossier_token();
		if ( '' === $token ) {
			$token = $this->restore_dossier_session( $dossier_id );
		}
		if ( '' === $token ) {
			return; // No session; the next sweep will try again.
		}

		$reconciliation = $this->attempt_bookthrough_reconciliation( $subject, $dossier_id, $bookyear_id, $journal_key, $document_nr, $token );
		if ( empty( $reconciliation['attempted'] ) ) {
			return; // Local rate limit reached; nothing to record, try again on the next sweep.
		}

		$confirmed = ! empty( $reconciliation['confirmed'] );
		$reason    = isset( $reconciliation['reason'] ) ? sanitize_key( (string) $reconciliation['reason'] ) : 'unexpected';
		$this->bookthrough_queue->record_manual_unverified_result( $key, $confirmed, $reason );

		if ( ! $confirmed && 'not_found' === $reason ) {
			$order = 'refund' === $type ? ( function_exists( 'wc_get_order' ) ? wc_get_order( absint( $entry['order_id'] ) ) : false ) : $subject;
			if ( $order ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: "factuur" or "creditnota", 2: journal, 3: document number. */
						__( 'B.R.O.S. waarschuwing: de eerder als "Handmatig uitgevoerd - niet technisch geverifieerd" gemarkeerde %1$s %2$s/%3$d wordt door Octopus bij een herhaalde read-only controle nu niet meer gevonden. Dit vraagt onmiddellijke menselijke aandacht.', 'bros-webshop-connector-for-octopus' ),
						'refund' === $type ? __( 'creditnota', 'bros-webshop-connector-for-octopus' ) : __( 'factuur', 'bros-webshop-connector-for-octopus' ),
						$journal_key,
						$document_nr
					)
				);
			}
			$this->logger->warning(
				'Manual-unverified follow-up regression: a previously found+matched document is no longer found by Octopus.',
				array(
					'type'        => $type,
					'order_id'    => absint( $entry['order_id'] ),
					'refund_id'   => absint( $entry['refund_id'] ),
					'route'       => array( 'dossier_id' => $dossier_id, 'bookyear_id' => $bookyear_id, 'journal' => $journal_key ),
					'document_nr' => $document_nr,
				)
			);
		}
	}

	/**
	 * Build the corrected diagnostic order note: current-document facts and
	 * batch-target facts are always in clearly separate blocks, never mixed
	 * (see BROS-OCT-INV-210 investigation for why the previous mixed format
	 * was misleading).
	 */
	private function build_bookthrough_diagnostic_note( $order_id, $journal_key, $doc, $to_document_nr, array $api, $has_own_status_row, $result_label, $reconciliation ) {
		$lines = array(
			'B.R.O.S. diagnose doorboeken',
			'',
			'Huidig document:',
			'- Order: #' . absint( $order_id ),
			'- Dagboek: ' . sanitize_text_field( (string) $journal_key ),
			'- Document: ' . (string) absint( $doc ),
			'- Eigen statusregel gevonden: ' . ( $has_own_status_row ? 'ja' : 'nee' ),
			'- Resultaat: ' . sanitize_text_field( (string) $result_label ),
		);

		if ( is_array( $reconciliation ) ) {
			$reason = isset( $reconciliation['reason'] ) ? sanitize_key( (string) $reconciliation['reason'] ) : 'onbekend';
			if ( ! empty( $reconciliation['attempted'] ) ) {
				$lines[] = '- Reconciliation uitgevoerd: ja';
				$lines[] = '- Reconciliation: ' . ( ! empty( $reconciliation['confirmed'] ) ? 'record gevonden bij GET buysellbookings (geen posted-statusveld in de API; NIET gebruikt als bewijs van doorboeking)' : 'niet bevestigd (' . $reason . ')' );
			} else {
				$lines[] = '- Reconciliation uitgevoerd: nee (' . $reason . ')';
			}
		}

		$lines[] = '';
		$lines[] = 'Batch:';
		$lines[] = '- Hoogste batch target: ' . (string) absint( $to_document_nr );
		$lines[] = '- Batch target success: ' . ( array_key_exists( 'target_success', $api ) ? ( ! empty( $api['target_success'] ) ? 'ja' : 'nee' ) : 'onbekend' );
		$lines[] = '- Octopus message: ' . ( isset( $api['message'] ) && '' !== trim( (string) $api['message'] ) ? sanitize_text_field( (string) $api['message'] ) : '-' );
		if ( isset( $api['error_code'] ) && '' !== trim( (string) $api['error_code'] ) ) {
			$lines[] = '- Octopus foutcode: ' . sanitize_text_field( (string) $api['error_code'] );
		}
		if ( isset( $api['technical_info'] ) && '' !== trim( (string) $api['technical_info'] ) ) {
			$lines[] = '- Octopus technische info: ' . sanitize_text_field( (string) $api['technical_info'] );
		}
		$lines[] = '';
		$lines[] = 'Batchinformatie betreft niet noodzakelijk het huidige document.';

		return implode( "\n", $lines );
	}


	/**
	 * Explicit legacy/backfill path only. Link the already generated official
	 * Octopus PDF to an accounting booking that was booked before the native
	 * attachUbl=true route was used. This method is never called automatically
	 * for new v0.5.30 book-throughs. A 204 response is treated as proof of the
	 * REST attachment; network/5xx uncertainty is never retried blindly.
	 */
	private function maybe_attach_pdf_to_booking( $order, $dossier_token ) {
		$status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_dms_attachment_status', true ) );
		if ( 'GEKOPPELD' === $status ) {
			return true;
		}
		if ( 'BEZIG' === $status ) {
			$order->update_meta_data( '_bros_octopus_free_dms_attachment_status', 'ONZEKER' );
			$order->save();
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::DMS_ATTACHMENT_UNCERTAIN, __( 'Een eerdere DMS-koppeling stopte terwijl de aanvraag bezig was. Controleer eerst in Octopus of de PDF al gekoppeld is; de connector voegt hem niet blind opnieuw toe.', 'bros-webshop-connector-for-octopus' ), false );
			return false;
		}
		if ( 'ONZEKER' === $status ) {
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::DMS_ATTACHMENT_UNCERTAIN, __( 'De boeking bestaat, maar een eerdere DMS-koppeling eindigde technisch onzeker. Controleer eerst in Octopus Document Viewer of de PDF al gekoppeld is; de connector voegt hem niet blind opnieuw toe.', 'bros-webshop-connector-for-octopus' ), false );
			return false;
		}

		$dossier_id  = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		$bookyear_id = absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) );
		$document_nr = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		$pdf_path     = (string) $order->get_meta( '_bros_octopus_free_pdf_path', true );
		$pdf_name     = sanitize_file_name( (string) $order->get_meta( '_bros_octopus_free_pdf_filename', true ) );

		if ( ! $this->gate->can_bookthrough_dossier( $dossier_id ) || ! TestDossierPolicy::is_allowed( $dossier_id ) || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 || '' === $pdf_path || ! is_readable( $pdf_path ) ) {
			$order->update_meta_data( '_bros_octopus_free_dms_attachment_status', 'NIET GEKOPPELD' );
			$order->save();
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::DMS_ATTACHMENT_FAILED, __( 'De factuur is doorgeboekt, maar de lokale officiële Octopus-PDF is niet beschikbaar voor de DMS-koppeling.', 'bros-webshop-connector-for-octopus' ) );
			return false;
		}

		$pdf_binary = file_get_contents( $pdf_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local generated PDF.
		if ( ! is_string( $pdf_binary ) || '' === $pdf_binary || 0 !== strncmp( $pdf_binary, '%PDF-', 5 ) ) {
			$order->update_meta_data( '_bros_octopus_free_dms_attachment_status', 'NIET GEKOPPELD' );
			$order->save();
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::DMS_ATTACHMENT_FAILED, __( 'De factuur is doorgeboekt, maar het lokale bestand is geen geldige PDF en werd daarom niet aan DMS toegevoegd.', 'bros-webshop-connector-for-octopus' ) );
			return false;
		}
		if ( '' === $pdf_name ) {
			$pdf_name = 'Octopus_Factuur_' . sanitize_file_name( $journal_key . '-' . $document_nr ) . '.pdf';
		}

		$order->update_meta_data( '_bros_octopus_free_dms_attachment_status', 'BEZIG' );
		$order->save();
		$this->logger->info( 'Controlled DMS attachment requested for booked Octopus invoice.', array( 'order_id' => $order->get_id(), 'dossier_id' => $dossier_id, 'bookyear_id' => $bookyear_id, 'journal_key' => $journal_key, 'document_nr' => $document_nr, 'pdf_bytes' => strlen( $pdf_binary ) ) );

		$result = $this->invoices->add_booking_attachment( $dossier_id, $bookyear_id, $journal_key, $document_nr, $pdf_name, $pdf_binary, $dossier_token );
		if ( $this->is_auth_failure( $result ) ) {
			$order->update_meta_data( '_bros_octopus_free_dms_attachment_status', 'NIET GEKOPPELD' );
			$order->save();
			if ( '' !== $this->restore_dossier_session( $dossier_id ) ) {
				$this->schedule_processing_retry( $order, SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-dossiersessie is vernieuwd. De connector probeert alleen de ontbrekende DMS-koppeling opnieuw; factuur en boeking worden niet opnieuw aangemaakt.', 'bros-webshop-connector-for-octopus' ), 'session_restored', 10 );
				return false;
			}
			$this->auth_required( $order, __( 'De factuur is al doorgeboekt, maar de Octopus-sessie verliep vóór de PDF aan DMS kon worden gekoppeld. Verbind Octopus opnieuw; factuur en boeking worden niet opnieuw aangemaakt.', 'bros-webshop-connector-for-octopus' ) );
			return false;
		}

		if ( empty( $result['ok'] ) ) {
			$uncertain = ! empty( $result['uncertain'] );
			$order->update_meta_data( '_bros_octopus_free_dms_attachment_status', $uncertain ? 'ONZEKER' : 'NIET GEKOPPELD' );
			$order->update_meta_data( '_bros_octopus_free_dms_attachment_comment', isset( $result['message'] ) ? sanitize_text_field( (string) $result['message'] ) : '' );
			$order->save();
			$this->status(
				$order,
				'ACTION_REQUIRED',
				$uncertain ? SupportCode::DMS_ATTACHMENT_UNCERTAIN : SupportCode::DMS_ATTACHMENT_FAILED,
				$uncertain
					? __( 'De factuur en boeking bestaan, maar het antwoord op de DMS-koppeling was technisch onzeker. Controleer in Octopus of de PDF al achter de boeking zit; de connector probeert niet blind opnieuw.', 'bros-webshop-connector-for-octopus' )
					: __( 'De factuur en boeking bestaan, maar Octopus heeft de PDF niet aan de boeking gekoppeld. Controleer of de DMS-module actief is en verwerk daarna dezelfde order opnieuw.', 'bros-webshop-connector-for-octopus' )
			);
			return false;
		}

		$order->update_meta_data( '_bros_octopus_free_status', 'BOOKED' );
		$order->update_meta_data( '_bros_octopus_free_dms_attachment_status', 'GEKOPPELD' );
		$order->update_meta_data( '_bros_octopus_free_dms_attachment_mode', 'REST_BACKFILL_PDF' );
		$order->update_meta_data( '_bros_octopus_free_dms_attachment_filename', $pdf_name );
		$order->update_meta_data( '_bros_octopus_free_dms_attachment_at', current_time( 'mysql', true ) );
		$order->update_meta_data( '_bros_octopus_free_dms_attachment_comment', __( 'Octopus bevestigde HTTP 204: PDF gekoppeld aan de boeking.', 'bros-webshop-connector-for-octopus' ) );
		$order->delete_meta_data( '_bros_octopus_free_support_code' );
		$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Bestaande Octopus-boeking is via de expliciete herstelroute aangevuld met de officiële PDF als DMS-document.', 'bros-webshop-connector-for-octopus' ) );
		$this->clear_processing_retry_state( $order );
		$order->save();
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$order->add_order_note( sprintf( __( 'B.R.O.S.: DMS-backfill bevestigd voor %1$s/%2$d. De officiële Octopus-PDF “%3$s” is via de REST-herstelroute achter de bestaande verkoopboeking gekoppeld.', 'bros-webshop-connector-for-octopus' ), $journal_key, $document_nr, $pdf_name ) );
		$this->logger->info( 'Controlled DMS attachment confirmed for booked Octopus invoice.', array( 'order_id' => $order->get_id(), 'dossier_id' => $dossier_id, 'bookyear_id' => $bookyear_id, 'journal_key' => $journal_key, 'document_nr' => $document_nr ) );
		return true;
	}


	/**
	 * Controlled Octopus outbound delivery for B2B invoices.
	 *
	 * Octopus support confirmed that a Peppol invoice cannot be sent twice,
	 * while an e-mail fallback can. Therefore the connector NEVER calls
	 * /invoices/send again after a possibly accepted request. It polls delivery
	 * state first and stops for human review on an unresolved/failed request.
	 */
	private function maybe_send_via_octopus( $order, $dossier_token ) {
		$customer_type = strtoupper( (string) $order->get_meta( '_bros_octopus_free_customer_type', true ) );
		if ( 'B2B' !== $customer_type ) {
			$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'NOT_APPLICABLE' );
			$order->save();
			return;
		}

		if ( 'DOORGEBOEKT' !== strtoupper( (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true ) ) ) {
			$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'WAITING_BOOKTHROUGH' );
			$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Octopus-verzending wacht tot de verkoopfactuur aantoonbaar is doorgeboekt.', 'bros-webshop-connector-for-octopus' ) );
			$order->save();
			return;
		}

		$send_status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_octopus_send_status', true ) );
		if ( in_array( $send_status, array( 'DELIVERED_PEPPOL', 'DELIVERED_EMAIL' ), true ) ) {
			return;
		}
		if ( 'FAILED' === $send_status ) {
			return;
		}

		// Once a send request may have reached Octopus, only poll. Never blindly
		// re-submit: Octopus support explicitly warned that e-mail can duplicate.
		if ( in_array( $send_status, array( 'SENDING', 'REQUESTED', 'REQUEST_UNCERTAIN', 'WAITING_DELIVERY' ), true ) ) {
			$this->poll_octopus_delivery( $order, $dossier_token );
			return;
		}

		$dossier_id  = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		$bookyear_id = absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) );
		$document_nr = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		$from_mail   = sanitize_email( (string) get_option( 'admin_email', '' ) );

		if ( ! $this->order_uses_automatic_octopus_delivery( $order, $dossier_id ) || ! $this->gate->can_bookthrough_dossier( $dossier_id ) || ! TestDossierPolicy::is_allowed( $dossier_id ) || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 ) {
			return;
		}
		if ( '' === $from_mail || ! is_email( $from_mail ) ) {
			$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'FAILED' );
			$order->save();
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::PEPPOL_FROM_EMAIL_INVALID, __( 'Octopus vereist een geldig afzender-e-mailadres voor de verzendopdracht. Controleer het WordPress-beheeradres; er is niets verzonden.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'SENDING' );
		$order->update_meta_data( '_bros_octopus_free_octopus_send_attempted_at', current_time( 'mysql', true ) );
		$order->update_meta_data( '_bros_octopus_free_octopus_send_from', $from_mail );
		$order->save();

		$result = $this->invoices->send_invoice( $dossier_id, $bookyear_id, $journal_key, $document_nr, $from_mail, $dossier_token, false );

		// HTTP 401 means Octopus rejected the request before processing it. It is
		// therefore safe to restore the dossier session and schedule one normal
		// pipeline retry. Other uncertain transport failures are never re-sent.
		if ( $this->is_auth_failure( $result ) ) {
			$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'READY_RETRY' );
			$order->save();
			if ( '' !== $this->restore_dossier_session( $dossier_id ) ) {
				$this->schedule_processing_retry( $order, SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-sessie verliep vóór de verzendopdracht. De sessie is vernieuwd en de connector probeert de vervolgstap opnieuw.', 'bros-webshop-connector-for-octopus' ), 'send_session_restored', 10 );
				return;
			}
			$this->auth_required( $order, __( 'De Octopus-sessie verliep vóór de verzendopdracht en kon niet automatisch worden hersteld. De factuur bestaat en wordt niet opnieuw aangemaakt.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$method = isset( $result['send_method'] ) ? strtoupper( sanitize_text_field( (string) $result['send_method'] ) ) : 'NOT_SENT';
		$order->update_meta_data( '_bros_octopus_free_octopus_send_method', $method );
		$order->update_meta_data( '_bros_octopus_free_octopus_send_comment', isset( $result['message'] ) ? sanitize_text_field( (string) $result['message'] ) : '' );

		// Transport-level uncertainty (timeout/5xx/no status line for this
		// document/an undocumented sendMethod value): Octopus support confirmed
		// that a Peppol send cannot be repeated, so the connector only polls
		// delivery state here and never re-issues /invoices/send.
		if ( ! empty( $result['uncertain'] ) ) {
			$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'REQUEST_UNCERTAIN' );
			$order->save();
			$this->schedule_delivery_poll( $order, 45 );
			return;
		}

		// empty($result['ok']) here means a definitive, non-uncertain outcome:
		// sendMethod=NOT_SENT (see SendResultClassifier). This is genuinely not
		// sent, not merely "not confirmed" - Octopus explicitly did not dispatch
		// the document (e.g. registered for Peppol but no valid UBL could be
		// produced, or no valid e-mail fallback address).
		if ( empty( $result['ok'] ) ) {
			$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'FAILED' );
			$order->save();
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::PEPPOL_SEND_FAILED, __( 'Octopus heeft de factuur niet verzonden. Controleer de relatiegegevens en Peppol/e-mailinstellingen voordat je opnieuw probeert.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		// Accepted: sendMethod is MAIL or PEPPOL. A MAIL result here is Octopus's
		// own documented Peppol-first-with-e-mail-fallback behaviour, not an
		// error - it must never be reported to the user as "Peppol mislukt".
		$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'REQUESTED' );
		$order->update_meta_data( '_bros_octopus_free_status', 'WAITING_DELIVERY' );
		$order->update_meta_data( '_bros_octopus_free_last_message', 'PEPPOL' === $method
			? __( 'Octopus heeft de Peppol-verzending gestart. De connector wacht op de definitieve leveringsstatus.', 'bros-webshop-connector-for-octopus' )
			: __( 'Octopus heeft de factuur via e-mail verzonden (geldige Peppol-fallback). De connector wacht op de definitieve leveringsstatus en zal niet opnieuw verzenden.', 'bros-webshop-connector-for-octopus' )
		);
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				__( 'B.R.O.S.: Octopus-verzending gestart voor %1$s/%2$d via %3$s. De definitieve leveringsstatus wordt gecontroleerd zonder de verzendopdracht opnieuw uit te voeren.', 'bros-webshop-connector-for-octopus' ),
				$journal_key,
				$document_nr,
				$method
			)
		);
		$this->schedule_delivery_poll( $order, 45 );
	}

	private function poll_octopus_delivery( $order, $dossier_token ) {
		$dossier_id  = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		$bookyear_id = absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) );
		$document_nr = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 ) {
			return;
		}

		$result = $this->invoices->delivery_state( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token );
		if ( $this->is_auth_failure( $result ) ) {
			if ( '' !== $this->restore_dossier_session( $dossier_id ) ) {
				$this->schedule_delivery_poll( $order, 30 );
				return;
			}
			$this->auth_required( $order, __( 'De Octopus-sessie verliep tijdens de leveringscontrole. De factuur wordt niet opnieuw verzonden.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}
		if ( empty( $result['ok'] ) ) {
			$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'WAITING_DELIVERY' );
			$order->update_meta_data( '_bros_octopus_free_delivery_comment', isset( $result['message'] ) ? sanitize_text_field( (string) $result['message'] ) : '' );
			$order->save();
			$this->schedule_delivery_poll( $order );
			return;
		}

		$delivery_state = isset( $result['delivery_state'] ) ? strtoupper( sanitize_text_field( (string) $result['delivery_state'] ) ) : 'NONE';
		$order->update_meta_data( '_bros_octopus_free_delivery_state', $delivery_state );
		$order->update_meta_data( '_bros_octopus_free_delivery_comment', isset( $result['message'] ) ? sanitize_text_field( (string) $result['message'] ) : '' );
		$order->update_meta_data( '_bros_octopus_free_delivery_checked_at', current_time( 'mysql', true ) );
		if ( ! empty( $result['delivery_at'] ) ) {
			$order->update_meta_data( '_bros_octopus_free_delivery_at', sanitize_text_field( (string) $result['delivery_at'] ) );
		}

		switch ( DeliveryStateClassifier::classify( $delivery_state ) ) {

			case DeliveryStateClassifier::DELIVERED:
				if ( 'PEPPOL_SEND_OK' === $delivery_state ) {
					$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'DELIVERED_PEPPOL' );
					$order->update_meta_data( '_bros_octopus_free_status', 'PEPPOL_SENT' );
					$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Succesvol via Peppol verzonden.', 'bros-webshop-connector-for-octopus' ) );
					$this->clear_delivery_poll_state( $order );
					$order->save();
					/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
					$order->add_order_note( sprintf( __( 'B.R.O.S.: Octopus bevestigt PEPPOL_SEND_OK voor %1$s/%2$d.', 'bros-webshop-connector-for-octopus' ), $journal_key, $document_nr ) );
					return;
				}
				// EMAILED / PRINTED_AND_EMAILED: a valid, documented Peppol-first
				// fallback - never reported as a Peppol failure.
				$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'DELIVERED_EMAIL' );
				$order->update_meta_data( '_bros_octopus_free_status', 'OCTOPUS_EMAIL_SENT' );
				$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Verzonden via e-mail door Octopus.', 'bros-webshop-connector-for-octopus' ) );
				$this->clear_delivery_poll_state( $order );
				$order->save();
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				$order->add_order_note( sprintf( __( 'B.R.O.S.: Octopus bevestigt e-mailaflevering voor %1$s/%2$d.', 'bros-webshop-connector-for-octopus' ), $journal_key, $document_nr ) );
				return;

			case DeliveryStateClassifier::FAILED:
				$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'FAILED' );
				$this->clear_delivery_poll_state( $order );
				$order->save();
				$this->status( $order, 'ACTION_REQUIRED', SupportCode::PEPPOL_DELIVERY_FAILED, __( 'Octopus meldt dat de factuurverzending is mislukt. De connector verzendt niet blind opnieuw; controleer eerst de oorzaak in Octopus.', 'bros-webshop-connector-for-octopus' ) );
				return;

			case DeliveryStateClassifier::IN_PROGRESS:
				$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'WAITING_DELIVERY' );
				$order->update_meta_data( '_bros_octopus_free_status', 'WAITING_DELIVERY' );
				$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Peppol-verzending onderweg. De connector wacht op de definitieve leveringsstatus.', 'bros-webshop-connector-for-octopus' ) );
				$order->save();
				$this->schedule_delivery_poll( $order );
				return;

			case DeliveryStateClassifier::NOT_YET_CONFIRMED:
				// NONE/EXPORTED/PRINTED/PUBLISHED: none of these is a documented
				// terminal failure, so they are polled with the same bounded
				// backoff as PEPPOL_SENDING_IN_PROGRESS instead of being treated
				// as an immediate error. They are never reported as "delivered".
				$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'WAITING_DELIVERY' );
				$order->update_meta_data( '_bros_octopus_free_status', 'WAITING_DELIVERY' );
				$order->update_meta_data( '_bros_octopus_free_last_message', __( 'De factuur is bij Octopus in verwerking. De connector controleert later opnieuw zonder opnieuw te verzenden.', 'bros-webshop-connector-for-octopus' ) );
				$order->save();
				$this->schedule_delivery_poll( $order );
				return;

			default: // DeliveryStateClassifier::UNKNOWN - undocumented value, do not guess.
				$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'FAILED' );
				$this->clear_delivery_poll_state( $order );
				$order->save();
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				$this->status( $order, 'ACTION_REQUIRED', SupportCode::PEPPOL_DELIVERY_UNCERTAIN, sprintf( __( 'Octopus gaf leveringsstatus “%s” terug. De connector kan daar voor deze automatische verzendroute geen veilige eindconclusie uit trekken en verzendt niet opnieuw.', 'bros-webshop-connector-for-octopus' ), $delivery_state ) );
				return;
		}
	}

	private function schedule_delivery_poll( $order, $delay_override = 0 ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$scheduled = absint( $order->get_meta( '_bros_octopus_free_delivery_poll_scheduled_at', true ) );
		if ( $scheduled > time() + 2 ) {
			return;
		}

		$count  = absint( $order->get_meta( '_bros_octopus_free_delivery_poll_count', true ) ) + 1;
		$delays = array( 45, 90, 180, 300, 600, 900, 1800, 3600 );
		if ( $count > count( $delays ) ) {
			// The send request itself was accepted by Octopus (sendMethod MAIL or
			// PEPPOL) - only the final delivery confirmation stayed unconfirmed
			// after the full bounded backoff. This is deliberately NOT reported as
			// a send failure, and /invoices/send is never re-issued.
			$order->update_meta_data( '_bros_octopus_free_octopus_send_status', 'FAILED' );
			$order->save();
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::PEPPOL_DELIVERY_UNCERTAIN, __( 'Verzendopdracht werd door Octopus aanvaard, definitieve afleverstatus kon nog niet bevestigd worden. Controleer de Octopus Outbox voordat je handmatig ingrijpt; de factuur wordt niet opnieuw verzonden.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$delay  = $delay_override > 0 ? absint( $delay_override ) : $delays[ $count - 1 ];
		$run_at = time() + max( 15, $delay );
		$order->update_meta_data( '_bros_octopus_free_delivery_poll_count', $count );
		$order->update_meta_data( '_bros_octopus_free_delivery_poll_scheduled_at', $run_at );
		$order->save();

		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( 'bros_octopus_free_process_paid_order', array( absint( $order->get_id() ) ), 'bros-octopus-free' ) ) {
			return;
		}
		as_schedule_single_action( $run_at, 'bros_octopus_free_process_paid_order', array( absint( $order->get_id() ) ), 'bros-octopus-free' );
	}

	private function clear_delivery_poll_state( $order ) {
		$order->delete_meta_data( '_bros_octopus_free_delivery_poll_count' );
		$order->delete_meta_data( '_bros_octopus_free_delivery_poll_scheduled_at' );
	}


	/**
	 * Return the immutable delivery choice stored on this invoice. Missing
	 * markers belong to pre-RC3 invoices and therefore stay manual-review.
	 */
	private function order_uses_automatic_octopus_delivery( $order, $dossier_id ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return false;
		}
		$invoice_dossier_id = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		if ( $invoice_dossier_id <= 0 || $invoice_dossier_id !== absint( $dossier_id ) ) {
			return false;
		}
		return 'octopus_auto' === sanitize_key( (string) $order->get_meta( '_bros_octopus_free_invoice_delivery_mode', true ) );
	}



	private function maybe_send_b2c_pdf( $order ) {
		// v1.0.4: a MANUALLY_SKIPPED order was explicitly, administratively
		// closed out for local delivery (see skip_b2c_delivery()). That
		// decision must be persistent: never silently reset
		// _bros_octopus_free_b2c_delivery_required back to 'yes', and never start
		// a PDF e-mail or Peppol/send call for it again, no matter how many
		// times this method is re-entered (e.g. via relation repair or a
		// future reprocessing action). Only a separate, explicit "undo"
		// admin action may ever change this - none exists yet.
		if ( 'MANUALLY_SKIPPED' === strtoupper( (string) $order->get_meta( '_bros_octopus_free_b2c_email_status', true ) ) ) {
			return;
		}

		// 1.0.41-test: a later invoice may have exhausted its automatic
		// delivery-sequence retries while an earlier invoice still blocked it.
		// If that exact predecessor has since been resolved, clear only the stale
		// sequence metadata before re-evaluating the live FIFO guard below.
		$this->recover_resolved_delivery_blocker( $order );

		$customer_type = strtoupper( (string) $order->get_meta( '_bros_octopus_free_customer_type', true ) );
		$dossier_id    = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );

		// v0.5.42: the local official-Octopus-PDF e-mail route is no longer
		// B2C-only. B2B uses it when the separate Octopus Peppol-first switch
		// is OFF. When Peppol-first is armed, Octopus owns B2B delivery and may
		// itself fall back to e-mail; the local mailer must then stay silent to
		// prevent duplicate invoice e-mails.
		if ( ! in_array( $customer_type, array( 'B2C', 'B2B' ), true ) ) {
			$order->update_meta_data( '_bros_octopus_free_b2c_delivery_required', 'no' );
			$order->update_meta_data( '_bros_octopus_free_b2c_email_status', 'NOT_APPLICABLE' );
			$order->save();
			$this->wake_delivery_chain_after_resolution( $order );
			return;
		}

		if ( 'B2B' === $customer_type && $this->order_uses_automatic_octopus_delivery( $order, $dossier_id ) ) {
			$order->update_meta_data( '_bros_octopus_free_b2c_delivery_required', 'no' );
			$order->update_meta_data( '_bros_octopus_free_b2c_email_status', 'OCTOPUS_DELIVERY' );
			$order->save();
			$this->wake_delivery_chain_after_resolution( $order );
			return;
		}

		$order->update_meta_data( '_bros_octopus_free_b2c_delivery_required', 'yes' );
		$email_status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_b2c_email_status', true ) );
		if ( 'SENT' === $email_status ) {
			$order->save();
			return;
		}

		if ( 'SENDING' === $email_status ) {
			$order->save();
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::B2C_EMAIL_UNCERTAIN, __( 'De vorige factuurmailpoging stond al op “bezig”. Om een dubbele factuurmail te voorkomen wordt niet blind opnieuw verzonden. Controleer eerst de mailbox/mail-log.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		if ( 'DOORGEBOEKT' !== (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true ) ) {
			$order->update_meta_data( '_bros_octopus_free_b2c_email_status', 'WAITING_BOOKTHROUGH' );
			$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Factuurmail wacht: de Octopus-factuur moet eerst aantoonbaar doorgeboekt zijn.', 'bros-webshop-connector-for-octopus' ) );
			$order->save();
			return;
		}

		$pdf_path = (string) $order->get_meta( '_bros_octopus_free_pdf_path', true );
		if ( '' === $pdf_path || ! is_readable( $pdf_path ) ) {
			$order->update_meta_data( '_bros_octopus_free_b2c_email_status', 'WAITING_PDF' );
			$order->save();
			$this->status( $order, 'DELIVERY_BLOCKED', SupportCode::B2C_DELIVERY_BLOCKED, __( 'Factuuraflevering per e-mail is geblokkeerd omdat de officiële Octopus-PDF niet lokaal beschikbaar is.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$recipient = sanitize_email( (string) $order->get_billing_email() );
		if ( '' === $recipient || ! is_email( $recipient ) ) {
			$order->update_meta_data( '_bros_octopus_free_b2c_email_status', 'INVALID_EMAIL' );
			$order->save();
			$this->status( $order, 'ACTION_REQUIRED', SupportCode::B2C_EMAIL_INVALID, __( 'De factuur is geboekt en de PDF bestaat, maar het facturatie-e-mailadres is ongeldig. Er is niets verzonden.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$bookyear_id = absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) );
		$document_nr = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		$sequence = $this->delivery_sequence->can_send( $order, $dossier_id, $bookyear_id, $journal_key, $document_nr );
		if ( empty( $sequence['ok'] ) ) {
			$order->update_meta_data( '_bros_octopus_free_b2c_email_status', 'WAITING_SEQUENCE' );
			$order->update_meta_data( '_bros_octopus_free_b2c_sequence_blocking_order', isset( $sequence['blocking_order'] ) ? absint( $sequence['blocking_order'] ) : 0 );
			$order->update_meta_data( '_bros_octopus_free_b2c_sequence_blocking_doc', isset( $sequence['blocking_doc'] ) ? absint( $sequence['blocking_doc'] ) : 0 );
			$order->save();

			$retry = $this->schedule_delivery_retry( $order );
			if ( ! empty( $retry['exhausted'] ) ) {
				$this->status( $order, 'ACTION_REQUIRED', SupportCode::DELIVERY_RETRY_EXHAUSTED, __( 'De factuur wacht al het maximale aantal automatische controlerondes op een eerdere, nog niet afgehandelde factuur. Automatische controle is gestopt; handel de blokkerende factuur handmatig af (bijvoorbeeld via “Skip local invoice delivery”).', 'bros-webshop-connector-for-octopus' ) );
			} elseif ( empty( $retry['ok'] ) ) {
				$this->status( $order, 'ACTION_REQUIRED', SupportCode::DELIVERY_RETRY_SCHEDULING_FAILED, __( 'Er kon geen automatische vervolgcontrole worden ingepland voor deze wachtende factuur. Controleer de Action Scheduler-wachtrij en handel indien nodig handmatig af.', 'bros-webshop-connector-for-octopus' ) );
			} else {
				$this->status( $order, 'WAITING_DELIVERY_SEQUENCE', SupportCode::DELIVERY_SEQUENCE_BLOCKED, isset( $sequence['message'] ) ? $sequence['message'] : __( 'Een eerdere factuur moet eerst worden verwerkt.', 'bros-webshop-connector-for-octopus' ) );
			}
			return;
		}

		// The live sequence guard is now clear. Remove stale predecessor/retry
		// metadata left by an earlier SEND-204/SEND-207 wait so the order cannot
		// remain visually or logically tied to a predecessor that is already done.
		$order->delete_meta_data( '_bros_octopus_free_b2c_sequence_blocking_order' );
		$order->delete_meta_data( '_bros_octopus_free_b2c_sequence_blocking_doc' );
		$order->delete_meta_data( '_bros_octopus_free_b2c_sequence_wait_count' );
		$current_support_code = (string) $order->get_meta( '_bros_octopus_free_support_code', true );
		if ( in_array( $current_support_code, array( SupportCode::DELIVERY_SEQUENCE_BLOCKED, SupportCode::DELIVERY_RETRY_SCHEDULING_FAILED, SupportCode::DELIVERY_RETRY_EXHAUSTED ), true ) ) {
			$order->delete_meta_data( '_bros_octopus_free_support_code' );
		}
		$order->save();

		// Persist SENDING before wp_mail(). If PHP dies after the mail transport
		// accepted the message, a retry will stop instead of sending a duplicate.
		$order->update_meta_data( '_bros_octopus_free_b2c_email_status', 'SENDING' );
		$order->update_meta_data( '_bros_octopus_free_b2c_email_recipient', $recipient );
		$order->update_meta_data( '_bros_octopus_free_b2c_email_attempted_at', current_time( 'mysql', true ) );
		$order->save();

		$pdf_filename = sanitize_file_name( (string) $order->get_meta( '_bros_octopus_free_pdf_filename', true ) );
		$result = $this->b2c_mailer->send( $order, $pdf_path, $pdf_filename, $journal_key, $document_nr );
		if ( empty( $result['ok'] ) ) {
			$order->update_meta_data( '_bros_octopus_free_b2c_email_status', 'FAILED' );
			$order->save();
			$this->status( $order, 'DELIVERY_FAILED', SupportCode::B2C_EMAIL_FAILED, isset( $result['message'] ) ? $result['message'] : __( 'De factuurmail kon niet worden aangeboden aan WordPress.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$order->update_meta_data( '_bros_octopus_free_status', 'B2C_PDF_SENT' );
		$order->update_meta_data( '_bros_octopus_free_b2c_email_status', 'SENT' );
		$order->update_meta_data( '_bros_octopus_free_b2c_email_sent_at', current_time( 'mysql', true ) );
		$order->update_meta_data( '_bros_octopus_free_last_attempt_at', current_time( 'mysql', true ) );
		$order->update_meta_data( '_bros_octopus_free_b2c_email_recipient', isset( $result['recipient'] ) ? sanitize_email( $result['recipient'] ) : $recipient );
		$order->delete_meta_data( '_bros_octopus_free_support_code' );
		$order->update_meta_data( '_bros_octopus_free_last_message', __( 'Factuur is geboekt en de e-mailopdracht met de officiële Octopus-PDF is door WordPress geaccepteerd. Dit is geen technisch bewijs van uiteindelijke aflevering bij de mailbox.', 'bros-webshop-connector-for-octopus' ) );
		$order->save();
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$order->add_order_note( sprintf( __( 'B.R.O.S.: PDF-factuur %1$s/%2$d met officiële Octopus-PDF is in factuurvolgorde aangeboden aan het WordPress-mailsysteem voor %3$s. Peppol is niet gebruikt.', 'bros-webshop-connector-for-octopus' ), $journal_key, $document_nr, $recipient ) );
		$this->logger->info( 'Controlled Octopus PDF invoice email accepted by WordPress mail transport.', array( 'order_id' => $order->get_id(), 'dossier_id' => $dossier_id, 'bookyear_id' => $bookyear_id, 'journal_key' => $journal_key, 'document_nr' => $document_nr, 'pdf_email_delivery' => true, 'peppol' => false ) );
		$this->wake_delivery_chain_after_resolution( $order );
	}

	/**
	 * 1.0.41-test: clear an exhausted/stale delivery-sequence blocker only
	 * when the exact predecessor recorded on this order is now demonstrably
	 * resolved according to the same rule used by DeliverySequenceGuard.
	 * This never sends mail or writes to Octopus; it only removes obsolete
	 * local wait metadata so the live FIFO guard can be evaluated again.
	 */
	private function recover_resolved_delivery_blocker( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return false;
		}

		if ( 'WAITING_SEQUENCE' !== strtoupper( (string) $order->get_meta( '_bros_octopus_free_b2c_email_status', true ) ) ) {
			return false;
		}

		$blocking_order_id = absint( $order->get_meta( '_bros_octopus_free_b2c_sequence_blocking_order', true ) );
		if ( $blocking_order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return false;
		}

		$blocking_order = wc_get_order( $blocking_order_id );
		if ( ! $this->delivery_predecessor_is_resolved( $blocking_order ) ) {
			return false;
		}

		$order->update_meta_data( '_bros_octopus_free_b2c_sequence_recovered_from_order', $blocking_order_id );
		$order->delete_meta_data( '_bros_octopus_free_b2c_sequence_blocking_order' );
		$order->delete_meta_data( '_bros_octopus_free_b2c_sequence_blocking_doc' );
		$order->delete_meta_data( '_bros_octopus_free_b2c_sequence_wait_count' );
		$current_support_code = (string) $order->get_meta( '_bros_octopus_free_support_code', true );
		if ( in_array( $current_support_code, array( SupportCode::DELIVERY_SEQUENCE_BLOCKED, SupportCode::DELIVERY_RETRY_SCHEDULING_FAILED, SupportCode::DELIVERY_RETRY_EXHAUSTED ), true ) ) {
			$order->delete_meta_data( '_bros_octopus_free_support_code' );
		}
		$order->save();

		$this->logger->info(
			'Stale delivery-sequence blocker cleared because the recorded predecessor is now resolved.',
			array(
				'order_id'          => absint( $order->get_id() ),
				'blocking_order_id' => $blocking_order_id,
			)
		);

		return true;
	}

	/**
	 * Same terminal rule as DeliverySequenceGuard: an older invoice no longer
	 * blocks once local delivery is not required, was sent, or was explicitly
	 * marked as manually handled.
	 */
	private function delivery_predecessor_is_resolved( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return false;
		}

		if ( 'yes' !== (string) $order->get_meta( '_bros_octopus_free_b2c_delivery_required', true ) ) {
			return true;
		}

		$status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_b2c_email_status', true ) );
		return in_array( $status, array( 'SENT', 'MANUALLY_SKIPPED' ), true );
	}

	/**
	 * Complete the wake-up chain after this order becomes a non-blocking local
	 * delivery predecessor. If this order itself was just released from an
	 * older resolved predecessor, continue that older chain as well; otherwise
	 * later orders that originally cached the same old blocker could remain
	 * exhausted forever. The FIFO guard still decides what may actually send.
	 */
	private function wake_delivery_chain_after_resolution( $resolved_order ) {
		if ( ! is_object( $resolved_order ) || ! method_exists( $resolved_order, 'get_meta' ) ) {
			return;
		}

		$recovered_from_id = absint( $resolved_order->get_meta( '_bros_octopus_free_b2c_sequence_recovered_from_order', true ) );
		if ( $recovered_from_id > 0 && function_exists( 'wc_get_order' ) ) {
			$older_resolved = wc_get_order( $recovered_from_id );
			if ( $older_resolved ) {
				$this->wake_next_delivery_waiter( $older_resolved );
			}
			$resolved_order->delete_meta_data( '_bros_octopus_free_b2c_sequence_recovered_from_order' );
			$resolved_order->save();
		}

		$this->wake_next_delivery_waiter( $resolved_order );
	}

	/**
	 * When one invoice finishes local delivery, wake only the earliest later
	 * invoice that explicitly recorded this order as its blocker. Waking one
	 * waiter at a time preserves the FIFO chain: that waiter, once completed,
	 * wakes the next one. Exhausted retry counters are reset because the cause
	 * of the old wait has genuinely disappeared.
	 */
	private function wake_next_delivery_waiter( $resolved_order ) {
		if ( ! $this->delivery_predecessor_is_resolved( $resolved_order ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return false;
		}

		$dossier_id  = absint( $resolved_order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		$bookyear_id = absint( $resolved_order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
		$journal_key = strtoupper( sanitize_text_field( (string) $resolved_order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) );
		$document_nr = absint( $resolved_order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		$order_id    = absint( $resolved_order->get_id() );
		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 || $order_id <= 0 ) {
			return false;
		}

		$meta_query = array(
			'relation' => 'AND',
			array( 'key' => '_bros_octopus_free_invoice_dossier_id', 'value' => $dossier_id, 'compare' => '=', 'type' => 'NUMERIC' ),
			array( 'key' => '_bros_octopus_free_invoice_bookyear_id', 'value' => $bookyear_id, 'compare' => '=', 'type' => 'NUMERIC' ),
			array( 'key' => '_bros_octopus_free_invoice_journal', 'value' => $journal_key, 'compare' => '=' ),
			array( 'key' => '_bros_octopus_free_invoice_document_nr', 'value' => $document_nr, 'compare' => '>', 'type' => 'NUMERIC' ),
			array( 'key' => '_bros_octopus_free_b2c_email_status', 'value' => 'WAITING_SEQUENCE', 'compare' => '=' ),
			array( 'key' => '_bros_octopus_free_b2c_sequence_blocking_order', 'value' => $order_id, 'compare' => '=', 'type' => 'NUMERIC' ),
		);

		$candidate = false;
		try {
			if ( $this->hpos_storage_active() && function_exists( 'wc_get_orders' ) ) {
				$orders = wc_get_orders(
					array(
						'limit'      => 1,
						'return'     => 'objects',
						'orderby'    => 'meta_value_num',
						'meta_key'   => '_bros_octopus_free_invoice_document_nr', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- route-scoped FIFO wake-up capped at one row.
						'order'      => 'ASC',
						'meta_query' => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- route-scoped FIFO wake-up capped at one row.
					)
				);
				$candidate = is_array( $orders ) && ! empty( $orders ) ? reset( $orders ) : false;
			} elseif ( function_exists( 'get_posts' ) && function_exists( 'wc_get_order' ) ) {
				$ids = get_posts(
					array(
						'post_type'      => 'shop_order',
						'post_status'    => 'any',
						'posts_per_page' => 1,
						'fields'         => 'ids',
						'orderby'        => 'meta_value_num',
						'meta_key'       => '_bros_octopus_free_invoice_document_nr', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- route-scoped FIFO wake-up capped at one row.
						'order'          => 'ASC',
						'meta_query'     => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- route-scoped FIFO wake-up capped at one row.
					)
				);
				if ( is_array( $ids ) && ! empty( $ids ) ) {
					$candidate = wc_get_order( absint( reset( $ids ) ) );
				}
			}
		} catch ( \Throwable $e ) {
			$this->logger->warning(
				'Delivery-sequence waiter lookup failed safely.',
				array( 'resolved_order_id' => $order_id, 'error' => $e->getMessage() )
			);
			return false;
		}

		if ( ! is_object( $candidate ) || ! method_exists( $candidate, 'get_id' ) ) {
			return false;
		}

		$candidate_id = absint( $candidate->get_id() );
		if ( $candidate_id <= 0 ) {
			return false;
		}

		$candidate->update_meta_data( '_bros_octopus_free_b2c_sequence_wait_count', 0 );
		$candidate->save();

		if ( $this->has_pending_paid_order_action( $candidate_id ) ) {
			return true;
		}
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$next_action = as_next_scheduled_action( 'bros_octopus_free_process_paid_order', array( $candidate_id ), 'bros-octopus-free' );
			if ( true === $next_action || ( is_numeric( $next_action ) && (int) $next_action > 0 ) ) {
				return true;
			}
		}

		$action_id = as_schedule_single_action( time() + 5, 'bros_octopus_free_process_paid_order', array( $candidate_id ), 'bros-octopus-free', true );
		$action_id = is_numeric( $action_id ) ? absint( $action_id ) : 0;
		if ( $action_id <= 0 && ! $this->has_pending_paid_order_action( $candidate_id ) ) {
			$this->logger->warning(
				'Unable to schedule the next delivery-sequence waiter after its predecessor resolved.',
				array( 'order_id' => $candidate_id, 'resolved_order_id' => $order_id )
			);
			return false;
		}

		$this->logger->info(
			'Next delivery-sequence waiter scheduled after predecessor resolution.',
			array( 'order_id' => $candidate_id, 'resolved_order_id' => $order_id )
		);
		return true;
	}

	/**
	 * v1.0.4 round 3: returns an explicit result instead of failing silently,
	 * so the caller can distinguish "a future follow-up now genuinely exists"
	 * from "retries are exhausted", from "scheduling itself failed", and
	 * from "another worker currently owns this decision" (lock contention -
	 * NOT a failure of this order; see ensure_delivery_retry_scheduled()).
	 * Only the first three ever warrant surfacing anything to an
	 * administrator.
	 *
	 * @return array{ok:bool,exhausted:bool,reason:string}
	 */
	private function schedule_delivery_retry( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return array( 'ok' => false, 'exhausted' => false, 'reason' => 'invalid_order' );
		}

		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return array( 'ok' => false, 'exhausted' => false, 'reason' => 'action_scheduler_unavailable' );
		}

		$order_id = absint( $order->get_id() );
		$result   = $this->ensure_delivery_retry_scheduled( $order_id, $order );

		if ( 'retries_exhausted' === $result['reason'] ) {
			return array( 'ok' => false, 'exhausted' => true, 'reason' => $result['reason'] );
		}

		if ( 'lock_busy' === $result['reason'] ) {
			// Another worker currently owns the scheduling decision for this
			// exact order. That is not a technical failure of this order -
			// it must never surface ACTION_REQUIRED, never touch the retry
			// counter, and never be treated as "no follow-up exists" (the
			// other worker is, right now, determining exactly that).
			return array( 'ok' => true, 'exhausted' => false, 'reason' => $result['reason'] );
		}

		return array(
			'ok'        => ! empty( $result['scheduled'] ) || ! empty( $result['existing'] ),
			'exhausted' => false,
			'reason'    => $result['reason'],
		);
	}

	/**
	 * Atomically guarantee exactly one future pending
	 * `bros_octopus_free_process_paid_order` action for this order, and advance
	 * the wait/retry counter by exactly one ONLY at the moment this call
	 * itself is the one that actually realizes a new retry round.
	 *
	 * v1.0.4 round 3: the retry counter used to increment unconditionally
	 * BEFORE it was known whether a new retry would even be created -
	 * meaning an existing pending action, lock contention, or a genuine
	 * scheduling failure could all silently consume a retry round without
	 * one having actually occurred. The counter is now read once up front
	 * (to enforce the exhaustion ceiling before attempting anything) and
	 * only written back inside the successfully-acquired lock, in the same
	 * branch that just confirmed Action Scheduler accepted the new action -
	 * the one place a "retry round" has genuinely happened. Because only
	 * one worker can ever hold this order's lock at a time, only one
	 * worker can ever be in that branch for a given retry round, which is
	 * what rules out a concurrent double-increment.
	 *
	 * Mirrors BookThroughQueue::ensure_route_scheduled() for the
	 * pending-vs-in-progress distinction and the lock-guarded re-check
	 * before scheduling. Never scheduled as Action Scheduler's own $unique
	 * flag: a unique insert would be rejected as a duplicate of the CURRENT
	 * in-progress row when this runs from inside that very row's callback.
	 *
	 * @return array{scheduled:bool,existing:bool,action_id:int,reason:string}
	 */
	private function ensure_delivery_retry_scheduled( $order_id, $order ) {
		$order_id = absint( $order_id );
		$args     = array( $order_id );

		// A pending follow-up already exists: whatever call created it
		// already accounted for its own retry round. Nothing to schedule,
		// nothing to count, here.
		if ( $this->has_pending_paid_order_action( $order_id ) ) {
			return array( 'scheduled' => false, 'existing' => true, 'action_id' => 0, 'reason' => 'existing_action' );
		}

		// The retry budget is checked on the count as it stands right now -
		// no round has been consumed yet by this call.
		$waits_so_far = absint( $order->get_meta( '_bros_octopus_free_b2c_sequence_wait_count', true ) );
		if ( $waits_so_far >= self::DELIVERY_RETRY_MAX_WAITS ) {
			$order->add_order_note(
				sprintf(
					/* translators: %d: number of completed automatic wait rounds. */
					__( 'B.R.O.S.: automatische controle op de blokkerende eerdere factuur is gestopt na %d wachtrondes. Er wordt geen nieuwe automatische controle meer ingepland; deze factuur blijft in wachtstatus totdat een beheerder de blokkerende factuur afhandelt (bijvoorbeeld via “Skip local invoice delivery”).', 'bros-webshop-connector-for-octopus' ),
					$waits_so_far
				)
			);
			return array( 'scheduled' => false, 'existing' => false, 'action_id' => 0, 'reason' => 'retries_exhausted' );
		}

		$lock = $this->acquire_delivery_retry_lock( $order_id );
		if ( '' === $lock ) {
			// A genuinely busy (non-expired) lock: another worker is, right
			// now, responsible for this exact decision. Re-check once more
			// in case it finished between our first pending-check and now,
			// but otherwise this is contention, not a failure - see
			// schedule_delivery_retry().
			if ( $this->has_pending_paid_order_action( $order_id ) ) {
				return array( 'scheduled' => false, 'existing' => true, 'action_id' => 0, 'reason' => 'existing_action' );
			}
			return array( 'scheduled' => false, 'existing' => false, 'action_id' => 0, 'reason' => 'lock_busy' );
		}

		try {
			// Re-check under the lock to close the concurrent check/schedule race.
			if ( $this->has_pending_paid_order_action( $order_id ) ) {
				return array( 'scheduled' => false, 'existing' => true, 'action_id' => 0, 'reason' => 'existing_action' );
			}

			$action_id = as_schedule_single_action( time() + 60, 'bros_octopus_free_process_paid_order', $args, 'bros-octopus-free' );
			$action_id = is_numeric( $action_id ) ? absint( $action_id ) : 0;
			if ( $action_id > 0 ) {
				// Exactly one retry round is realized here - increment
				// once, strictly inside the lock, strictly at the moment
				// Action Scheduler has confirmed the new action exists.
				$order->update_meta_data( '_bros_octopus_free_b2c_sequence_wait_count', $waits_so_far + 1 );
				$order->save();
				return array( 'scheduled' => true, 'existing' => false, 'action_id' => $action_id, 'reason' => 'scheduled' );
			}

			// as_schedule_single_action() returned 0/false: Action Scheduler
			// genuinely rejected the insert. No retry round happened, so
			// nothing is incremented.
			$existing = $this->has_pending_paid_order_action( $order_id );
			return array( 'scheduled' => false, 'existing' => $existing, 'action_id' => 0, 'reason' => $existing ? 'existing_action' : 'schedule_failed' );
		} finally {
			$this->release_delivery_retry_lock( $order_id, $lock );
		}
	}

	/**
	 * First acquisition is unchanged: add_option() is already atomic
	 * (unique key on option_name). Only a genuinely EXPIRED lock may ever
	 * be taken over, and only through compare_and_swap_option() - a single
	 * atomic UPDATE keyed on the exact row this worker just read - never
	 * delete_option()-then-add_option(), which lets a second worker running
	 * the same stale check overwrite the FIRST worker's freshly acquired
	 * lock (the exact defect an independent review found).
	 */
	private function acquire_delivery_retry_lock( $order_id ) {
		$name  = self::DELIVERY_RETRY_LOCK_PREFIX . absint( $order_id );
		$token = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'bros-delivery-', true );
		$data  = array( 'token' => $token, 'expires' => time() + self::DELIVERY_RETRY_LOCK_TTL );

		if ( add_option( $name, $data, '', false ) ) {
			return $token;
		}

		$current = get_option( $name, array() );
		if ( ! is_array( $current ) || empty( $current['expires'] ) || (int) $current['expires'] >= time() ) {
			return '';
		}

		if ( $this->compare_and_swap_option( $name, $current, $data ) ) {
			return $token;
		}

		return '';
	}

	/**
	 * Ownership-safe release. A plain delete_option() removes a row by NAME
	 * only, so it could still delete a DIFFERENT worker's lock if that
	 * worker's takeover happened in the instant between the read below and
	 * the delete (this worker's own TTL expiring while it was still
	 * genuinely - if slowly - working). A conditional delete keyed on the
	 * exact value just read closes that race the same way
	 * compare_and_swap_option() closes it for takeover: it only ever
	 * removes the row this worker itself still recognises as its own.
	 */
	private function release_delivery_retry_lock( $order_id, $token ) {
		$name    = self::DELIVERY_RETRY_LOCK_PREFIX . absint( $order_id );
		$current = get_option( $name, array() );
		if ( ! is_array( $current ) || ! isset( $current['token'] ) || ! hash_equals( (string) $current['token'], (string) $token ) ) {
			return;
		}

		$this->compare_and_delete_option( $name, $current );
	}

	/**
	 * Atomic "replace this option's value only if it still exactly matches
	 * $expected_value" - a real compare-and-swap against wp_options.
	 * WordPress exposes no built-in primitive for "replace an EXISTING
	 * option only if unchanged"; update_option()/delete_option() always
	 * write unconditionally. This performs the compare and the write as
	 * ONE SQL statement, so the database - not PHP timing - decides who
	 * wins: only the caller whose WHERE clause still matches the live row
	 * affects it; every other concurrent attempt affects zero rows.
	 *
	 * Deliberately raw $wpdb, relying only on the RDBMS UPDATE statement
	 * being atomic - true for MySQL/MariaDB under any hosting setup, so
	 * this introduces no dependency on a specific web server or PHP
	 * process model, unlike a file lock or in-process mutex would.
	 */
	private function compare_and_swap_option( $name, array $expected_value, $new_value ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! function_exists( 'maybe_serialize' ) ) {
			return false;
		}

		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder, WordPress.DB.PreparedSQL.NotPrepared -- table name interpolation is the documented $wpdb->prepare() usage; all values are passed as %s placeholders.
				maybe_serialize( $new_value ),
				$name,
				maybe_serialize( $expected_value )
			)
		);

		if ( 1 !== (int) $affected ) {
			return false;
		}

		// A raw $wpdb write bypasses the object-cache bookkeeping that
		// update_option()/delete_option() normally do themselves; without
		// this, a subsequent get_option() could still return the
		// now-stale cached value instead of what was just written.
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $name, 'options' );
		}

		return true;
	}

	/**
	 * Same compare-and-swap principle applied to deletion: only removes the
	 * row if it still exactly matches $expected_value at the moment of the
	 * DELETE.
	 */
	private function compare_and_delete_option( $name, array $expected_value ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! function_exists( 'maybe_serialize' ) ) {
			return false;
		}

		$affected = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder, WordPress.DB.PreparedSQL.NotPrepared -- table name interpolation is the documented $wpdb->prepare() usage; all values are passed as %s placeholders.
				$name,
				maybe_serialize( $expected_value )
			)
		);

		if ( 1 !== (int) $affected ) {
			return false;
		}

		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $name, 'options' );
		}

		return true;
	}

	/**
	 * Whether a real FUTURE (pending) `bros_octopus_free_process_paid_order`
	 * action already exists for this order - deliberately excluding any
	 * action currently 'in-progress', mirroring
	 * BookThroughQueue::has_pending_route_action().
	 */
	private function has_pending_paid_order_action( $order_id ) {
		$args = array( absint( $order_id ) );

		if ( function_exists( 'as_get_scheduled_actions' ) ) {
			$status = class_exists( 'ActionScheduler_Store' ) ? \ActionScheduler_Store::STATUS_PENDING : 'pending';
			$ids    = as_get_scheduled_actions(
				array(
					'hook'     => 'bros_octopus_free_process_paid_order',
					'args'     => $args,
					'group'    => 'bros-octopus-free',
					'status'   => $status,
					'per_page' => 1,
				),
				'ids'
			);
			return is_array( $ids ) && ! empty( $ids );
		}

		if ( function_exists( 'as_next_scheduled_action' ) ) {
			// Real Action Scheduler returns boolean true (not a timestamp)
			// when the next matching action is in-progress; is_numeric()
			// correctly excludes that case here.
			$next = as_next_scheduled_action( 'bros_octopus_free_process_paid_order', $args, 'bros-octopus-free' );
			return is_numeric( $next ) && (int) $next > 0;
		}

		return false;
	}

	private function finalize_pdf( $order, $dossier_token, $document_date = '' ) {
		$dossier_id  = absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) );
		$bookyear_id = absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) );
		$journal_key = sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) );
		$document_nr = absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );

		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal_key || $document_nr <= 0 ) {
			return;
		}

		$pdf = $this->invoices->generate_pdf( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token );
		if ( empty( $pdf['ok'] ) ) {
			if ( $this->is_auth_failure( $pdf ) ) {
				if ( '' !== $this->restore_dossier_session( $dossier_id ) ) {
					$this->schedule_processing_retry( $order, SupportCode::RUNTIME_AUTH_REQUIRED, __( 'De Octopus-dossiersessie is automatisch vernieuwd. De connector probeert de officiële PDF opnieuw op te halen zonder een tweede factuur te maken.', 'bros-webshop-connector-for-octopus' ), 'session_restored', 10 );
					return;
				}
				$this->auth_required( $order, __( 'De Octopus-verkoopfactuur bestaat al, maar de sessie verliep vóór de PDF kon worden opgehaald en automatisch herstel lukte niet. Verbind Octopus opnieuw; er wordt geen tweede factuur gemaakt.', 'bros-webshop-connector-for-octopus' ) );
				return;
			}
			$this->status( $order, 'INVOICE_CREATED_PDF_FAILED', SupportCode::PDF_GENERATE_FAILED, __( 'De factuur bestaat in Octopus en wordt niet opnieuw aangemaakt, maar de veilige lokale PDF-generatie is mislukt.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$state = $this->state->get();
		$use_structured_name = ! array_key_exists( 'bros_document_naming_enabled', $state['meta'] ) || ! empty( $state['meta']['bros_document_naming_enabled'] );
		if ( '' === $document_date ) {
			$invoice = $this->invoices->get( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token );
			if ( ! empty( $invoice['ok'] ) && ! empty( $invoice['found'] ) && ! empty( $invoice['invoice']['documentDate'] ) ) {
				$document_date = substr( (string) $invoice['invoice']['documentDate'], 0, 10 );
			}
		}
		if ( '' === $document_date ) {
			$document_date = current_time( 'Y-m-d' );
		}

		$filename = '';
		if ( $use_structured_name ) {
			$party = $this->settings->document_party_name();
			$filename = $this->naming->build_filename(
				array(
					'date'            => $document_date,
					'party'           => $party,
					'document_type'   => 'FAC',
					'document_number' => $journal_key . '-' . $document_nr,
					'amount'          => number_format( (float) $order->get_total(), 2, '.', '' ) . strtoupper( (string) $order->get_currency() ),
				)
			);
		}
		if ( '' === $filename ) {
			$filename = 'Octopus_Factuur_' . sanitize_file_name( $journal_key . '-' . $document_nr ) . '.pdf';
		}

		$stored = $this->pdf_storage->store( $filename, $pdf['pdf_binary'] );
		if ( empty( $stored['ok'] ) ) {
			$this->logger->error(
				'Octopus PDF local storage failed.',
				array(
					'order_id'        => $order->get_id(),
					'storage_message' => isset( $stored['message'] ) ? (string) $stored['message'] : '',
				)
			);
			$this->status( $order, 'INVOICE_CREATED_PDF_STORE_FAILED', SupportCode::PDF_STORE_FAILED, __( 'De factuur bestaat in Octopus en de PDF werd ontvangen, maar WordPress kon het lokale PDF-bestand niet opslaan.', 'bros-webshop-connector-for-octopus' ) );
			return;
		}

		$order->update_meta_data( '_bros_octopus_free_status', 'PDF_READY' );
		$order->update_meta_data( '_bros_octopus_free_pdf_filename', sanitize_file_name( $stored['filename'] ) );
		$order->update_meta_data( '_bros_octopus_free_pdf_path', (string) $stored['path'] );
		$order->delete_meta_data( '_bros_octopus_free_pdf_url' );
		$order->update_meta_data( '_bros_octopus_free_pdf_ready_at', current_time( 'mysql', true ) );
		$order->update_meta_data( '_bros_octopus_free_last_attempt_at', current_time( 'mysql', true ) );
		$this->clear_processing_retry_state( $order );
		$order->save();
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$order->add_order_note( sprintf( __( 'B.R.O.S.: veilige Octopus-PDF lokaal opgeslagen als “%s”. De PDF is lokaal klaar. De factuurmail wordt pas na doorboeken aangeboden; Peppol-first wordt alleen gebruikt wanneer die route expliciet actief is.', 'bros-webshop-connector-for-octopus' ), $stored['filename'] ) );
		$this->logger->info( 'WooCommerce order created an Octopus invoice and local PDF.', array( 'order_id' => $order->get_id(), 'dossier_id' => $dossier_id, 'bookyear_id' => $bookyear_id, 'journal_key' => $journal_key, 'document_nr' => $document_nr, 'structured_filename' => $use_structured_name, 'outbound_delivery' => $this->gate->can_send_b2c_pdf() ) );
	}

	private function invoice_reference_matches( array $invoice, $expected ) {
		$expected = sanitize_text_field( (string) $expected );
		if ( isset( $invoice['orderReference'] ) && sanitize_text_field( (string) $invoice['orderReference'] ) === $expected ) {
			return true;
		}

		// Legacy recovery for invoices created by v0.3.0-v0.3.2, where the
		// Woo identity was stored in Octopus `reference` (shown as bank ref.).
		return isset( $invoice['reference'] ) && sanitize_text_field( (string) $invoice['reference'] ) === $expected;
	}

	private function delivery_profile( $order ) {
		$has_digital  = false;
		$has_physical = false;

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product = is_object( $item ) && method_exists( $item, 'get_product' ) ? $item->get_product() : false;
			if ( ! $product ) {
				$has_physical = true;
				continue;
			}
			$is_digital = ( method_exists( $product, 'is_virtual' ) && $product->is_virtual() )
				|| ( method_exists( $product, 'is_downloadable' ) && $product->is_downloadable() );
			if ( $is_digital ) {
				$has_digital = true;
			} else {
				$has_physical = true;
			}
		}

		if ( ! empty( $order->get_items( 'shipping' ) ) ) {
			$has_physical = true;
		}

		if ( $has_digital && ! $has_physical ) {
			$delivery_type = 'DIGITAL_DOWNLOAD';
		} elseif ( $has_physical && ! $has_digital ) {
			$delivery_type = 'PHYSICAL';
		} elseif ( $has_digital && $has_physical ) {
			$delivery_type = 'MIXED';
		} else {
			$delivery_type = 'UNKNOWN';
		}

		$date_obj = method_exists( $order, 'get_date_paid' ) ? $order->get_date_paid() : false;
		$delivery_date = $date_obj ? $date_obj->date( 'Y-m-d' ) : '';
		$vat_nr = $this->vat_number( $order );
		$customer_type = $this->explicit_customer_type( $order );

		return array(
			'customer_type' => 'business' === $customer_type ? 'B2B' : ( 'private' === $customer_type ? 'B2C' : ( '' !== $vat_nr ? 'B2B' : 'B2C' ) ),
			'delivery_type' => $delivery_type,
			'delivery_date' => $delivery_date,
			'payment_method' => method_exists( $order, 'get_payment_method_title' ) ? sanitize_text_field( (string) $order->get_payment_method_title() ) : '',
		);
	}


	/**
	 * Stable order reference for Octopus. Existing/pending references are kept
	 * unchanged so upgrades never break duplicate recovery for older orders.
	 */
	private function order_reference( $order ) {
		$pending = sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_pending_reference', true ) );
		if ( '' !== $pending ) {
			return $pending;
		}

		$stored = sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_order_reference', true ) );
		if ( '' !== $stored ) {
			return $stored;
		}

		$order_number = method_exists( $order, 'get_order_number' ) ? sanitize_text_field( (string) $order->get_order_number() ) : (string) absint( $order->get_id() );
		$order_number = preg_replace( '/[^A-Za-z0-9-]+/', '-', remove_accents( $order_number ) );
		$order_number = trim( (string) $order_number, '-' );
		return 'WC-' . $this->settings->webshop_code() . '-' . ( '' !== $order_number ? $order_number : absint( $order->get_id() ) );
	}

	/**
	 * 1.0.55-test: Octopus's official InvoiceServiceData.reference ("Bank
	 * ref."), a field entirely separate from orderReference/order_reference()
	 * above. A production Peppol send failed with "De factuur heeft geen
	 * referentie" until this was filled in manually in Octopus - Octopus
	 * requires it before a document can be sent via Peppol.
	 *
	 * "Generate only when empty. Never overwrite." $existing_reference is the
	 * one and only source of truth for an already-present value; nothing in
	 * this plugin currently stores an explicit Bank ref. anywhere (checked:
	 * no such order/refund meta exists), so callers pass '' today, but this
	 * signature keeps a future, deliberately-stored explicit reference from
	 * ever being silently replaced.
	 *
	 * This never re-reads or re-writes an existing Octopus document: it only
	 * feeds the CREATE payload for a document Octopus does not have yet (see
	 * call sites), so a live, already-created Octopus invoice/credit note is
	 * never touched by this method.
	 */
	private function resolve_invoice_reference( $existing_reference, $type_prefix, $id ) {
		$existing = trim( sanitize_text_field( (string) $existing_reference ) );
		if ( '' !== $existing ) {
			return $existing;
		}

		$generated = $this->generate_structured_communication( $type_prefix, $id );
		if ( '' === $generated || ! $this->validate_structured_communication( $generated ) ) {
			// Fail closed: never invent an unverifiable reference. The invoice
			// is still created without one, exactly as before this feature -
			// Octopus will simply require the same manual Bank ref. entry a
			// PEPPOL send already required before this change existed.
			return '';
		}
		return $generated;
	}

	/**
	 * Deterministic Belgian gestructureerde mededeling / OGM-VCS ("+++DDD/
	 * DDDDD/DDDDD+++"), the official NBB structured-communication format -
	 * not a B.R.O.S.-invented one. Verified against a real Octopus-generated
	 * example from production: base 1825010001 -> checksum 09 ->
	 * "+++182/5010/00109+++", which this exact algorithm reproduces.
	 *
	 * The 10-digit base is $type_prefix (1 digit) + $id zero-padded to 9
	 * digits. $type_prefix keeps invoices and credit notes in disjoint
	 * numeric namespaces (see REFERENCE_TYPE_* constants) so the two can
	 * never collide even though an order ID and a refund ID are not
	 * guaranteed to come from the same unique ID sequence. Within one
	 * namespace, uniqueness follows directly from the uniqueness of the
	 * WooCommerce order/refund ID that $id must be. Pure function of $id, so
	 * a retry that calls this again for the same order/refund always
	 * reproduces the exact same reference - no separate persistence needed.
	 */
	private function generate_structured_communication( $type_prefix, $id ) {
		$type_prefix = absint( $type_prefix );
		$id          = absint( $id );
		if ( $type_prefix < 1 || $type_prefix > 9 || $id <= 0 || $id > 999999999 ) {
			return '';
		}

		$base = $type_prefix . str_pad( (string) $id, 9, '0', STR_PAD_LEFT );
		if ( 10 !== strlen( $base ) || ! ctype_digit( $base ) ) {
			return '';
		}

		// Digit-by-digit modulo, not native int/float arithmetic on the full
		// 10-digit number: portable regardless of the platform's integer
		// size, and trivial to verify against the NBB algorithm by eye.
		$remainder = 0;
		foreach ( str_split( $base ) as $digit ) {
			$remainder = ( $remainder * 10 + (int) $digit ) % 97;
		}
		$check = 0 === $remainder ? 97 : $remainder;

		return sprintf(
			'+++%s/%s/%s%s+++',
			substr( $base, 0, 3 ),
			substr( $base, 3, 4 ),
			substr( $base, 7, 3 ),
			str_pad( (string) $check, 2, '0', STR_PAD_LEFT )
		);
	}

	/**
	 * Defensive re-validation of a "+++DDD/DDDD/DDDDD+++" structured
	 * communication: format AND checksum. Used both on this class's own
	 * freshly generated value (belt-and-braces before it is ever sent to
	 * Octopus) and would equally reject a malformed pre-existing value.
	 */
	private function validate_structured_communication( $reference ) {
		if ( ! preg_match( '/^\+\+\+(\d{3})\/(\d{4})\/(\d{3})(\d{2})\+\+\+$/', (string) $reference, $m ) ) {
			return false;
		}
		$base      = $m[1] . $m[2] . $m[3];
		$remainder = 0;
		foreach ( str_split( $base ) as $digit ) {
			$remainder = ( $remainder * 10 + (int) $digit ) % 97;
		}
		$expected_check = 0 === $remainder ? 97 : $remainder;
		return (int) $m[4] === $expected_check;
	}

	/** Short accountant-facing Octopus comment; technical diagnostics stay local. */
	private function invoice_comment( $order, array $delivery, array $nl_tax ) {
		$parts = array( 'WooCommerce', 'bestelling ' . sanitize_text_field( (string) $order->get_order_number() ) );
		if ( 'DIGITAL_DOWNLOAD' === ( isset( $delivery['delivery_type'] ) ? $delivery['delivery_type'] : '' ) ) {
			$parts[] = 'digitaal';
		}
		if ( ! empty( $nl_tax['applies'] ) && 'nl_b2b_reverse_charge' === sanitize_key( isset( $nl_tax['route'] ) ? (string) $nl_tax['route'] : '' ) ) {
			$parts[] = 'btw verlegd';
		}
		if ( ! empty( $nl_tax['vat_unconfirmed_charged'] ) ) {
			// v1.0.9: het werkelijke opgegeven btw-nummer blijft zichtbaar als audit-
			// bewijs, ook al wordt het NOOIT als officieel btw-nummer op de Octopus-
			// relatie gezet (zie relation_payload()). Volledige toelichting staat
			// daarnaast in de ordernotitie en het statuspaneel.
			$submitted_vat = $this->vat_number( $order );
			$parts[] = '' !== $submitted_vat
				? sprintf( 'btw-nr %s niet bevestigd (VIES), btw aangerekend', $submitted_vat )
				: 'btw-nr niet bevestigd (VIES), btw aangerekend';
		}
		return substr( implode( ' | ', $parts ), 0, 160 );
	}

	private function store_runtime_classification( $order, $reference, array $delivery ) {
		$order->update_meta_data( '_bros_octopus_free_order_reference', sanitize_text_field( (string) $reference ) );
		$order->update_meta_data( '_bros_octopus_free_customer_type', sanitize_key( isset( $delivery['customer_type'] ) ? $delivery['customer_type'] : '' ) );
		$order->update_meta_data( '_bros_octopus_free_delivery_type', sanitize_key( isset( $delivery['delivery_type'] ) ? $delivery['delivery_type'] : '' ) );
		$order->update_meta_data( '_bros_octopus_free_delivery_date', sanitize_text_field( isset( $delivery['delivery_date'] ) ? $delivery['delivery_date'] : '' ) );
		$order->update_meta_data( '_bros_octopus_free_payment_method', sanitize_text_field( isset( $delivery['payment_method'] ) ? $delivery['payment_method'] : '' ) );
		$order->update_meta_data( '_bros_octopus_free_woo_payment_status', 'PAID' );
		$order->update_meta_data( '_bros_octopus_free_reconciliation_status', 'NOT_MANAGED_BY_CONNECTOR_CORE' );
		$order->save();
	}

	private function external_relation_id( $order ) {
		/*
		 * RC24: de boekhoudrelatie volgt de actuele facturatie-identiteit.
		 * - B2B met gecontroleerd btw-nummer: btw-nummer is primair.
		 * - Overige gevallen: facturatie-e-mail is primair.
		 * - WooCommerce customer-ID blijft alleen fallback.
		 */
		$vat_number = $this->vat_number( $order );
		$customer_type = $this->explicit_customer_type( $order );

		$checkout_validation_status = sanitize_key( (string) $order->get_meta( '_bros_octopus_free_checkout_vat_validation_status', true ) );
		$manual_state = sanitize_key( (string) $order->get_meta( '_bros_vat_verification_state', true ) );
		$manual_verified = sanitize_key( (string) $order->get_meta( '_bros_vat_verified', true ) );

		$vat_verified = (
			'valid' === $checkout_validation_status
			|| ( 'verified' === $manual_state && 'yes' === $manual_verified )
		);

		if ( 'business' === $customer_type && '' !== $vat_number && $vat_verified ) {
			$identity = 'vat:' . $vat_number;
		} else {
			$email = strtolower( sanitize_email( (string) $order->get_billing_email() ) );
			if ( '' !== $email ) {
				$identity = 'email:' . $email;
			} elseif ( $order->get_customer_id() > 0 ) {
				$identity = 'customer:' . absint( $order->get_customer_id() );
			} else {
				$identity = 'order:' . absint( $order->get_id() );
			}
		}

		$hash = hash( 'sha256', home_url( '/' ) . '|' . $identity );
		$id   = hexdec( substr( $hash, 0, 7 ) );
		return max( 1, (int) $id );
	}

	/**
	 * RC23-en-ouder sleutel, uitsluitend als veilige migratie-fallback.
	 * Nieuwe relaties worden nooit met deze legacy-sleutel aangemaakt.
	 */
	private function legacy_external_relation_id( $order ) {
		$identity = $order->get_customer_id() > 0
			? 'customer:' . absint( $order->get_customer_id() )
			: 'email:' . strtolower( sanitize_email( (string) $order->get_billing_email() ) );

		$hash = hash( 'sha256', home_url( '/' ) . '|' . $identity );
		$id   = hexdec( substr( $hash, 0, 7 ) );
		return max( 1, (int) $id );
	}

	/**
	 * Phase 2A fiscal stripping: the single, reused country resolution for the
	 * Free Belgium-only guard in process() and process_refund(). Mirrors the
	 * exact billing/shipping resolution CustomerClassifier and the former
	 * NetherlandsTaxPolicy already used elsewhere in this codebase: shipping
	 * country wins when present, otherwise billing country.
	 */
	private function resolve_order_country( $order ) {
		if ( ! is_object( $order ) ) {
			return '';
		}
		$billing_country  = method_exists( $order, 'get_billing_country' ) ? strtoupper( sanitize_text_field( (string) $order->get_billing_country() ) ) : '';
		$shipping_country = method_exists( $order, 'get_shipping_country' ) ? strtoupper( sanitize_text_field( (string) $order->get_shipping_country() ) ) : '';
		return '' !== $shipping_country ? $shipping_country : $billing_country;
	}

	private function vat_number( $order ) {
		if ( 'private' === $this->explicit_customer_type( $order ) ) {
			return '';
		}

		$keys = array(
			'_billing_eu_vat_number', 'billing_eu_vat_number',
			'_billing_vat_number', 'billing_vat_number', '_billing_vat', 'billing_vat',
			'_billing_btw_nummer', 'billing_btw_nummer', '_billing_tax_id', 'billing_tax_id',
			'vat_number', '_vat_number', 'billing_vat_id', '_billing_vat_id',
		);
		$value = '';
		foreach ( $keys as $key ) {
			$candidate = trim( (string) $order->get_meta( $key, true ) );
			if ( '' !== $candidate ) {
				$value = $candidate;
				break;
			}
		}
		$value = (string) apply_filters( 'bros_octopus_free_order_vat_number', $value, $order );
		return strtoupper( preg_replace( '/[^A-Z0-9]/i', '', $value ) );
	}


	/**
	 * Cross-plugin vocabulary contract with B.R.O.S. Sales Checkout (Legal):
	 * that plugin's checkout radio stores the customer-type choice as
	 * 'consumer' / 'business' (see checkout_fields()), not 'private'. Without
	 * this normalisation, a correctly-chosen "Particulier" order was never
	 * recognised here at all -- the 'private' === ... guards below and in
	 * vat_number()/delivery_profile() silently fell through as if no
	 * explicit customer type had been recorded, defeating their purpose as a
	 * safety net (order #168 investigation). 'private' stays supported for
	 * any other integration that already writes it directly.
	 */
	private function explicit_customer_type( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return '';
		}
		foreach ( array( '_billing_customer_type', 'billing_customer_type' ) as $key ) {
			$value = sanitize_key( (string) $order->get_meta( $key, true ) );
			if ( 'consumer' === $value ) {
				$value = 'private';
			}
			if ( in_array( $value, array( 'private', 'business' ), true ) ) {
				return $value;
			}
		}
		return '';
	}

	private function relation_matches_order( array $relation, $order ) {
		$expected_name = trim( (string) $order->get_billing_company() );
		if ( '' === $expected_name ) {
			$expected_name = trim( (string) $order->get_billing_first_name() . ' ' . (string) $order->get_billing_last_name() );
		}
		$expected = array(
			'naam'       => $expected_name,
			'e-mail'     => sanitize_email( (string) $order->get_billing_email() ),
			'land'       => strtoupper( sanitize_text_field( (string) $order->get_billing_country() ) ),
			'postcode'   => sanitize_text_field( (string) $order->get_billing_postcode() ),
			'plaats'     => sanitize_text_field( (string) $order->get_billing_city() ),
			'adres'      => trim( sanitize_text_field( (string) $order->get_billing_address_1() . ' ' . (string) $order->get_billing_address_2() ) ),
		);
		$actual = array(
			'naam'       => isset( $relation['name'] ) ? (string) $relation['name'] : '',
			'e-mail'     => isset( $relation['email'] ) ? (string) $relation['email'] : '',
			'land'       => isset( $relation['country'] ) ? (string) $relation['country'] : '',
			'postcode'   => isset( $relation['postalCode'] ) ? (string) $relation['postalCode'] : '',
			'plaats'     => isset( $relation['city'] ) ? (string) $relation['city'] : '',
			'adres'      => isset( $relation['streetAndNr'] ) ? (string) $relation['streetAndNr'] : '',
		);

		$mismatches = array();
		$compared   = 0;
		foreach ( $expected as $label => $expected_value ) {
			$actual_value = isset( $actual[ $label ] ) ? (string) $actual[ $label ] : '';
			if ( '' === trim( $expected_value ) || '' === trim( $actual_value ) ) {
				continue;
			}
			++$compared;
			if ( $this->normalize_relation_value( $label, $expected_value ) !== $this->normalize_relation_value( $label, $actual_value ) ) {
				$mismatches[] = $label;
			}
		}

		// If Octopus ever returns only a relation key/external id and no comparable
		// identity fields, do not claim that the old customer mapping is safe.
		if ( 0 === $compared ) {
			$mismatches[] = __( 'identiteitsgegevens niet controleerbaar', 'bros-webshop-connector-for-octopus' );
		}

		return array(
			'matches'    => empty( $mismatches ),
			'mismatches' => array_values( array_unique( $mismatches ) ),
		);
	}

	private function normalize_relation_value( $field, $value ) {
		$value = trim( (string) $value );
		if ( 'e-mail' === $field ) {
			return strtolower( sanitize_email( $value ) );
		}
		if ( 'land' === $field ) {
			return strtoupper( sanitize_text_field( $value ) );
		}

		$value = function_exists( 'remove_accents' ) ? remove_accents( $value ) : $value;
		$value = strtolower( $value );
		return preg_replace( '/[^a-z0-9]/', '', $value );
	}

	private function vat_type( $country, $has_vat ) {
		$eu = array( 'AT','BE','BG','HR','CY','CZ','DE','DK','EE','ES','FI','FR','GR','HU','IE','IT','LT','LU','LV','MT','NL','PL','PT','RO','SE','SI','SK' );
		if ( $has_vat ) {
			if ( 'BE' === $country ) {
				return 1;
			}
			return in_array( $country, $eu, true ) ? 4 : 6;
		}
		if ( 'BE' === $country || '' === $country ) {
			return 7;
		}
		return in_array( $country, $eu, true ) ? 8 : 9;
	}



	private function is_auth_failure( $result ) {
		return is_array( $result ) && isset( $result['status'] ) && 401 === (int) $result['status'];
	}

	private function auth_required( $order, $message ) {
		$this->tokens->clear_dossier_token();
		$this->status( $order, 'AUTH_REQUIRED', SupportCode::RUNTIME_AUTH_REQUIRED, $message );
	}

	private function has_refund( $order ) {
		if ( ! is_object( $order ) ) {
			return false;
		}

		if ( method_exists( $order, 'get_total_refunded' ) && abs( (float) $order->get_total_refunded() ) > 0.000001 ) {
			return true;
		}

		if ( method_exists( $order, 'get_refunds' ) ) {
			$refunds = $order->get_refunds();
			return is_array( $refunds ) && ! empty( $refunds );
		}

		return false;
	}

	private function mark_duplicate_guard_hit( $order, $journal_key, $document_nr ) {
		$count = absint( $order->get_meta( '_bros_octopus_free_duplicate_guard_hits', true ) ) + 1;
		$order->update_meta_data( '_bros_octopus_free_duplicate_guard_hits', $count );
		$order->update_meta_data( '_bros_octopus_free_duplicate_guard_last_at', current_time( 'mysql', true ) );
		$order->update_meta_data( '_bros_octopus_free_last_attempt_at', current_time( 'mysql', true ) );
		$order->update_meta_data(
			'_bros_octopus_free_last_message',
			sprintf(
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				__( 'Duplicate guard actief: deze WooCommerce-order is al gekoppeld aan Octopus-factuur %1$s/%2$d. Er wordt geen tweede verkoopfactuur aangemaakt; alleen ontbrekende veilige vervolgstappen worden gecontroleerd.', 'bros-webshop-connector-for-octopus' ),
				sanitize_text_field( (string) $journal_key ),
				absint( $document_nr )
			)
		);
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				__( 'B.R.O.S. Octopus duplicate guard: bestaande factuur %1$s/%2$d herkend. Geen tweede factuur aangemaakt (controle #%3$d).', 'bros-webshop-connector-for-octopus' ),
				sanitize_text_field( (string) $journal_key ),
				absint( $document_nr ),
				$count
			)
		);

		$this->logger->info(
			'WooCommerce order duplicate guard reused existing Octopus invoice.',
			array(
				'order_id'    => absint( $order->get_id() ),
				'journal_key' => sanitize_text_field( (string) $journal_key ),
				'document_nr' => absint( $document_nr ),
				'hit_count'   => $count,
			)
		);
	}

	private function store_order_preflight( $order, array $line_result, $gross ) {
		$counts = isset( $line_result['source_counts'] ) && is_array( $line_result['source_counts'] ) ? $line_result['source_counts'] : array();
		$preflight = array(
			'checked_at'       => current_time( 'mysql', true ),
			'line_count'       => isset( $line_result['lines'] ) && is_array( $line_result['lines'] ) ? count( $line_result['lines'] ) : 0,
			'product_lines'    => isset( $counts['line_item'] ) ? absint( $counts['line_item'] ) : 0,
			'shipping_lines'   => isset( $counts['shipping'] ) ? absint( $counts['shipping'] ) : 0,
			'fee_lines'        => isset( $counts['fee'] ) ? absint( $counts['fee'] ) : 0,
			'vat_rates'        => isset( $line_result['vat_rates'] ) && is_array( $line_result['vat_rates'] ) ? array_map( 'floatval', $line_result['vat_rates'] ) : array(),
			'coupon_codes'     => isset( $line_result['coupon_codes'] ) && is_array( $line_result['coupon_codes'] ) ? array_map( 'sanitize_text_field', $line_result['coupon_codes'] ) : array(),
			'discount_total'   => isset( $line_result['discount_total'] ) ? round( (float) $line_result['discount_total'], 2 ) : 0.0,
			'discount_tax'     => isset( $line_result['discount_tax'] ) ? round( (float) $line_result['discount_tax'], 2 ) : 0.0,
			'captured_net'     => isset( $line_result['captured_net'] ) ? round( (float) $line_result['captured_net'], 2 ) : 0.0,
			'captured_tax'     => isset( $line_result['captured_tax'] ) ? round( (float) $line_result['captured_tax'], 2 ) : 0.0,
			'captured_gross'   => round( (float) $gross, 2 ),
			'woo_order_total'  => method_exists( $order, 'get_total' ) ? round( (float) $order->get_total(), 2 ) : 0.0,
			'mixed_vat'        => isset( $line_result['vat_rates'] ) && is_array( $line_result['vat_rates'] ) && count( $line_result['vat_rates'] ) > 1,
			'tax_route'        => isset( $line_result['tax_route'] ) ? sanitize_key( (string) $line_result['tax_route'] ) : '',
			'refund_detected'  => false,
		);

		$order->update_meta_data( '_bros_octopus_free_order_preflight', $preflight );
		$order->update_meta_data( '_bros_octopus_free_last_attempt_at', current_time( 'mysql', true ) );
		$order->save();

		$this->logger->info(
			'WooCommerce order financial preflight passed before Octopus write.',
			array(
				'order_id'        => absint( $order->get_id() ),
				'line_count'      => $preflight['line_count'],
				'vat_rates'       => $preflight['vat_rates'],
				'coupon_count'    => count( $preflight['coupon_codes'] ),
				'shipping_lines'  => $preflight['shipping_lines'],
				'fee_lines'       => $preflight['fee_lines'],
				'captured_gross'  => $preflight['captured_gross'],
				'woo_order_total' => $preflight['woo_order_total'],
				'tax_route'       => $preflight['tax_route'],
			)
		);
	}


	private function store_tax_policy_diagnostics( $order, array $tax_policy ) {
		$route = isset( $tax_policy['route'] ) ? sanitize_key( (string) $tax_policy['route'] ) : '';
		$order->update_meta_data( '_bros_octopus_free_tax_country', isset( $tax_policy['country'] ) ? strtoupper( sanitize_text_field( (string) $tax_policy['country'] ) ) : '' );
		$order->update_meta_data( '_bros_octopus_free_tax_route', $route );
		$order->update_meta_data( '_bros_octopus_free_tax_policy_ok', ! empty( $tax_policy['ok'] ) ? 'yes' : 'no' );
		$order->update_meta_data( '_bros_octopus_free_tax_vat_code_override', isset( $tax_policy['vat_code_override'] ) ? sanitize_text_field( (string) $tax_policy['vat_code_override'] ) : '' );
		$order->update_meta_data( '_bros_octopus_free_tax_vies_validated', ! empty( $tax_policy['vat_number_online_validated'] ) ? 'yes' : 'no' ); // Legacy diagnostic key.
		$order->update_meta_data( '_bros_octopus_free_tax_vies_status', isset( $tax_policy['vat_validation_status'] ) ? sanitize_key( (string) $tax_policy['vat_validation_status'] ) : '' ); // Legacy diagnostic key.
		$order->update_meta_data( '_bros_octopus_free_tax_vies_source', isset( $tax_policy['vat_validation_source'] ) ? sanitize_key( (string) $tax_policy['vat_validation_source'] ) : '' ); // Legacy diagnostic key.
		$order->update_meta_data( '_bros_octopus_free_tax_verification_status', isset( $tax_policy['vat_validation_status'] ) ? sanitize_key( (string) $tax_policy['vat_validation_status'] ) : '' );
		$order->update_meta_data( '_bros_octopus_free_tax_verification_source', isset( $tax_policy['vat_validation_source'] ) ? sanitize_key( (string) $tax_policy['vat_validation_source'] ) : '' );
		// v1.0.9: keep the customer-submitted VAT number as its own clearly-labeled
		// audit field, independent of whether it was ever confirmed and regardless
		// of what (if anything) ends up on the Octopus relation's official VAT
		// field. Never used for any fiscal decision - read-only audit trail.
		$submitted_vat_number = $this->vat_number( $order );
		if ( '' !== $submitted_vat_number ) {
			$order->update_meta_data( '_bros_octopus_free_tax_vat_number_submitted', $submitted_vat_number );
		}
		$order->save();
	}

	private function state_meta() {
		$state = $this->state->get();
		return isset( $state['meta'] ) && is_array( $state['meta'] ) ? $state['meta'] : array();
	}

	private function human_date( $date ) {
		$timestamp = strtotime( (string) $date );
		if ( ! $timestamp ) {
			return sanitize_text_field( (string) $date );
		}
		return function_exists( 'wp_date' ) ? wp_date( 'd/m/Y', $timestamp ) : gmdate( 'd/m/Y', $timestamp );
	}

	private function relation_error( $code, $message ) {
		return array( 'ok' => false, 'outcome' => 'ACTION', 'code' => $code, 'message' => sanitize_text_field( $message ) );
	}

	/**
	 * Translate a classified RelationService failure into a processing outcome.
	 *
	 * This is the fix for BROS-OCT-REL-201: an Octopus authentication failure
	 * (expired/invalid dossier session, HTTP 401) must surface as AUTH_REQUIRED,
	 * a temporary technical error as RETRY_REQUIRED, and only a genuinely
	 * unexpected Octopus response as the relation-lookup ACTION_REQUIRED. In
	 * every case nothing has been written to Octopus at this point in the flow.
	 */
	private function relation_service_fault( $result, $unexpected_message ) {
		$fault = is_array( $result ) && isset( $result['fault'] ) ? (string) $result['fault'] : 'unexpected';

		switch ( $fault ) {
			case 'auth':
				// process() writes the definitive AUTH_REQUIRED message and clears
				// the stale dossier token; the message here is a safe fallback.
				return array(
					'ok'      => false,
					'outcome' => 'AUTH',
					'code'    => SupportCode::RUNTIME_AUTH_REQUIRED,
					'message' => sanitize_text_field( __( 'De tijdelijke Octopus-dossiersessie is verlopen of ongeldig. Verbind opnieuw en verwerk de order opnieuw.', 'bros-webshop-connector-for-octopus' ) ),
				);
			case 'retry':
				return array(
					'ok'      => false,
					'outcome' => 'RETRY',
					'code'    => SupportCode::RELATION_LOOKUP_RETRY,
					'message' => sanitize_text_field( __( 'De Octopus-relatie kon door een tijdelijke technische fout (netwerk of Octopus-serverfout) niet worden verwerkt. De request zelf is geldig; verwerk de order zo dadelijk opnieuw. Er is niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ) ),
				);
			case 'api':
				return array(
					'ok'      => false,
					'outcome' => 'ACTION',
					'code'    => SupportCode::RELATION_API_ERROR,
					'message' => sanitize_text_field( __( 'Octopus gaf een onverwachte API- of parameterfout terug bij de relatie. Dit is geen authenticatieprobleem. Er is niets naar Octopus geschreven; controleer de veilige technische details in de logging.', 'bros-webshop-connector-for-octopus' ) ),
				);
			default:
				return array(
					'ok'      => false,
					'outcome' => 'ACTION',
					'code'    => SupportCode::RELATION_LOOKUP_FAILED,
					'message' => sanitize_text_field( '' !== (string) $unexpected_message ? (string) $unexpected_message : __( 'De Octopus-relatie kon niet veilig worden bepaald. Er is niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ) ),
				);
		}
	}


	/**
	 * Try to reopen the already selected dossier with the still-valid account
	 * authentication token. No password is stored or reused here.
	 */
	private function restore_dossier_session( $dossier_id ) {
		$dossier_id = absint( $dossier_id );
		if ( $dossier_id <= 0 ) {
			return '';
		}

		$auth_token = $this->auth->access_token();
		if ( '' === $auth_token ) {
			return '';
		}

		$this->tokens->clear_dossier_token();
		$result = $this->connection->connect_dossier( $dossier_id, $auth_token, 1 );

		// Octopus recommends an automatic access-token refresh after HTTP 401.
		// For OAuth, rotate the refresh token and retry connectDossier once. Basic
		// test auth has no refresh token and therefore simply falls through.
		if ( empty( $result['ok'] ) && isset( $result['status'] ) && 401 === (int) $result['status'] && $this->auth->has_oauth_connection() ) {
			$auth_token = $this->auth->access_token( true );
			if ( '' !== $auth_token ) {
				$result = $this->connection->connect_dossier( $dossier_id, $auth_token, 1 );
			}
		}

		if ( empty( $result['ok'] ) || empty( $result['dossier_token'] ) ) {
			$this->logger->warning(
				'Automatic Octopus dossier-session restore failed.',
				array(
					'dossier_id' => $dossier_id,
					'status'     => isset( $result['status'] ) ? (int) $result['status'] : 0,
					'auth_mode'  => $this->auth->method(),
				)
			);
			return '';
		}

		if ( ! $this->tokens->put_dossier_token( $result['dossier_token'] ) ) {
			return '';
		}

		$now = time();
		$this->state->set_meta( 'octopus_dossier_session_started_at', $now );
		$this->state->set_meta( 'octopus_dossier_session_expires_at', $now + 600 );
		$this->state->set_meta( 'octopus_dossier_session_refreshed_at', current_time( 'mysql', true ) );
		$this->logger->info( 'Automatic Octopus dossier-session restore succeeded.', array( 'dossier_id' => $dossier_id ) );

		return (string) $result['dossier_token'];
	}

	/**
	 * Temporary dossier/configuration transitions are not accounting errors.
	 * Keep the order in a distinct waiting state and retry gently. A later
	 * recovery scan also picks the order up when the connector becomes ready
	 * after these bounded retries have stopped.
	 */
	private function schedule_configuration_retry( $order, $message ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return;
		}

		$report  = $this->gate->readiness_report();
		$reasons = array();
		foreach ( $report as $condition ) {
			if ( empty( $condition['ready'] ) && ! empty( $condition['reason'] ) ) {
				$reasons[] = sanitize_text_field( wp_strip_all_tags( (string) $condition['reason'] ) );
			}
		}
		if ( ! empty( $reasons ) ) {
			$message = sprintf(
				/* translators: 1: existing wait message, 2: missing readiness conditions. */
				__( '%1$s Ontbreekt: %2$s', 'bros-webshop-connector-for-octopus' ),
				sanitize_text_field( wp_strip_all_tags( (string) $message ) ),
				implode( ' ', $reasons )
			);
		}

		$already_scheduled = absint( $order->get_meta( '_bros_octopus_free_config_retry_scheduled_at', true ) );
		if ( $already_scheduled > time() + 2 ) {
			$this->status( $order, 'WAITING_CONFIGURATION', SupportCode::TEST_RUNTIME_BLOCKED, $message, false );
			return;
		}

		$attempt = absint( $order->get_meta( '_bros_octopus_free_config_retry_count', true ) ) + 1;
		$delays  = array( 30, 60, 120, 300, 600, 1800 );
		if ( $attempt <= count( $delays ) && function_exists( 'as_schedule_single_action' ) ) {
			$delay  = $delays[ $attempt - 1 ];
			$run_at = time() + $delay;
			$order->update_meta_data( '_bros_octopus_free_config_retry_count', $attempt );
			$order->update_meta_data( '_bros_octopus_free_config_retry_scheduled_at', $run_at );
			$order->save();
			as_schedule_single_action(
				$run_at,
				'bros_octopus_free_process_paid_order',
				array( absint( $order->get_id() ) ),
				'bros-octopus-free'
			);
		}

		$this->status(
			$order,
			'WAITING_CONFIGURATION',
			SupportCode::TEST_RUNTIME_BLOCKED,
			$attempt <= count( $delays )
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				? sprintf( __( '%1$s Automatische controle %2$d is ingepland.', 'bros-webshop-connector-for-octopus' ), wp_strip_all_tags( $message ), $attempt )
				: __( 'De betaalde order blijft veilig bewaard. Zodra de juiste Octopus-administratie opnieuw klaarstaat, pikt de automatische herstelcontrole deze order weer op.', 'bros-webshop-connector-for-octopus' ),
			1 === $attempt
		);
	}

	private function clear_configuration_retry_state( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'delete_meta_data' ) ) {
			return;
		}
		$order->delete_meta_data( '_bros_octopus_free_config_retry_count' );
		$order->delete_meta_data( '_bros_octopus_free_config_retry_scheduled_at' );
		$order->save();
	}



	/**
	 * Schedule duplicate-safe background retry with bounded back-off.
	 */
	private function schedule_processing_retry( $order, $code, $message, $reason, $delay_override = 0 ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			$this->status( $order, 'ACTION_REQUIRED', $code, $message );
			return;
		}

		$already_scheduled = absint( $order->get_meta( '_bros_octopus_free_retry_scheduled_at', true ) );
		if ( $already_scheduled > time() + 2 ) {
			return;
		}

		$attempt = absint( $order->get_meta( '_bros_octopus_free_retry_count', true ) ) + 1;
		$delays  = array( 60, 300, 900, 1800, 3600, 7200 );
		if ( $attempt > count( $delays ) ) {
			$this->status(
				$order,
				'ACTION_REQUIRED',
				$code,
				__( 'Automatisch opnieuw proberen heeft meerdere keren niet geholpen. Controleer Octopus en de connectorstatus voordat je handmatig opnieuw verwerkt.', 'bros-webshop-connector-for-octopus' )
			);
			return;
		}

		$delay   = $delay_override > 0 ? absint( $delay_override ) : $delays[ $attempt - 1 ];
		$run_at  = time() + max( 5, $delay );
		$order_id = absint( $order->get_id() );

		$order->update_meta_data( '_bros_octopus_free_retry_count', $attempt );
		$order->update_meta_data( '_bros_octopus_free_retry_reason', sanitize_key( (string) $reason ) );
		$order->update_meta_data( '_bros_octopus_free_retry_scheduled_at', $run_at );
		$order->save();

		as_schedule_single_action(
			$run_at,
			'bros_octopus_free_process_paid_order',
			array( $order_id ),
			'bros-octopus-free'
		);

		$this->status(
			$order,
			'RETRY_REQUIRED',
			$code,
			sprintf(
				/* translators: 1: message, 2: attempt number, 3: seconds until retry. */
				__( '%1$s Automatische poging %2$d is ingepland over ongeveer %3$d seconden.', 'bros-webshop-connector-for-octopus' ),
				wp_strip_all_tags( $message ),
				$attempt,
				max( 5, $delay )
			),
			1 === $attempt
		);
	}

	private function clear_processing_retry_state( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'delete_meta_data' ) ) {
			return;
		}
		$order->delete_meta_data( '_bros_octopus_free_retry_count' );
		$order->delete_meta_data( '_bros_octopus_free_retry_reason' );
		$order->delete_meta_data( '_bros_octopus_free_retry_scheduled_at' );
	}

	private function status( $order, $status, $code, $message, $add_note = true ) {
		$order->update_meta_data( '_bros_octopus_free_status', sanitize_key( $status ) );
		$order->update_meta_data( '_bros_octopus_free_support_code', sanitize_text_field( $code ) );
		$order->update_meta_data( '_bros_octopus_free_last_message', sanitize_text_field( wp_strip_all_tags( $message ) ) );
		$order->update_meta_data( '_bros_octopus_free_last_attempt_at', current_time( 'mysql', true ) );
		$order->save();
		if ( $add_note ) {
			$order->add_order_note( sprintf( 'B.R.O.S. Octopus [%1$s]: %2$s', $code, wp_strip_all_tags( $message ) ) );
		}
		$this->logger->warning( 'Controlled WooCommerce test order processing stopped.', array( 'order_id' => $order->get_id(), 'status' => $status, 'support_code' => $code ) );
	}
}
