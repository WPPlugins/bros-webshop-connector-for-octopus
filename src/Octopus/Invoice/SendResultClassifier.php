<?php

namespace Bros\OctopusWooFree\Octopus\Invoice;

/**
 * Pure classification of one Octopus `/invoices/send` sendInvoiceStatusList
 * entry. Deliberately has no WordPress dependency so it can be unit tested
 * directly.
 *
 * Octopus support confirmed (2026-09) that `sendMethod` - not the per-line
 * `success` boolean - is the correct signal for "was this send request
 * accepted": a MAIL result is a valid Peppol-first fallback, not a failure,
 * even when `success` is false. The exact meaning of `success` in that
 * fallback case is not documented locally, so it is intentionally not used
 * to decide acceptance here; it is only carried through for diagnostics.
 */
final class SendResultClassifier {
	/** Octopus accepted the send request via Peppol or the e-mail fallback. */
	const ACCEPTED = 'ACCEPTED';

	/** Octopus explicitly did not send the document (registered but invalid UBL, no valid e-mail, ...). Definitive. */
	const NOT_SENT = 'NOT_SENT';

	/** An undocumented/unrecognised sendMethod value. Never guess; treat as uncertain and poll delivery state. */
	const UNCERTAIN = 'UNCERTAIN';

	const KNOWN_ACCEPTED_METHODS = array( 'MAIL', 'PEPPOL' );

	public static function classify( $send_method ) {
		$send_method = strtoupper( trim( (string) $send_method ) );

		if ( in_array( $send_method, self::KNOWN_ACCEPTED_METHODS, true ) ) {
			return self::ACCEPTED;
		}

		if ( 'NOT_SENT' === $send_method ) {
			return self::NOT_SENT;
		}

		return self::UNCERTAIN;
	}
}
