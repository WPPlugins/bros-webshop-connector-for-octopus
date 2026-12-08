<?php

namespace Bros\OctopusWooFree\Domain\Invoice;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persistent queue for Octopus sell-invoice book-through batching.
 *
 * Octopus limits the /invoices/book operation. The connector therefore queues
 * already-created/read-back-verified invoices and credit notes and books a
 * journal range in one call instead of one API call per WooCommerce order.
 *
 * The queue stores only technical identifiers. No customer names, addresses,
 * e-mail addresses, tokens or passwords are persisted here.
 */
final class BookThroughQueue {
	const QUEUE_OPTION      = 'bros_octopus_free_bookthrough_queue_v1';
	const USAGE_OPTION      = 'bros_octopus_free_bookthrough_usage_v1';
	const LAST_BATCH_OPTION = 'bros_octopus_free_bookthrough_last_batch_v1';
	const BLOCKED_ROUTES_OPTION = 'bros_octopus_free_bookthrough_blocked_routes_v1';
	const BATCH_HOOK        = 'bros_octopus_free_run_bookthrough_batch';
	const BATCH_GROUP       = 'bros-octopus-free-bookthrough';
	const SCHEDULE_LOCK_PREFIX = 'bros_octopus_free_bookthrough_schedule_lock_';

	/**
	 * 1.0.50-test: separate, permanent read-only watch list for documents a
	 * human has confirmed as manually F12'd but that B.R.O.S. could only
	 * confirm as "found, exact match" (never as definitive proof - see
	 * PaidOrderProcessor::attempt_bookthrough_reconciliation()). This is
	 * deliberately NOT the write queue above: an entry here can never cause
	 * process_bookthrough_batch() to send a second POST /invoices/book for
	 * the same document. Only a periodic, read-only GET /buysellbookings
	 * re-check (PaidOrderProcessor::run_manual_unverified_followup()) ever
	 * touches these entries; nothing here ever triggers create() or
	 * book_through(). A confirmed entry never gets promoted to BOOKED /
	 * CREDIT_NOTE_BOOKED from here, no matter how many re-checks agree - only
	 * bookingStatusList[].success from a real book_through() response may do
	 * that.
	 */
	const MANUAL_UNVERIFIED_OPTION = 'bros_octopus_free_manual_unverified_v1';
	const MANUAL_UNVERIFIED_HOOK   = 'bros_octopus_free_run_manual_unverified_followup';
	const MANUAL_UNVERIFIED_GROUP  = 'bros-octopus-free-manual-unverified';
	// 1.0.0: restored to a daily cadence for the public release (was a
	// 5-minute test cadence). The actual per-document Octopus call still
	// only ever happens at the existing RECONCILIATION_COOLDOWN_SECONDS pace
	// below, regardless of this value.
	const MANUAL_UNVERIFIED_SWEEP_INTERVAL_SECONDS = 86400;
	// ~15 days at the RECONCILIATION_COOLDOWN_SECONDS pace (4x/day max) before
	// a still-unresolved entry is marked stalled and stops consuming Octopus
	// quota automatically. It is never deleted and never silently resolved -
	// see record_manual_unverified_result().
	const MANUAL_UNVERIFIED_MAX_ATTEMPTS = 60;

	/**
	 * Octopus documents 24 calls/day for Book through Invoices. B.R.O.S. keeps
	 * four calls in reserve for controlled recovery/manual intervention.
	 */
	const OCTOPUS_DAILY_LIMIT = 24;
	const BROS_DAILY_SOFT_CAP = 20;
	// 1.0.0: restored to 3600 (hourly) for the public release (was a 300s test cadence).
	const AUTO_DELAY_SECONDS  = 3600;
	const RECONCILE_DELAY_SECONDS = 300; // 5 minutes.

	/**
	 * Separate counter for GET /dossiers/{id}/buysellbookings, used only for
	 * UNCERTAIN book-through reconciliation (never polling, never routine
	 * readback). Octopus documents 10 calls/day for this endpoint; the exact
	 * server-side counting scope (dossier, token, Software ID, ...) is not
	 * officially documented (see OCTOPUS_SUPPORT_SOFTWARE_ID_OAUTH_EN_QUOTA_CONTEXT.md
	 * in 02_BROS_Mainframe/06_OCTOPUS_MARKT_EN_PRODUCTKANSEN), so this is a
	 * conservative LOCAL safety limit for this installation only, kept
	 * strictly separate from the book-through counter above so the two
	 * different official limits are never conflated.
	 */
	const RECONCILIATION_USAGE_OPTION      = 'bros_octopus_free_reconciliation_usage_v1';
	const RECONCILIATION_OCTOPUS_DAILY_LIMIT = 10;
	const RECONCILIATION_LOCAL_SOFT_CAP      = 6;

	/**
	 * At most one automatic reconciliation attempt per document within this
	 * window. Without this, the normal one-hour automatic batch retry would
	 * re-run GET /buysellbookings for the same still-unresolved incident every
	 * cycle, which could exhaust the endpoint's daily limit on a single stuck
	 * document.
	 */
	const RECONCILIATION_COOLDOWN_SECONDS = 21600; // 6 hours.

	public function enqueue_order( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return array_merge( array( 'queued' => false ), $this->schedule_result( false, false, 0, 'invalid_order' ) );
		}

		$entry = array(
			'type'        => 'order',
			'order_id'    => absint( $order->get_id() ),
			'refund_id'   => 0,
			'dossier_id'  => absint( $order->get_meta( '_bros_octopus_free_invoice_dossier_id', true ) ),
			'bookyear_id' => absint( $order->get_meta( '_bros_octopus_free_invoice_bookyear_id', true ) ),
			'journal'     => strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ) ) ),
			'document_nr' => absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) ),
			'enqueued_at' => current_time( 'mysql', true ),
		);

		if ( ! $this->valid_entry( $entry ) ) {
			return array_merge( array( 'queued' => false ), $this->schedule_result( false, false, 0, 'invalid_entry' ) );
		}

		$queue = $this->all();
		$key = $this->key( $entry );
		$queue[ $key ] = $entry;
		update_option( self::QUEUE_OPTION, $queue, false );
		$stored = $this->all();
		if ( ! isset( $stored[ $key ] ) || ! is_array( $stored[ $key ] ) || ! $this->valid_entry( $stored[ $key ] ) ) {
			return array_merge( array( 'queued' => false ), $this->schedule_result( false, false, 0, 'queue_write_failed' ) );
		}
		$schedule = $this->schedule_auto_batch( $entry );
		return array_merge( array( 'queued' => true ), $schedule );
	}

	public function enqueue_refund( $order, $refund ) {
		if (
			! is_object( $order )
			|| ! method_exists( $order, 'get_id' )
			|| ! is_object( $refund )
			|| ! method_exists( $refund, 'get_id' )
		) {
			return array_merge( array( 'queued' => false ), $this->schedule_result( false, false, 0, 'invalid_refund' ) );
		}

		$entry = array(
			'type'        => 'refund',
			'order_id'    => absint( $order->get_id() ),
			'refund_id'   => absint( $refund->get_id() ),
			'dossier_id'  => absint( $refund->get_meta( '_bros_octopus_free_credit_dossier_id', true ) ),
			'bookyear_id' => absint( $refund->get_meta( '_bros_octopus_free_credit_bookyear_id', true ) ),
			'journal'     => strtoupper( sanitize_text_field( (string) $refund->get_meta( '_bros_octopus_free_credit_journal', true ) ) ),
			'document_nr' => absint( $refund->get_meta( '_bros_octopus_free_credit_document_nr', true ) ),
			'enqueued_at' => current_time( 'mysql', true ),
		);

		if ( ! $this->valid_entry( $entry ) ) {
			return array_merge( array( 'queued' => false ), $this->schedule_result( false, false, 0, 'invalid_entry' ) );
		}

		$queue = $this->all();
		$key = $this->key( $entry );
		$queue[ $key ] = $entry;
		update_option( self::QUEUE_OPTION, $queue, false );
		$stored = $this->all();
		if ( ! isset( $stored[ $key ] ) || ! is_array( $stored[ $key ] ) || ! $this->valid_entry( $stored[ $key ] ) ) {
			return array_merge( array( 'queued' => false ), $this->schedule_result( false, false, 0, 'queue_write_failed' ) );
		}
		$schedule = $this->schedule_auto_batch( $entry );
		return array_merge( array( 'queued' => true ), $schedule );
	}

	public function all() {
		$value = get_option( self::QUEUE_OPTION, array() );
		return is_array( $value ) ? $value : array();
	}

	public function pending_for( $dossier_id, $bookyear_id, $journal ) {
		$dossier_id  = absint( $dossier_id );
		$bookyear_id = absint( $bookyear_id );
		$journal     = strtoupper( sanitize_text_field( (string) $journal ) );
		$rows        = array();

		foreach ( $this->all() as $key => $entry ) {
			if ( ! is_array( $entry ) || ! $this->valid_entry( $entry ) ) {
				continue;
			}
			if (
				absint( $entry['dossier_id'] ) === $dossier_id
				&& absint( $entry['bookyear_id'] ) === $bookyear_id
				&& strtoupper( (string) $entry['journal'] ) === $journal
			) {
				$entry['_queue_key'] = sanitize_text_field( (string) $key );
				$rows[] = $entry;
			}
		}

		usort(
			$rows,
			static function ( $a, $b ) {
				return absint( $a['document_nr'] ) <=> absint( $b['document_nr'] );
			}
		);
		return $rows;
	}


	/**
	 * Timestamp for the next real Action Scheduler batch of one route.
	 *
	 * An in-progress action has no future timestamp. Returning the current time
	 * keeps the UI truthful (the route is genuinely being processed) without
	 * inventing a timestamp from queue metadata.
	 */
	public function next_scheduled_timestamp( $dossier_id, $bookyear_id, $journal ) {
		$dossier_id  = absint( $dossier_id );
		$bookyear_id = absint( $bookyear_id );
		$journal     = strtoupper( sanitize_text_field( (string) $journal ) );
		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal ) {
			return 0;
		}

		$args = $this->route_args( $dossier_id, $bookyear_id, $journal );
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$next = as_next_scheduled_action( self::BATCH_HOOK, $args, self::BATCH_GROUP );
			if ( is_numeric( $next ) && (int) $next > 0 ) {
				return (int) $next;
			}
			if ( true === $next ) {
				return time();
			}
		}

		return 0;
	}

	/**
	 * Repair orphaned queue routes without creating parallel route actions.
	 *
	 * @return array<int,array<string,mixed>> One explicit scheduling result per route.
	 */
	public function reconcile() {
		$routes = array();
		foreach ( $this->all() as $entry ) {
			if ( ! is_array( $entry ) || ! $this->valid_entry( $entry ) ) {
				continue;
			}
			$args = $this->route_args( $entry['dossier_id'], $entry['bookyear_id'], $entry['journal'] );
			$routes[ $this->route_key( $args ) ] = $args;
		}

		$results = array();
		foreach ( $routes as $args ) {
			$results[] = array_merge(
				array(
					'dossier_id'  => $args[0],
					'bookyear_id' => $args[1],
					'journal'     => $args[2],
				),
				$this->ensure_route_scheduled( $args[0], $args[1], $args[2], self::RECONCILE_DELAY_SECONDS, false )
			);
		}

		return $results;
	}

	/**
	 * Schedule one successor after a batch callback has inspected its queue.
	 *
	 * The current Action Scheduler row is still in-progress while its callback
	 * runs. For this path only, an in-progress row is not a pending successor.
	 */
	public function schedule_follow_up( $dossier_id, $bookyear_id, $journal, $delay ) {
		return $this->ensure_route_scheduled( $dossier_id, $bookyear_id, $journal, $delay, true );
	}

	public function count_for( $dossier_id, $bookyear_id, $journal ) {
		return count( $this->pending_for( $dossier_id, $bookyear_id, $journal ) );
	}

	public function remove_keys( array $keys ) {
		$queue = $this->all();
		foreach ( $keys as $key ) {
			unset( $queue[ (string) $key ] );
		}
		update_option( self::QUEUE_OPTION, $queue, false );
	}

	public function remove_entry( array $entry ) {
		$this->remove_keys( array( $this->key( $entry ) ) );
	}

	/**
	 * Return the exact persisted order entry used by the recovery workflow.
	 */
	public function order_entry( $order_id ) {
		$key   = 'order:' . absint( $order_id );
		$queue = $this->all();
		if ( ! isset( $queue[ $key ] ) || ! is_array( $queue[ $key ] ) || ! $this->valid_entry( $queue[ $key ] ) ) {
			return array();
		}
		$entry = $queue[ $key ];
		if ( 'order' !== sanitize_key( (string) $entry['type'] ) || absint( $entry['order_id'] ) !== absint( $order_id ) ) {
			return array();
		}
		$entry['_queue_key'] = $key;
		return $entry;
	}

	/**
	 * Remove one exact order entry after the admin recovery route has acquired
	 * the journal lock. This method never touches WooCommerce or Octopus data.
	 */
	public function remove_order_for_recovery( $order_id, $dossier_id, $bookyear_id, $journal, $document_nr ) {
		$entry = $this->order_entry( $order_id );
		if (
			empty( $entry )
			|| absint( $entry['dossier_id'] ) !== absint( $dossier_id )
			|| absint( $entry['bookyear_id'] ) !== absint( $bookyear_id )
			|| strtoupper( sanitize_text_field( (string) $entry['journal'] ) ) !== strtoupper( sanitize_text_field( (string) $journal ) )
			|| absint( $entry['document_nr'] ) !== absint( $document_nr )
		) {
			return array( 'removed' => false, 'reason' => 'queue_entry_mismatch', 'entry' => array() );
		}

		$queue = $this->all();
		unset( $queue[ $entry['_queue_key'] ] );
		update_option( self::QUEUE_OPTION, $queue, false );
		if ( ! empty( $this->order_entry( $order_id ) ) ) {
			return array( 'removed' => false, 'reason' => 'queue_remove_failed', 'entry' => $entry );
		}

		return array( 'removed' => true, 'reason' => 'removed', 'entry' => $entry );
	}

	/**
	 * 1.0.49-test: refund-scoped mirror of order_entry(), for the credit-note
	 * manual bookthrough recovery route. Same lookup, keyed on the refund's
	 * own 'refund:{id}' queue key (see key()) instead of 'order:{id}'.
	 */
	public function refund_entry( $refund_id ) {
		$key   = 'refund:' . absint( $refund_id );
		$queue = $this->all();
		if ( ! isset( $queue[ $key ] ) || ! is_array( $queue[ $key ] ) || ! $this->valid_entry( $queue[ $key ] ) ) {
			return array();
		}
		$entry = $queue[ $key ];
		if ( 'refund' !== sanitize_key( (string) $entry['type'] ) || absint( $entry['refund_id'] ) !== absint( $refund_id ) ) {
			return array();
		}
		$entry['_queue_key'] = $key;
		return $entry;
	}

	/**
	 * 1.0.49-test: refund-scoped mirror of remove_order_for_recovery(), for
	 * the credit-note manual bookthrough recovery route. Same identity
	 * re-check before removal; never touches WooCommerce or Octopus data.
	 */
	public function remove_refund_for_recovery( $refund_id, $dossier_id, $bookyear_id, $journal, $document_nr ) {
		$entry = $this->refund_entry( $refund_id );
		if (
			empty( $entry )
			|| absint( $entry['dossier_id'] ) !== absint( $dossier_id )
			|| absint( $entry['bookyear_id'] ) !== absint( $bookyear_id )
			|| strtoupper( sanitize_text_field( (string) $entry['journal'] ) ) !== strtoupper( sanitize_text_field( (string) $journal ) )
			|| absint( $entry['document_nr'] ) !== absint( $document_nr )
		) {
			return array( 'removed' => false, 'reason' => 'queue_entry_mismatch', 'entry' => array() );
		}

		$queue = $this->all();
		unset( $queue[ $entry['_queue_key'] ] );
		update_option( self::QUEUE_OPTION, $queue, false );
		if ( ! empty( $this->refund_entry( $refund_id ) ) ) {
			return array( 'removed' => false, 'reason' => 'queue_remove_failed', 'entry' => $entry );
		}

		return array( 'removed' => true, 'reason' => 'removed', 'entry' => $entry );
	}

	/**
	 * Recovery runs outside the batch callback, so pending and in-progress
	 * actions both count as an already valid route action.
	 */
	public function schedule_recovery_route( $dossier_id, $bookyear_id, $journal ) {
		$dossier_id  = absint( $dossier_id );
		$bookyear_id = absint( $bookyear_id );
		$journal     = strtoupper( sanitize_text_field( (string) $journal ) );
		if ( $dossier_id <= 0 || $bookyear_id <= 0 || '' === $journal ) {
			return $this->schedule_result( false, false, 0, 'invalid_route' );
		}

		// 1.0.41-test: an explicit recovery must not inherit an older one-hour
		// test action. Re-time only this exact accounting route; queue contents
		// and document identities are untouched. Public V1.0.0 returns to 3600s.
		$args = $this->route_args( $dossier_id, $bookyear_id, $journal );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::BATCH_HOOK, $args, self::BATCH_GROUP );
		}
		return $this->ensure_route_scheduled( $dossier_id, $bookyear_id, $journal, self::RECONCILE_DELAY_SECONDS, false );
	}

	public function set_route_blocker( $dossier_id, $bookyear_id, $journal, array $blocker ) {
		$args = $this->route_args( $dossier_id, $bookyear_id, $journal );
		if ( $args[0] <= 0 || $args[1] <= 0 || '' === $args[2] ) {
			return false;
		}
		$all = get_option( self::BLOCKED_ROUTES_OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		$all[ $this->route_key( $args ) ] = array(
			'dossier_id'      => $args[0],
			'bookyear_id'     => $args[1],
			'journal'         => $args[2],
			'order_id'        => isset( $blocker['order_id'] ) ? absint( $blocker['order_id'] ) : 0,
			'refund_id'       => isset( $blocker['refund_id'] ) ? absint( $blocker['refund_id'] ) : 0,
			'document_nr'     => isset( $blocker['document_nr'] ) ? absint( $blocker['document_nr'] ) : 0,
			'support_code'    => isset( $blocker['support_code'] ) ? sanitize_text_field( (string) $blocker['support_code'] ) : '',
			'reason'          => isset( $blocker['reason'] ) ? substr( sanitize_text_field( (string) $blocker['reason'] ), 0, 500 ) : '',
			'last_attempt_at' => isset( $blocker['last_attempt_at'] ) ? sanitize_text_field( (string) $blocker['last_attempt_at'] ) : current_time( 'mysql', true ),
		);
		return update_option( self::BLOCKED_ROUTES_OPTION, $all, false );
	}

	public function route_blocker( $dossier_id, $bookyear_id, $journal ) {
		$args = $this->route_args( $dossier_id, $bookyear_id, $journal );
		$all  = get_option( self::BLOCKED_ROUTES_OPTION, array() );
		$all  = is_array( $all ) ? $all : array();
		$key  = $this->route_key( $args );
		if ( ! isset( $all[ $key ] ) || ! is_array( $all[ $key ] ) ) {
			return array();
		}
		$row = $all[ $key ];
		return array(
			'dossier_id'      => $args[0],
			'bookyear_id'     => $args[1],
			'journal'         => $args[2],
			'order_id'        => isset( $row['order_id'] ) ? absint( $row['order_id'] ) : 0,
			'refund_id'       => isset( $row['refund_id'] ) ? absint( $row['refund_id'] ) : 0,
			'document_nr'     => isset( $row['document_nr'] ) ? absint( $row['document_nr'] ) : 0,
			'support_code'    => isset( $row['support_code'] ) ? sanitize_text_field( (string) $row['support_code'] ) : '',
			'reason'          => isset( $row['reason'] ) ? sanitize_text_field( (string) $row['reason'] ) : '',
			'last_attempt_at' => isset( $row['last_attempt_at'] ) ? sanitize_text_field( (string) $row['last_attempt_at'] ) : '',
		);
	}

	public function clear_route_blocker( $dossier_id, $bookyear_id, $journal, $order_id = 0 ) {
		$args = $this->route_args( $dossier_id, $bookyear_id, $journal );
		$all  = get_option( self::BLOCKED_ROUTES_OPTION, array() );
		$all  = is_array( $all ) ? $all : array();
		$key  = $this->route_key( $args );
		if ( ! isset( $all[ $key ] ) || ! is_array( $all[ $key ] ) ) {
			return true;
		}
		if ( absint( $order_id ) > 0 && ( ! isset( $all[ $key ]['order_id'] ) || absint( $all[ $key ]['order_id'] ) !== absint( $order_id ) ) ) {
			return false;
		}
		unset( $all[ $key ] );
		update_option( self::BLOCKED_ROUTES_OPTION, $all, false );
		return true;
	}

	public function usage( $dossier_id ) {
		$dossier_id = absint( $dossier_id );
		$today      = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
		$all        = get_option( self::USAGE_OPTION, array() );
		$all        = is_array( $all ) ? $all : array();
		$key        = (string) $dossier_id;

		if (
			! isset( $all[ $key ] )
			|| ! is_array( $all[ $key ] )
			|| ! isset( $all[ $key ]['date'] )
			|| $today !== (string) $all[ $key ]['date']
		) {
			return array( 'date' => $today, 'count' => 0 );
		}

		return array(
			'date'  => $today,
			'count' => absint( $all[ $key ]['count'] ),
		);
	}

	/**
	 * Increment immediately before the rate-limited Octopus endpoint is called.
	 */
	public function increment_usage( $dossier_id ) {
		$dossier_id = absint( $dossier_id );
		$usage      = $this->usage( $dossier_id );
		$usage['count']++;
		$all = get_option( self::USAGE_OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		$all[ (string) $dossier_id ] = $usage;
		update_option( self::USAGE_OPTION, $all, false );
		return $usage;
	}

	public function can_call( $dossier_id ) {
		$usage = $this->usage( $dossier_id );
		return absint( $usage['count'] ) < self::BROS_DAILY_SOFT_CAP;
	}

	/**
	 * Same shape as usage()/increment_usage()/can_call() above, but for the
	 * separate GET /buysellbookings reconciliation endpoint. Deliberately not
	 * merged with the book-through counter: the two endpoints have different
	 * officially documented daily limits (10 vs 24).
	 */
	public function reconciliation_usage( $dossier_id ) {
		$dossier_id = absint( $dossier_id );
		$today      = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
		$all        = get_option( self::RECONCILIATION_USAGE_OPTION, array() );
		$all        = is_array( $all ) ? $all : array();
		$key        = (string) $dossier_id;

		if (
			! isset( $all[ $key ] )
			|| ! is_array( $all[ $key ] )
			|| ! isset( $all[ $key ]['date'] )
			|| $today !== (string) $all[ $key ]['date']
		) {
			return array( 'date' => $today, 'count' => 0 );
		}

		return array(
			'date'  => $today,
			'count' => absint( $all[ $key ]['count'] ),
		);
	}

	/**
	 * Increment immediately before each real GET /buysellbookings call
	 * (including the one-time 401 retry), regardless of its outcome.
	 */
	public function increment_reconciliation_usage( $dossier_id ) {
		$dossier_id = absint( $dossier_id );
		$usage      = $this->reconciliation_usage( $dossier_id );
		$usage['count']++;
		$all = get_option( self::RECONCILIATION_USAGE_OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		$all[ (string) $dossier_id ] = $usage;
		update_option( self::RECONCILIATION_USAGE_OPTION, $all, false );
		return $usage;
	}

	public function can_call_reconciliation( $dossier_id ) {
		$usage = $this->reconciliation_usage( $dossier_id );
		return absint( $usage['count'] ) < self::RECONCILIATION_LOCAL_SOFT_CAP;
	}

	/**
	 * 1.0.50-test: register a document for the permanent read-only
	 * manual-unverified watch list. Idempotent - a second registration for the
	 * same key (e.g. a double-submitted confirmation) never resets an
	 * already-running attempt count/history.
	 */
	public function register_manual_unverified( $type, $order_id, $refund_id, $dossier_id, $bookyear_id, $journal, $document_nr ) {
		$type = sanitize_key( (string) $type );
		if ( ! in_array( $type, array( 'order', 'refund' ), true ) ) {
			return false;
		}
		$key = $type . ':' . absint( 'refund' === $type ? $refund_id : $order_id );
		$all = $this->manual_unverified_all();
		if ( isset( $all[ $key ] ) && is_array( $all[ $key ] ) ) {
			return true;
		}
		$all[ $key ] = array(
			'type'            => $type,
			'order_id'        => absint( $order_id ),
			'refund_id'       => absint( $refund_id ),
			'dossier_id'      => absint( $dossier_id ),
			'bookyear_id'     => absint( $bookyear_id ),
			'journal'         => strtoupper( sanitize_text_field( (string) $journal ) ),
			'document_nr'     => absint( $document_nr ),
			'confirmed_at'    => current_time( 'mysql', true ),
			'attempts'        => 0,
			'last_checked_at' => '',
			'last_result'     => 'not_yet_rechecked',
			'stalled'         => false,
		);
		return update_option( self::MANUAL_UNVERIFIED_OPTION, $all, false );
	}

	public function manual_unverified_all() {
		$value = get_option( self::MANUAL_UNVERIFIED_OPTION, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Entries still eligible for an automatic follow-up check. A stalled entry
	 * (MANUAL_UNVERIFIED_MAX_ATTEMPTS reached) is excluded from the automatic
	 * sweep but is never removed, so its history remains auditable.
	 */
	public function manual_unverified_active() {
		$active = array();
		foreach ( $this->manual_unverified_all() as $key => $entry ) {
			if ( is_array( $entry ) && empty( $entry['stalled'] ) ) {
				$entry['_key'] = (string) $key;
				$active[]      = $entry;
			}
		}
		return $active;
	}

	public function manual_unverified_entry_for( $type, $id ) {
		$key = sanitize_key( (string) $type ) . ':' . absint( $id );
		$all = $this->manual_unverified_all();
		return isset( $all[ $key ] ) && is_array( $all[ $key ] ) ? $all[ $key ] : array();
	}

	/**
	 * Record the outcome of one read-only follow-up check. A repeated
	 * "confirmed" result is recorded for audit purposes only - it never
	 * changes what this entry is allowed to prove (see class docblock above).
	 */
	public function record_manual_unverified_result( $key, $confirmed_again, $reason ) {
		$all = $this->manual_unverified_all();
		if ( ! isset( $all[ $key ] ) || ! is_array( $all[ $key ] ) ) {
			return;
		}
		$all[ $key ]['attempts']        = absint( $all[ $key ]['attempts'] ) + 1;
		$all[ $key ]['last_checked_at'] = current_time( 'mysql', true );
		$all[ $key ]['last_result']     = $confirmed_again ? 'confirmed' : sanitize_key( (string) $reason );
		if ( absint( $all[ $key ]['attempts'] ) >= self::MANUAL_UNVERIFIED_MAX_ATTEMPTS ) {
			$all[ $key ]['stalled'] = true;
		}
		update_option( self::MANUAL_UNVERIFIED_OPTION, $all, false );
	}

	public function set_last_batch( $dossier_id, array $result ) {
		$all = get_option( self::LAST_BATCH_OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		$all[ (string) absint( $dossier_id ) ] = array(
			'at'              => current_time( 'mysql', true ),
			'status'          => isset( $result['status'] ) ? sanitize_key( (string) $result['status'] ) : '',
			'message'         => isset( $result['message'] ) ? substr( sanitize_text_field( (string) $result['message'] ), 0, 500 ) : '',
			'queued_before'   => isset( $result['queued_before'] ) ? absint( $result['queued_before'] ) : 0,
			'processed_count' => isset( $result['processed_count'] ) ? absint( $result['processed_count'] ) : 0,
			'journal'          => isset( $result['journal'] ) ? strtoupper( sanitize_text_field( (string) $result['journal'] ) ) : '',
			'to_document_nr'  => isset( $result['to_document_nr'] ) ? absint( $result['to_document_nr'] ) : 0,
			'api_called'      => ! empty( $result['api_called'] ),
			'blocking_order'  => isset( $result['blocking_order_id'] ) ? absint( $result['blocking_order_id'] ) : 0,
			'blocking_document' => isset( $result['blocking_document_nr'] ) ? absint( $result['blocking_document_nr'] ) : 0,
			'support_code'    => isset( $result['support_code'] ) ? sanitize_text_field( (string) $result['support_code'] ) : '',
		);
		update_option( self::LAST_BATCH_OPTION, $all, false );
	}

	public function last_batch( $dossier_id ) {
		$all = get_option( self::LAST_BATCH_OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		$row = isset( $all[ (string) absint( $dossier_id ) ] ) && is_array( $all[ (string) absint( $dossier_id ) ] )
			? $all[ (string) absint( $dossier_id ) ]
			: array();
		return $row;
	}

	private function key( array $entry ) {
		if ( 'refund' === sanitize_key( (string) $entry['type'] ) ) {
			return 'refund:' . absint( $entry['refund_id'] );
		}
		return 'order:' . absint( $entry['order_id'] );
	}

	private function valid_entry( array $entry ) {
		return in_array( isset( $entry['type'] ) ? sanitize_key( (string) $entry['type'] ) : '', array( 'order', 'refund' ), true )
			&& ! empty( $entry['order_id'] )
			&& ! empty( $entry['dossier_id'] )
			&& ! empty( $entry['bookyear_id'] )
			&& ! empty( $entry['journal'] )
			&& ! empty( $entry['document_nr'] );
	}

	private function schedule_auto_batch( array $entry ) {
		return $this->ensure_route_scheduled(
			$entry['dossier_id'],
			$entry['bookyear_id'],
			$entry['journal'],
			self::AUTO_DELAY_SECONDS,
			false
		);
	}

	/**
	 * Ensure the queue route has a real Action Scheduler action.
	 *
	 * @return array{scheduled:bool,existing:bool,action_id:int,reason:string}
	 */
	private function ensure_route_scheduled( $dossier_id, $bookyear_id, $journal, $delay, $pending_successor_only ) {
		$args = $this->route_args( $dossier_id, $bookyear_id, $journal );
		if ( $args[0] <= 0 || $args[1] <= 0 || '' === $args[2] ) {
			return $this->schedule_result( false, false, 0, 'invalid_route' );
		}
		if ( 0 === $this->count_for( $args[0], $args[1], $args[2] ) ) {
			return $this->schedule_result( false, false, 0, 'queue_empty' );
		}
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return $this->schedule_result( false, false, 0, 'action_scheduler_unavailable' );
		}

		$existing = $pending_successor_only
			? $this->has_pending_route_action( $args )
			: $this->has_route_action( $args );
		if ( $existing ) {
			return $this->schedule_result( true, true, 0, 'existing_action' );
		}

		$lock = $this->acquire_schedule_lock( $args );
		if ( '' === $lock ) {
			$existing = $pending_successor_only
				? $this->has_pending_route_action( $args )
				: $this->has_route_action( $args );
			return $this->schedule_result( $existing, $existing, 0, $existing ? 'existing_action' : 'schedule_lock_busy' );
		}

		try {
			// Re-check under the route lock to close concurrent check/schedule races.
			$existing = $pending_successor_only
				? $this->has_pending_route_action( $args )
				: $this->has_route_action( $args );
			if ( $existing ) {
				return $this->schedule_result( true, true, 0, 'existing_action' );
			}

			/*
			 * Normal/reconcile scheduling is unique at the Action Scheduler store.
			 * A successor scheduled from inside the running callback cannot be
			 * unique because that would match the current in-progress row. The route
			 * lock plus the pending-only re-check still permits exactly one successor.
			 */
			$action_id = as_schedule_single_action(
				time() + max( 60, absint( $delay ) ),
				self::BATCH_HOOK,
				$args,
				self::BATCH_GROUP,
				! $pending_successor_only
			);
			$action_id = is_numeric( $action_id ) ? absint( $action_id ) : 0;
			if ( $action_id > 0 ) {
				return $this->schedule_result( true, false, $action_id, 'scheduled' );
			}

			// A concurrent unique insert may have won between the check and insert.
			$existing = $pending_successor_only
				? $this->has_pending_route_action( $args )
				: $this->has_route_action( $args );
			return $this->schedule_result( $existing, $existing, 0, $existing ? 'existing_action' : 'schedule_failed' );
		} finally {
			$this->release_schedule_lock( $args, $lock );
		}
	}

	private function has_route_action( array $args ) {
		if ( function_exists( 'as_has_scheduled_action' ) ) {
			return (bool) as_has_scheduled_action( self::BATCH_HOOK, $args, self::BATCH_GROUP );
		}
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			return false !== as_next_scheduled_action( self::BATCH_HOOK, $args, self::BATCH_GROUP );
		}
		return false;
	}

	private function has_pending_route_action( array $args ) {
		if ( function_exists( 'as_get_scheduled_actions' ) ) {
			$status = class_exists( 'ActionScheduler_Store' ) ? \ActionScheduler_Store::STATUS_PENDING : 'pending';
			$ids = as_get_scheduled_actions(
				array(
					'hook'     => self::BATCH_HOOK,
					'args'     => $args,
					'group'    => self::BATCH_GROUP,
					'status'   => $status,
					'per_page' => 1,
				),
				'ids'
			);
			return is_array( $ids ) && ! empty( $ids );
		}

		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$next = as_next_scheduled_action( self::BATCH_HOOK, $args, self::BATCH_GROUP );
			return is_numeric( $next ) && (int) $next > 0;
		}
		return false;
	}

	private function route_args( $dossier_id, $bookyear_id, $journal ) {
		return array(
			absint( $dossier_id ),
			absint( $bookyear_id ),
			strtoupper( sanitize_text_field( (string) $journal ) ),
		);
	}

	private function route_key( array $args ) {
		return implode( '|', array( (string) $args[0], (string) $args[1], (string) $args[2] ) );
	}

	private function schedule_result( $scheduled, $existing, $action_id, $reason ) {
		return array(
			'scheduled' => (bool) $scheduled,
			'existing'  => (bool) $existing,
			'action_id' => absint( $action_id ),
			'reason'    => sanitize_key( (string) $reason ),
		);
	}

	/**
	 * v1.0.4 round 4: the stale takeover used to be delete_option() then
	 * add_option() - a second worker reading the same stale row could
	 * overwrite the first worker's freshly acquired lock, because
	 * delete_option() removes by NAME, not by value. Replaced with the same
	 * compare-and-swap pattern already proven and independently reviewed
	 * as safe for the delivery-retry lock in PaidOrderProcessor: a single
	 * atomic SQL UPDATE keyed on the exact value just read.
	 */
	private function acquire_schedule_lock( array $args ) {
		$name  = self::SCHEDULE_LOCK_PREFIX . md5( $this->route_key( $args ) );
		$token = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'bros-batch-', true );
		$data  = array( 'token' => $token, 'expires' => time() + 60 );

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
	 * Ownership-safe release: a conditional DELETE keyed on the exact value
	 * just read, so a late release can never remove a DIFFERENT worker's
	 * lock that legitimately took over in the meantime (the same race a
	 * plain delete_option()-after-compare would still allow).
	 */
	private function release_schedule_lock( array $args, $token ) {
		$name    = self::SCHEDULE_LOCK_PREFIX . md5( $this->route_key( $args ) );
		$current = get_option( $name, array() );
		if ( ! is_array( $current ) || ! isset( $current['token'] ) || ! hash_equals( (string) $current['token'], (string) $token ) ) {
			return;
		}

		$this->compare_and_delete_option( $name, $current );
	}

	/**
	 * See PaidOrderProcessor::compare_and_swap_option() for the full
	 * rationale. Kept as a local, private copy rather than a shared
	 * utility: extracting one would mean touching the already
	 * Codex-reviewed PaidOrderProcessor to remove its copy, re-opening
	 * approved code for no functional benefit this close to release.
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

		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $name, 'options' );
		}

		return true;
	}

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
}
