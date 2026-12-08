<?php

namespace Bros\OctopusWooFree\Domain\Delivery;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * FIFO guard for B.R.O.S.-managed local invoice PDF e-mails.
 *
 * It only considers invoices for which the connector explicitly marked local
 * PDF e-mail delivery as required. Older development invoices do not unexpectedly block the queue.
 *
 * An earlier candidate stops blocking once its own local delivery status is
 * either `SENT` (actually sent) or `MANUALLY_SKIPPED` (an administrator
 * explicitly, auditably closed it out without sending it - see
 * PaidOrderProcessor::skip_b2c_delivery()).
 *
 * v1.0.4 round 2: wc_get_orders(['meta_query' => ...]) is WooCommerce's own
 * order-query API, but WooCommerce does not document meta_query support as
 * equally reliable across BOTH storage models - it is the HPOS (custom
 * orders table) code path that is well-defined for it; legacy (post-based)
 * order storage is not guaranteed the same way. This guard therefore
 * explicitly detects the active storage model and queries each one through
 * its own native, well-understood API: wc_get_orders() for HPOS, and
 * WordPress's own get_posts()/WP_Query meta_query support (never direct
 * SQL) for legacy, hydrated back through wc_get_order() for object
 * validation. Both paths ask only "does at least one older blocker exist?"
 * - one row, ordered by document number ascending - never an unbounded or
 * arbitrarily capped scan.
 */
final class DeliverySequenceGuard {
	public function can_send( $order, $dossier_id, $bookyear_id, $journal_key, $document_nr ) {
		$order_id    = is_object( $order ) && method_exists( $order, 'get_id' ) ? absint( $order->get_id() ) : 0;
		$dossier_id  = absint( $dossier_id );
		$bookyear_id = absint( $bookyear_id );
		$journal_key = strtoupper( sanitize_text_field( (string) $journal_key ) );
		$document_nr = absint( $document_nr );

		$blocker = $this->hpos_enabled()
			? $this->find_blocker_hpos( $order_id, $dossier_id, $bookyear_id, $journal_key, $document_nr )
			: $this->find_blocker_legacy( $order_id, $dossier_id, $bookyear_id, $journal_key, $document_nr );

		if ( ! $blocker ) {
			return array( 'ok' => true );
		}

		$blocking_doc = absint( $blocker->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );

		return array(
			'ok'             => false,
			'blocking_order' => absint( $blocker->get_id() ),
			'blocking_doc'   => $blocking_doc,
			'message'        => sprintf(
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				__( 'Een eerdere factuur %1$s/%2$d (WooCommerce-order #%3$d) is nog niet voor e-mailverzending bevestigd. Deze factuur wacht zodat de verkoopfactuurvolgorde niet wordt ingehaald.', 'bros-webshop-connector-for-octopus' ),
				$journal_key,
				$blocking_doc,
				absint( $blocker->get_id() )
			),
		);
	}

	/**
	 * WooCommerce's own storage-detection API. Falls back to legacy (the
	 * safer assumption for meta_query reliability) when the modern
	 * OrderUtil class is unavailable, e.g. on a very old WooCommerce version.
	 */
	private function hpos_enabled() {
		if (
			class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' )
		) {
			return (bool) \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		}
		return false;
	}

	private function find_blocker_hpos( $order_id, $dossier_id, $bookyear_id, $journal_key, $document_nr ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return null;
		}

		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'return'     => 'objects',
				'exclude'    => array( $order_id ),
				'orderby'    => 'meta_value_num',
				'meta_key'   => '_bros_octopus_free_invoice_document_nr', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- required to order candidates by document number and stop at the very first one.
				'order'      => 'ASC',
				'meta_query' => $this->blocker_meta_query( $dossier_id, $bookyear_id, $journal_key, $document_nr ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- narrow, indexed, route-scoped lookup capped at one row; never a global scan.
			)
		);

		$candidate = ( is_array( $orders ) && ! empty( $orders ) ) ? reset( $orders ) : false;
		return $this->accept_candidate( $candidate, $order_id, $dossier_id, $bookyear_id, $journal_key, $document_nr );
	}

	/**
	 * Legacy (post-based) order storage: queried through WordPress's own
	 * get_posts()/WP_Query meta_query support - no direct SQL, no HPOS-only
	 * API - then hydrated through wc_get_order() for real WC_Order object
	 * validation, exactly as any other legacy-order code in this connector
	 * would.
	 */
	private function find_blocker_legacy( $order_id, $dossier_id, $bookyear_id, $journal_key, $document_nr ) {
		if ( ! function_exists( 'get_posts' ) || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}

		$ids = get_posts(
			array(
				'post_type'      => 'shop_order',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'post__not_in'   => array( $order_id ),
				'orderby'        => 'meta_value_num',
				'meta_key'       => '_bros_octopus_free_invoice_document_nr', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- required to order candidates by document number and stop at the very first one.
				'order'          => 'ASC',
				'meta_query'     => $this->blocker_meta_query( $dossier_id, $bookyear_id, $journal_key, $document_nr ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- narrow, indexed, route-scoped lookup capped at one row; never a global scan.
			)
		);

		if ( ! is_array( $ids ) || empty( $ids ) ) {
			return null;
		}

		$candidate = wc_get_order( absint( reset( $ids ) ) );
		return $this->accept_candidate( $candidate, $order_id, $dossier_id, $bookyear_id, $journal_key, $document_nr );
	}

	/**
	 * Shared filter shape for both storage models. A plain 'NOT IN'
	 * meta_query clause on the status key would silently EXCLUDE rows that
	 * never received that meta key at all (pre-RC3 invoices) - WordPress
	 * only matches 'NOT IN' against rows that actually have the key. Those
	 * missing-status rows must still count as blocking, so the status check
	 * is a NOT EXISTS / NOT IN OR-group instead of a single clause.
	 */
	private function blocker_meta_query( $dossier_id, $bookyear_id, $journal_key, $document_nr ) {
		return array(
			'relation' => 'AND',
			array(
				'key'     => '_bros_octopus_free_b2c_delivery_required',
				'value'   => 'yes',
				'compare' => '=',
			),
			array(
				'key'     => '_bros_octopus_free_invoice_dossier_id',
				'value'   => $dossier_id,
				'compare' => '=',
				'type'    => 'NUMERIC',
			),
			array(
				'key'     => '_bros_octopus_free_invoice_bookyear_id',
				'value'   => $bookyear_id,
				'compare' => '=',
				'type'    => 'NUMERIC',
			),
			array(
				'key'     => '_bros_octopus_free_invoice_journal',
				'value'   => $journal_key,
				'compare' => '=',
			),
			array(
				'key'     => '_bros_octopus_free_invoice_document_nr',
				'value'   => $document_nr,
				'compare' => '<',
				'type'    => 'NUMERIC',
			),
			array(
				'relation' => 'OR',
				array(
					'key'     => '_bros_octopus_free_b2c_email_status',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => '_bros_octopus_free_b2c_email_status',
					'value'   => array( 'SENT', 'MANUALLY_SKIPPED' ),
					'compare' => 'NOT IN',
				),
			),
		);
	}

	/**
	 * Final, cheap (single-row) PHP-side re-validation of the one candidate
	 * the targeted query returned. Defense-in-depth only - it re-checks
	 * exactly the same filter the query already applied, never a second or
	 * wider scan - so it costs nothing beyond the one row already fetched,
	 * while still catching a query returning the current order itself, or
	 * (on a non-default, case-sensitive database collation) a journal-case
	 * mismatch.
	 */
	private function accept_candidate( $candidate, $order_id, $dossier_id, $bookyear_id, $journal_key, $document_nr ) {
		if ( ! is_object( $candidate ) || ! method_exists( $candidate, 'get_id' ) || ! method_exists( $candidate, 'get_meta' ) ) {
			return null;
		}
		if ( absint( $candidate->get_id() ) === absint( $order_id ) ) {
			return null;
		}
		if ( 'yes' !== (string) $candidate->get_meta( '_bros_octopus_free_b2c_delivery_required', true ) ) {
			return null;
		}
		if ( absint( $candidate->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) ) !== $dossier_id ) {
			return null;
		}
		if ( absint( $candidate->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) ) !== $bookyear_id ) {
			return null;
		}
		if ( strtoupper( (string) $candidate->get_meta( '_bros_octopus_free_invoice_journal', true ) ) !== $journal_key ) {
			return null;
		}

		$candidate_doc = absint( $candidate->get_meta( '_bros_octopus_free_invoice_document_nr', true ) );
		if ( $candidate_doc <= 0 || $candidate_doc >= $document_nr ) {
			return null;
		}

		$status = strtoupper( (string) $candidate->get_meta( '_bros_octopus_free_b2c_email_status', true ) );
		if ( in_array( $status, array( 'SENT', 'MANUALLY_SKIPPED' ), true ) ) {
			return null;
		}

		return $candidate;
	}
}
