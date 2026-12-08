<?php

namespace Bros\OctopusWooFree\Octopus\Invoice;

use Bros\OctopusWooFree\Domain\Runtime\TestDossierPolicy;
use Bros\OctopusWooFree\Octopus\Http\Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class InvoiceService {
	/** @var Transport */
	private $transport;

	public function __construct( Transport $transport ) {
		$this->transport = $transport;
	}

	public function get( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token ) {
		$path = add_query_arg(
			array(
				'bookyearId'   => absint( $bookyear_id ),
				'journalKey'   => sanitize_text_field( (string) $journal_key ),
				'documentSeqNr'=> absint( $document_nr ),
			),
			'/dossiers/' . absint( $dossier_id ) . '/invoices'
		);

		$result = $this->transport->get(
			$path,
			array(
				'Accept'       => 'application/json',
				'dossierToken' => (string) $dossier_token,
			)
		);

		if ( 404 === (int) $result['status'] ) {
			return array( 'ok' => true, 'found' => false, 'status' => 404, 'invoice' => null );
		}

		if ( empty( $result['ok'] ) || ! is_array( $result['data'] ) ) {
			return array(
				'ok'      => false,
				'found'   => false,
				'status'  => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'message' => Transport::safe_error_message( $result ),
			);
		}

		return array( 'ok' => true, 'found' => true, 'status' => (int) $result['status'], 'invoice' => $result['data'] );
	}

	/**
	 * Read-only reconciliation check: ask Octopus whether an accounting
	 * Buy/Sell Booking already exists for one exact document. This is a GET
	 * only - it never creates, books, sends, or otherwise writes anything.
	 * Official Octopus documentation: 200 = "Booking returned", 404 =
	 * "Booking not found", no documented 403 for this endpoint, and a daily
	 * limit of 10 calls (server-side counting scope not documented; callers
	 * must apply their own local safety limit, see BookThroughQueue).
	 */
	public function get_buy_sell_booking( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token ) {
		$path = add_query_arg(
			array(
				'bookyearId'    => absint( $bookyear_id ),
				'journalKey'    => sanitize_text_field( (string) $journal_key ),
				'documentSeqNr' => absint( $document_nr ),
			),
			'/dossiers/' . absint( $dossier_id ) . '/buysellbookings'
		);

		$result = $this->transport->get(
			$path,
			array(
				'Accept'       => 'application/json',
				'dossierToken' => (string) $dossier_token,
			)
		);

		$status = isset( $result['status'] ) ? (int) $result['status'] : 0;

		if ( 404 === $status ) {
			return array( 'ok' => true, 'found' => false, 'status' => 404 );
		}

		if ( 401 === $status ) {
			return array( 'ok' => false, 'found' => false, 'status' => 401, 'message' => Transport::safe_error_message( $result ) );
		}

		if ( empty( $result['ok'] ) || 200 !== $status || ! is_array( $result['data'] ) ) {
			return array(
				'ok'        => false,
				'found'     => false,
				'status'    => $status,
				'message'   => Transport::safe_error_message( $result ),
				'uncertain' => ! empty( $result['wp_error'] ) || 0 === $status || $status >= 500,
			);
		}

		$booking          = $result['data'];
		$booking_journal  = isset( $booking['journalKey'] ) ? strtoupper( sanitize_text_field( (string) $booking['journalKey'] ) ) : '';
		$booking_doc      = isset( $booking['documentSequenceNr'] ) ? absint( $booking['documentSequenceNr'] ) : 0;
		$booking_bookyear = isset( $booking['bookyearKey']['id'] ) ? absint( $booking['bookyearKey']['id'] ) : 0;

		// Document identity (journal + document number) is the decisive match.
		// bookyearKey is checked too when present, but never overrides the
		// document identity, per the reconciliation design's "amount/extra
		// fields are a plausibility check, never a replacement" rule.
		$exact_match = ( $booking_journal === strtoupper( sanitize_text_field( (string) $journal_key ) ) )
			&& ( $booking_doc === absint( $document_nr ) )
			&& ( 0 === $booking_bookyear || $booking_bookyear === absint( $bookyear_id ) );

		return array(
			'ok'          => true,
			'found'       => true,
			'status'      => 200,
			'exact_match' => $exact_match,
			'amount'      => isset( $booking['amount'] ) ? (float) $booking['amount'] : null,
			'booking'     => $booking,
		);
	}

	public function create( $dossier_id, array $payload, $dossier_token ) {
		// Defense in depth: invoices may be created only in the exact dossier
		// explicitly armed by the controlled runtime policy.
		if ( ! TestDossierPolicy::is_allowed( $dossier_id ) ) {
			return array(
				'ok'        => false,
				'status'    => 0,
				'message'   => __( 'Deze build blokkeert invoice-writes buiten de expliciet geactiveerde administratie.', 'bros-webshop-connector-for-octopus' ),
				'uncertain' => false,
			);
		}
		$result = $this->transport->post_json(
			'/dossiers/' . absint( $dossier_id ) . '/invoices',
			array(
				'Accept'       => 'application/json',
				'dossierToken' => (string) $dossier_token,
			),
			$payload
		);

		$error = Transport::safe_error_info( $result );

		return array(
			'ok'         => ! empty( $result['ok'] ) && 201 === (int) $result['status'],
			'status'     => isset( $result['status'] ) ? (int) $result['status'] : 0,
			'message'    => isset( $error['message'] ) ? (string) $error['message'] : '',
			'error_code' => isset( $error['code'] ) ? (string) $error['code'] : '',
			// 1.0.44-test: a confirmed 5xx from an accounting-write endpoint is
			// inherently ambiguous (the write may have landed despite the error
			// response), so it must be treated the same as a transport failure,
			// consistent with get_buy_sell_booking()/add_booking_attachment()/
			// send_invoice() below.
			'uncertain'  => ! empty( $result['wp_error'] ) || 0 === (int) $result['status'] || (int) $result['status'] >= 500,
		);
	}

	public function book_through( $dossier_id, $bookyear_id, $journal_key, $to_document_nr, $dossier_token, $attach_ubl = false ) {
		// Defense in depth: the sequential Octopus book-through endpoint is
		// permitted only for the explicitly armed dossier.
		if ( ! TestDossierPolicy::is_allowed( $dossier_id ) ) {
			return array(
				'ok'        => false,
				'status'    => 0,
				'message'   => __( 'Deze build blokkeert doorboeken buiten de expliciet geactiveerde administratie.', 'bros-webshop-connector-for-octopus' ),
				'uncertain' => false,
			);
		}

		$path = add_query_arg(
			array(
				'bookyearId'      => absint( $bookyear_id ),
				'journalKey'      => sanitize_text_field( (string) $journal_key ),
				'toDocumentSeqNr' => absint( $to_document_nr ),
				'attachUbl'       => $attach_ubl ? 'true' : 'false',
			),
			'/dossiers/' . absint( $dossier_id ) . '/invoices/book'
		);

		$result = $this->transport->post(
			$path,
			array(
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
				'dossierToken' => (string) $dossier_token,
			),
			90
		);

		$status = isset( $result['status'] ) ? (int) $result['status'] : 0;
		if ( 403 === $status ) {
			$error = Transport::safe_error_info( $result );
			return array(
				'ok'             => false,
				'status'         => 403,
				'message'        => isset( $error['message'] ) ? (string) $error['message'] : '',
				'error_code'     => isset( $error['code'] ) ? (string) $error['code'] : '',
				'technical_info' => isset( $error['technical_info'] ) ? (string) $error['technical_info'] : '',
				'right_missing'  => true,
				'forbidden'      => true,
				'uncertain'      => false,
			);
		}

		if ( empty( $result['ok'] ) || 200 !== $status || ! is_array( $result['data'] ) ) {
			// Diagnostic fix (BROS-OCT-INV-210 investigation, order #127 / V3/30):
			// book_through() used to discard the Octopus error code and
			// TechnicalInfo, leaving only the generic ErrorMessage ("An invalid
			// parameter has been used") with no way to see which parameter. This
			// mirrors what create()/add_booking_attachment() already capture.
			$error = Transport::safe_error_info( $result );
			return array(
				'ok'             => false,
				'status'         => $status,
				'message'        => isset( $error['message'] ) ? (string) $error['message'] : '',
				'error_code'     => isset( $error['code'] ) ? (string) $error['code'] : '',
				'technical_info' => isset( $error['technical_info'] ) ? (string) $error['technical_info'] : '',
				// 1.0.44-test: align with create()'s 5xx-is-ambiguous rule (see
				// there for rationale) instead of treating a confirmed 5xx as a
				// plain, non-ambiguous failure.
				'uncertain'      => ! empty( $result['wp_error'] ) || 0 === $status || $status >= 500,
			);
		}

		$data        = $result['data'];
		$status_list = isset( $data['bookingStatusList'] ) && is_array( $data['bookingStatusList'] ) ? $data['bookingStatusList'] : array();
		$target      = null;
		foreach ( $status_list as $item ) {
			if ( ! is_array( $item ) || empty( $item['documentKey'] ) || ! is_array( $item['documentKey'] ) ) {
				continue;
			}
			$key = $item['documentKey'];
			$item_doc = isset( $key['documentSequenceNr'] ) ? absint( $key['documentSequenceNr'] ) : 0;
			$item_journal = isset( $key['journal'] ) ? strtoupper( sanitize_text_field( (string) $key['journal'] ) ) : '';
			if ( $item_doc === absint( $to_document_nr ) && $item_journal === strtoupper( sanitize_text_field( (string) $journal_key ) ) ) {
				$target = $item;
				break;
			}
		}

		if ( ! is_array( $target ) ) {
			return array(
				'ok'              => false,
				'status'          => 200,
				'message'         => __( 'Octopus verwerkte de doorboek-call, maar gaf geen statusregel terug voor de doel-factuur.', 'bros-webshop-connector-for-octopus' ),
				'uncertain'       => true,
				'overall_success' => ! empty( $data['success'] ),
				'processed_count' => count( $status_list ),
				'status_list'     => $status_list,
			);
		}

		$target_success = ! empty( $target['success'] );
		return array(
			'ok'              => $target_success,
			'status'          => 200,
			'message'         => isset( $target['comment'] ) ? sanitize_text_field( (string) $target['comment'] ) : '',
			'uncertain'       => false,
			'overall_success' => ! empty( $data['success'] ),
			'target_success'  => $target_success,
			'target_status'   => isset( $target['statusCode'] ) ? (int) $target['statusCode'] : 0,
			'processed_count' => count( $status_list ),
			'status_list'     => $status_list,
		);
	}


	/**
	 * Attach the official invoice PDF to the already-created accounting booking
	 * in Octopus DMS. The current Octopus REST Swagger deliberately spells the
	 * endpoint and one header as "attachements" / "documentSequennceNr"; keep
	 * those exact API names until Octopus changes its contract.
	 */
	public function add_booking_attachment( $dossier_id, $bookyear_id, $journal_key, $document_nr, $filename, $pdf_binary, $dossier_token ) {
		if ( ! TestDossierPolicy::is_allowed( $dossier_id ) ) {
			return array(
				'ok'        => false,
				'status'    => 0,
				'message'   => __( 'Deze build blokkeert DMS-writes buiten de expliciet geactiveerde administratie.', 'bros-webshop-connector-for-octopus' ),
				'uncertain' => false,
			);
		}

		$journal_key = strtoupper( sanitize_text_field( (string) $journal_key ) );
		$filename    = sanitize_file_name( (string) $filename );
		$pdf_binary  = (string) $pdf_binary;
		if ( absint( $bookyear_id ) <= 0 || '' === $journal_key || absint( $document_nr ) <= 0 || '' === $filename || '' === $pdf_binary || 0 !== strncmp( $pdf_binary, '%PDF-', 5 ) ) {
			return array(
				'ok'        => false,
				'status'    => 0,
				'message'   => __( 'De lokale PDF of de Octopus-boekingssleutel is ongeldig; er is niets naar DMS geschreven.', 'bros-webshop-connector-for-octopus' ),
				'uncertain' => false,
			);
		}

		$result = $this->transport->post_json(
			'/dossiers/' . absint( $dossier_id ) . '/bookyears/' . absint( $bookyear_id ) . '/bookings/attachements',
			array(
				'Accept'              => 'application/json',
				'dossierToken'        => (string) $dossier_token,
				'journalKey'          => $journal_key,
				'documentSequennceNr' => absint( $document_nr ),
			),
			array(
				'fileName' => $filename,
				'fileData' => base64_encode( $pdf_binary ),
			)
		);

		$status = isset( $result['status'] ) ? (int) $result['status'] : 0;
		$error  = Transport::safe_error_info( $result );
		return array(
			'ok'         => ! empty( $result['ok'] ) && 204 === $status,
			'status'     => $status,
			'message'    => isset( $error['message'] ) ? (string) $error['message'] : '',
			'error_code' => isset( $error['code'] ) ? (string) $error['code'] : '',
			'uncertain'  => ! empty( $result['wp_error'] ) || 0 === $status || $status >= 500,
		);
	}


	/**
	 * Ask Octopus to generate/send one existing sell invoice. Octopus chooses
	 * Peppol when possible unless forceUseEmail is explicitly true.
	 */
	public function send_invoice( $dossier_id, $bookyear_id, $journal_key, $document_nr, $from_mail, $dossier_token, $force_email = false ) {
		if ( ! TestDossierPolicy::is_allowed( $dossier_id ) ) {
			return array( 'ok' => false, 'status' => 0, 'message' => __( 'Deze build blokkeert factuurverzending buiten de expliciet geactiveerde administratie.', 'bros-webshop-connector-for-octopus' ), 'uncertain' => false );
		}

		$payload = array(
			'bookyearKey'          => array( 'id' => absint( $bookyear_id ) ),
			'journal'              => strtoupper( sanitize_text_field( (string) $journal_key ) ),
			'documentSequenceNr'   => absint( $document_nr ),
			'toDocumentSequenceNr' => absint( $document_nr ),
			'fromMailAddress'      => sanitize_email( (string) $from_mail ),
			'forceUseEmail'        => (bool) $force_email,
		);

		// Octopus renders the PDF/UBL server-side as part of this call, which the
		// official documentation describes as time-consuming; the transport's
		// default 20s timeout is too tight for that and would turn a normal, slow
		// Octopus response into a spurious "uncertain" outcome.
		$result = $this->transport->post_json(
			'/dossiers/' . absint( $dossier_id ) . '/invoices/send',
			array( 'Accept' => 'application/json', 'dossierToken' => (string) $dossier_token ),
			$payload,
			60
		);
		$status = isset( $result['status'] ) ? (int) $result['status'] : 0;
		if ( empty( $result['ok'] ) || 200 !== $status || ! is_array( $result['data'] ) ) {
			return array(
				'ok'        => false,
				'status'    => $status,
				'message'   => Transport::safe_error_message( $result ),
				'uncertain' => ! empty( $result['wp_error'] ) || 0 === $status || $status >= 500,
			);
		}

		$data = $result['data'];
		$list = isset( $data['sendInvoiceStatusList'] ) && is_array( $data['sendInvoiceStatusList'] ) ? $data['sendInvoiceStatusList'] : array();
		$target = null;
		foreach ( $list as $item ) {
			if ( ! is_array( $item ) || empty( $item['documentKey'] ) || ! is_array( $item['documentKey'] ) ) { continue; }
			$key = $item['documentKey'];
			$item_doc = isset( $key['documentSequenceNr'] ) ? absint( $key['documentSequenceNr'] ) : 0;
			$item_journal = isset( $key['journal'] ) ? strtoupper( sanitize_text_field( (string) $key['journal'] ) ) : '';
			if ( $item_doc === absint( $document_nr ) && $item_journal === strtoupper( sanitize_text_field( (string) $journal_key ) ) ) { $target = $item; break; }
		}
		if ( ! is_array( $target ) ) {
			return array( 'ok' => false, 'status' => 200, 'message' => __( 'Octopus verwerkte de verzendopdracht, maar gaf geen statusregel terug voor de doel-factuur.', 'bros-webshop-connector-for-octopus' ), 'uncertain' => true, 'status_list' => $list );
		}

		$success     = ! empty( $target['success'] );
		$send_method = isset( $target['sendMethod'] ) ? strtoupper( sanitize_text_field( (string) $target['sendMethod'] ) ) : 'NOT_SENT';
		$comment     = isset( $target['comment'] ) ? sanitize_text_field( (string) $target['comment'] ) : '';
		$status_code = isset( $target['statusCode'] ) ? (int) $target['statusCode'] : 0;

		// The decision below is based on sendMethod, not the raw success flag:
		// Octopus support confirmed a MAIL result is a valid Peppol-first
		// fallback (not a failure) even when success=false. success/statusCode/
		// comment are still returned for diagnostics/logging.
		switch ( SendResultClassifier::classify( $send_method ) ) {
			case SendResultClassifier::ACCEPTED:
				$ok        = true;
				$uncertain = false;
				break;
			case SendResultClassifier::NOT_SENT:
				$ok        = false;
				$uncertain = false;
				break;
			default: // SendResultClassifier::UNCERTAIN - undocumented sendMethod value.
				$ok        = false;
				$uncertain = true;
				break;
		}

		return array(
			'ok'          => $ok,
			'status'      => 200,
			'uncertain'   => $uncertain,
			'send_method' => $send_method,
			'success_flag'=> $success,
			'message'     => $comment,
			'status_code' => $status_code,
			'status_list' => $list,
		);
	}

	/** Query the final/asynchronous Octopus delivery state for one invoice. */
	public function delivery_state( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token ) {
		$payload = array(
			'bookyearKey'          => array( 'id' => absint( $bookyear_id ) ),
			'journal'              => strtoupper( sanitize_text_field( (string) $journal_key ) ),
			'documentSequenceNr'   => absint( $document_nr ),
			'toDocumentSequenceNr' => absint( $document_nr ),
		);
		$result = $this->transport->post_json(
			'/dossiers/' . absint( $dossier_id ) . '/invoices/send/report/deliverystate',
			array( 'Accept' => 'application/json', 'dossierToken' => (string) $dossier_token ),
			$payload
		);
		$status = isset( $result['status'] ) ? (int) $result['status'] : 0;
		if ( empty( $result['ok'] ) || 200 !== $status || ! is_array( $result['data'] ) ) {
			// 1.0.44-test: align with create()'s 5xx-is-ambiguous rule (see
			// there for rationale) instead of treating a confirmed 5xx as a
			// plain, non-ambiguous failure.
			return array( 'ok' => false, 'status' => $status, 'message' => Transport::safe_error_message( $result ), 'uncertain' => ! empty( $result['wp_error'] ) || 0 === $status || $status >= 500 );
		}

		$target = null;
		foreach ( $result['data'] as $item ) {
			if ( ! is_array( $item ) || empty( $item['documentKey'] ) || ! is_array( $item['documentKey'] ) ) { continue; }
			$key = $item['documentKey'];
			$item_doc = isset( $key['documentSequenceNr'] ) ? absint( $key['documentSequenceNr'] ) : 0;
			$item_journal = isset( $key['journal'] ) ? strtoupper( sanitize_text_field( (string) $key['journal'] ) ) : '';
			if ( $item_doc === absint( $document_nr ) && $item_journal === strtoupper( sanitize_text_field( (string) $journal_key ) ) ) { $target = $item; break; }
		}
		if ( ! is_array( $target ) ) {
			return array( 'ok' => false, 'status' => 200, 'message' => __( 'Octopus gaf geen leveringsstatus terug voor deze factuur.', 'bros-webshop-connector-for-octopus' ), 'uncertain' => true );
		}
		return array(
			'ok'            => true,
			'status'        => 200,
			'uncertain'     => false,
			'delivery_state'=> isset( $target['deliveryState'] ) ? strtoupper( sanitize_text_field( (string) $target['deliveryState'] ) ) : 'NONE',
			'message'       => isset( $target['comment'] ) ? sanitize_text_field( (string) $target['comment'] ) : '',
			'delivery_at'   => isset( $target['deliveryDateTime'] ) ? sanitize_text_field( (string) $target['deliveryDateTime'] ) : '',
		);
	}

	public function generate_pdf( $dossier_id, $bookyear_id, $journal_key, $document_nr, $dossier_token ) {
		$path = add_query_arg(
			array(
				'bookyearId'        => absint( $bookyear_id ),
				'journalKey'        => sanitize_text_field( (string) $journal_key ),
				'documentSeqNr'     => absint( $document_nr ),
				'returnInvoice'     => 'true',
				'publishPdfDocument'=> 'false',
				'publishEInvoice'   => 'false',
				'returnPdfDocument' => 'true',
				'returnEInvoiceXml' => 'false',
			),
			'/dossiers/' . absint( $dossier_id ) . '/invoices/generate'
		);

		$result = $this->transport->post(
			$path,
			array(
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
				'dossierToken' => (string) $dossier_token,
			),
			40
		);

		if ( empty( $result['ok'] ) ) {
			return array(
				'ok'      => false,
				'status'  => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'message' => Transport::safe_error_message( $result ),
			);
		}

		$found_path = '';
		$pdf        = $this->extract_pdf( $result['data'], $found_path );
		if ( '' === $pdf && is_string( $result['body'] ) && 0 === strncmp( $result['body'], '%PDF-', 5 ) ) {
			$pdf        = $result['body'];
			$found_path = 'HTTP response body';
		}

		if ( '' === $pdf ) {
			return array(
				'ok'      => false,
				'status'  => (int) $result['status'],
				'message' => __( 'Octopus gaf een succesvolle GenerateInvoice-response, maar de PDF kon niet veilig uit de response worden gehaald.', 'bros-webshop-connector-for-octopus' ),
			);
		}

		return array(
			'ok'         => true,
			'status'     => (int) $result['status'],
			'pdf_binary' => $pdf,
			'found_path' => $found_path,
		);
	}

	private function extract_pdf( $value, &$found_path, $path = 'response' ) {
		if ( is_string( $value ) ) {
			if ( 0 === strncmp( $value, '%PDF-', 5 ) ) {
				$found_path = $path . ' (PDF binary)';
				return $value;
			}

			$trimmed = trim( $value );
			if ( '' !== $trimmed && strlen( $trimmed ) >= 16 ) {
				$decoded = base64_decode( $trimmed, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Octopus returns binary documents base64 encoded.
				if ( is_string( $decoded ) && 0 === strncmp( $decoded, '%PDF-', 5 ) ) {
					$found_path = $path . ' (base64)';
					return $decoded;
				}
			}
			return '';
		}

		if ( ! is_array( $value ) ) {
			return '';
		}

		foreach ( $value as $key => $item ) {
			$key_string = strtolower( (string) $key );
			if ( false === strpos( $key_string, 'pdf' ) && false === strpos( $key_string, 'document' ) ) {
				continue;
			}
			$pdf = $this->extract_pdf( $item, $found_path, $path . ' -> ' . (string) $key );
			if ( '' !== $pdf ) {
				return $pdf;
			}
		}

		foreach ( $value as $key => $item ) {
			$pdf = $this->extract_pdf( $item, $found_path, $path . ' -> ' . (string) $key );
			if ( '' !== $pdf ) {
				return $pdf;
			}
		}

		return '';
	}
}
