<?php

namespace Bros\OctopusWooFree\Octopus\Invoice;

/**
 * Pure classification of one Octopus `/invoices/send/report/deliverystate`
 * value. Deliberately has no WordPress dependency so it can be unit tested
 * directly.
 *
 * Bucket source: Octopus support confirmation (2026-09) plus the project's
 * own architecture notes (02_PLUGIN_ARCHITECTURE.md §13). EXPORTED/PRINTED/
 * PUBLISHED are grouped with NONE as "not yet confirmed" rather than as a
 * failure: none of them is a documented terminal failure state, so treating
 * them as an immediate, unrecoverable error would stop polling before
 * Octopus has had a chance to reach a real terminal state. They are polled
 * with the same bounded backoff as NONE/PEPPOL_SENDING_IN_PROGRESS and never
 * reported to the end user as "delivered".
 */
final class DeliveryStateClassifier {
	const DELIVERED         = 'DELIVERED';
	const IN_PROGRESS       = 'IN_PROGRESS';
	const FAILED            = 'FAILED';
	const NOT_YET_CONFIRMED = 'NOT_YET_CONFIRMED';
	/** Undocumented/unrecognised value: do not guess. Stop for human review. */
	const UNKNOWN            = 'UNKNOWN';

	const DELIVERED_STATES          = array( 'PEPPOL_SEND_OK', 'EMAILED', 'PRINTED_AND_EMAILED' );
	const IN_PROGRESS_STATES        = array( 'PEPPOL_SENDING_IN_PROGRESS' );
	const FAILED_STATES             = array( 'PEPPOL_SEND_FAILED', 'ERROR' );
	const NOT_YET_CONFIRMED_STATES  = array( 'NONE', 'EXPORTED', 'PRINTED', 'PUBLISHED' );

	public static function classify( $delivery_state ) {
		$delivery_state = strtoupper( trim( (string) $delivery_state ) );

		if ( in_array( $delivery_state, self::DELIVERED_STATES, true ) ) {
			return self::DELIVERED;
		}
		if ( in_array( $delivery_state, self::IN_PROGRESS_STATES, true ) ) {
			return self::IN_PROGRESS;
		}
		if ( in_array( $delivery_state, self::FAILED_STATES, true ) ) {
			return self::FAILED;
		}
		if ( in_array( $delivery_state, self::NOT_YET_CONFIRMED_STATES, true ) ) {
			return self::NOT_YET_CONFIRMED;
		}

		return self::UNKNOWN;
	}
}
