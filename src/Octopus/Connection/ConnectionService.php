<?php

namespace Bros\OctopusWooFree\Octopus\Connection;

use Bros\OctopusWooFree\Octopus\Http\Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ConnectionService {
	/** @var Transport */
	private $transport;

	public function __construct( Transport $transport ) {
		$this->transport = $transport;
	}

	public function list_dossiers( $authentication_token ) {
		$result = $this->transport->get(
			'/dossiers',
			array(
				'Accept' => 'application/json',
				'Token'  => (string) $authentication_token,
			)
		);

		if ( empty( $result['ok'] ) || ! is_array( $result['data'] ) ) {
			return array(
				'ok'      => false,
				'status'  => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'message' => Transport::safe_error_message( $result ),
			);
		}

		$dossiers = array();
		foreach ( $result['data'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$id = 0;
			if ( isset( $item['dossierKey']['id'] ) ) {
				$id = absint( $item['dossierKey']['id'] );
			}

			if ( $id <= 0 ) {
				continue;
			}

			$description = isset( $item['dossierDescription'] ) ? sanitize_text_field( (string) $item['dossierDescription'] ) : '';
			$vat_nr      = isset( $item['vatNr'] ) ? sanitize_text_field( (string) $item['vatNr'] ) : '';
			$city        = isset( $item['city'] ) ? sanitize_text_field( (string) $item['city'] ) : '';
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$label       = '' !== $description ? $description : sprintf( __( 'Dossier %d', 'bros-webshop-connector-for-octopus' ), $id );

			$dossiers[] = array(
				'id'          => $id,
				'label'       => $label,
				'vat_nr'      => $vat_nr,
				'city'        => $city,
				'description' => $description,
			);
		}

		return array(
			'ok'       => true,
			'dossiers' => $dossiers,
		);
	}

	public function connect_dossier( $dossier_id, $authentication_token, $locale_id = 1 ) {
		$path = add_query_arg(
			array(
				'dossierId' => absint( $dossier_id ),
				'localeId'  => max( 0, min( 4, absint( $locale_id ) ) ),
			),
			'/dossiers'
		);

		$result = $this->transport->post(
			$path,
			array(
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
				'Token'        => (string) $authentication_token,
			)
		);

		if ( empty( $result['ok'] ) || ! is_array( $result['data'] ) || empty( $result['data']['Dossiertoken'] ) ) {
			$failure = array(
				'ok'      => false,
				'status'  => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'message' => Transport::safe_error_message( $result ),
			);
			// BROS FIX (v0.4.3): veilige 401-diagnose doorgeven. Bevat uitsluitend
			// aantallen (geen cookienamen/-waarden) en de key bevat bewust niet
			// het woord "cookie", zodat de Logger/Redactor ze niet redigeert.
			if ( isset( $result['session_state_debug'] ) && is_array( $result['session_state_debug'] ) ) {
				$failure['session_state_debug'] = $result['session_state_debug'];
			}
			return $failure;
		}

		return array(
			'ok'            => true,
			'dossier_token' => (string) $result['data']['Dossiertoken'],
		);
	}

	public function get_bookyears( $dossier_id, $dossier_token ) {
		$result = $this->transport->get(
			'/dossiers/' . absint( $dossier_id ) . '/bookyears',
			array(
				'Accept'       => 'application/json',
				'dossierToken' => (string) $dossier_token,
			)
		);

		if ( empty( $result['ok'] ) || ! is_array( $result['data'] ) ) {
			return array(
				'ok'      => false,
				'status'  => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'message' => Transport::safe_error_message( $result ),
			);
		}

		$bookyears = array();
		foreach ( $result['data'] as $item ) {
			if ( ! is_array( $item ) || empty( $item['bookyearKey']['id'] ) ) {
				continue;
			}

			$periods = array();
			$this->collect_bookyear_periods( $item, $periods );

			$bookyears[] = array(
				'id'          => absint( $item['bookyearKey']['id'] ),
				'description' => isset( $item['bookyearDescription'] ) ? sanitize_text_field( (string) $item['bookyearDescription'] ) : '',
				'start_date'  => isset( $item['startDate'] ) ? sanitize_text_field( (string) $item['startDate'] ) : '',
				'end_date'    => isset( $item['endDate'] ) ? sanitize_text_field( (string) $item['endDate'] ) : '',
				'closed'      => ! empty( $item['closed'] ),
				'periods'     => $periods,
			);
		}

		return array(
			'ok'        => true,
			'bookyears' => $bookyears,
		);
	}
	public function get_journals( $dossier_id, $bookyear_id, $dossier_token ) {
		$result = $this->transport->get(
			'/dossiers/' . absint( $dossier_id ) . '/bookyears/' . absint( $bookyear_id ) . '/journals',
			array(
				'Accept'       => 'application/json',
				'dossierToken' => (string) $dossier_token,
			)
		);

		if ( empty( $result['ok'] ) || ! is_array( $result['data'] ) ) {
			return array(
				'ok'      => false,
				'status'  => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'message' => Transport::safe_error_message( $result ),
			);
		}

		$journals = array();
		foreach ( $result['data'] as $item ) {
			if ( ! is_array( $item ) || empty( $item['journalKey'] ) ) {
				continue;
			}

			$key            = sanitize_text_field( (string) $item['journalKey'] );
			$insertion_type = isset( $item['insertionType'] ) ? (int) $item['insertionType'] : 0;
			$closed         = ! empty( $item['closed'] );
			$is_sales       = 'V' === strtoupper( substr( $key, 0, 1 ) );
			$is_invoice     = in_array( $insertion_type, array( 2, 3 ), true );

			$journals[] = array(
				'key'                  => $key,
				'name'                 => isset( $item['name'] ) ? sanitize_text_field( (string) $item['name'] ) : '',
				'currency_code'        => isset( $item['currencyCode'] ) ? sanitize_text_field( (string) $item['currencyCode'] ) : '',
				'last_document_number' => isset( $item['lastBookedDocumentNr'] ) ? (int) $item['lastBookedDocumentNr'] : null,
				'next_document_number' => isset( $item['nextDocumentNumber'] ) ? (int) $item['nextDocumentNumber'] : null,
				'insertion_type'       => $insertion_type,
				'insertion_label'      => $this->insertion_type_label( $insertion_type ),
				'closed'               => $closed,
				'is_sales'             => $is_sales,
				'eligible'             => $is_sales && $is_invoice && ! $closed,
			);
		}

		return array(
			'ok'       => true,
			'journals' => $journals,
		);
	}


	/**
	 * Read the selected sell journal in detail.
	 *
	 * The generic journals list intentionally exposes only JournalServiceData and
	 * does not contain nextDocumentNumber. The specific sell-journal endpoint
	 * returns SellJournalServiceData, where nextDocumentNumber lives inside
	 * commonJournalServiceData.
	 */
	public function get_sell_journal_detail( $dossier_id, $bookyear_id, $journal_key, $dossier_token ) {
		$journal_key = strtoupper( sanitize_text_field( (string) $journal_key ) );
		if ( ! preg_match( '/^V([1-9][0-9]*)$/', $journal_key, $matches ) ) {
			return array(
				'ok'      => false,
				'status'  => 0,
				'message' => __( 'Het gekozen verkoopdagboek heeft geen geldige Octopus-sleutel.', 'bros-webshop-connector-for-octopus' ),
			);
		}

		$sequence_number = absint( $matches[1] );
		$result = $this->transport->get(
			'/dossiers/' . absint( $dossier_id ) . '/bookyears/' . absint( $bookyear_id ) . '/journals/V/' . $sequence_number,
			array(
				'Accept'       => 'application/json',
				'dossierToken' => (string) $dossier_token,
			)
		);

		if ( empty( $result['ok'] ) || ! is_array( $result['data'] ) ) {
			return array(
				'ok'      => false,
				'status'  => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'message' => Transport::safe_error_message( $result ),
			);
		}

		$data   = $result['data'];
		$common = isset( $data['commonJournalServiceData'] ) && is_array( $data['commonJournalServiceData'] )
			? $data['commonJournalServiceData']
			: array();

		$next_document_number = isset( $common['nextDocumentNumber'] ) ? (int) $common['nextDocumentNumber'] : 0;
		$closed               = ! empty( $common['closed'] );
		$insertion_type       = isset( $data['insertionType'] ) ? strtoupper( sanitize_text_field( (string) $data['insertionType'] ) ) : '';

		return array(
			'ok'                   => true,
			'journal_key'          => $journal_key,
			'sequence_number'      => $sequence_number,
			'next_document_number' => $next_document_number,
			'closed'               => $closed,
			'insertion_type'       => $insertion_type,
		);
	}


	public function get_accounts( $dossier_id, $bookyear_id, $dossier_token ) {
		$path = add_query_arg(
			array( 'bookyearId' => absint( $bookyear_id ) ),
			'/dossiers/' . absint( $dossier_id ) . '/accounts'
		);

		$result = $this->transport->get(
			$path,
			array(
				'Accept'       => 'application/json',
				'dossierToken' => (string) $dossier_token,
			)
		);

		if ( empty( $result['ok'] ) || ! is_array( $result['data'] ) ) {
			return array(
				'ok'      => false,
				'status'  => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'message' => Transport::safe_error_message( $result ),
			);
		}

		$accounts = array();
		foreach ( $result['data'] as $item ) {
			if ( ! is_array( $item ) || empty( $item['accountKey']['accountNumberKey']['id'] ) ) {
				continue;
			}

			$description = '';
			if ( isset( $item['description'] ) && is_array( $item['description'] ) ) {
				foreach ( array( 'description_NL', 'description_EN', 'description_FR', 'description_DE' ) as $field ) {
					if ( ! empty( $item['description'][ $field ] ) ) {
						$description = sanitize_text_field( (string) $item['description'][ $field ] );
						break;
					}
				}
			}

			$accounts[] = array(
				'id'             => isset( $item['accountKey']['id'] ) ? absint( $item['accountKey']['id'] ) : 0,
				'number'         => (int) $item['accountKey']['accountNumberKey']['id'],
				'description'    => $description,
				'sales_vat_code' => isset( $item['salesVatCode'] ) ? sanitize_text_field( (string) $item['salesVatCode'] ) : '',
			);
		}

		usort(
			$accounts,
			static function ( $a, $b ) {
				return (int) $a['number'] <=> (int) $b['number'];
			}
		);

		return array( 'ok' => true, 'accounts' => $accounts );
	}

	public function get_vat_codes( $dossier_id, $dossier_token ) {
		$result = $this->transport->get(
			'/dossiers/' . absint( $dossier_id ) . '/vatcodes',
			array(
				'Accept'       => 'application/json',
				'dossierToken' => (string) $dossier_token,
			)
		);

		if ( empty( $result['ok'] ) || ! is_array( $result['data'] ) ) {
			return array(
				'ok'      => false,
				'status'  => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'message' => Transport::safe_error_message( $result ),
			);
		}

		$vat_codes = array();
		foreach ( $result['data'] as $item ) {
			if ( ! is_array( $item ) || empty( $item['code'] ) ) {
				continue;
			}

			$vat_codes[] = array(
				'code'                 => sanitize_text_field( (string) $item['code'] ),
				'description'          => isset( $item['description'] ) ? sanitize_text_field( (string) $item['description'] ) : '',
				'type'                 => isset( $item['type'] ) ? (int) $item['type'] : 0,
				'base_percentage'      => isset( $item['basePercentage'] ) ? (float) $item['basePercentage'] : 0.0,
				'default_sell_account' => isset( $item['defaultSellBookingAccountNr'] ) ? (int) $item['defaultSellBookingAccountNr'] : 0,
			);
		}

		return array( 'ok' => true, 'vat_codes' => $vat_codes );
	}


	/**
	 * Extract Octopus bookyear periods from the nested BookyearServiceData.
	 *
	 * The API embeds period objects inside the bookyear response. We keep the
	 * exact Octopus period number instead of deriving YYYYMM ourselves.
	 */
	private function collect_bookyear_periods( $value, array &$periods ) {
		if ( ! is_array( $value ) ) {
			return;
		}

		$keys = array();
		foreach ( $value as $key => $item ) {
			$keys[ strtolower( (string) $key ) ] = $key;
		}

		if ( isset( $keys['bookyearperiod'], $keys['startdate'], $keys['enddate'] ) ) {
			$period_nr = absint( $value[ $keys['bookyearperiod'] ] );
			$start     = sanitize_text_field( (string) $value[ $keys['startdate'] ] );
			$end       = sanitize_text_field( (string) $value[ $keys['enddate'] ] );

			if ( $period_nr > 0 && '' !== $start && '' !== $end ) {
				$periods[] = array(
					'number'     => $period_nr,
					'start_date' => $start,
					'end_date'   => $end,
				);
			}
		}

		foreach ( $value as $item ) {
			if ( is_array( $item ) ) {
				$this->collect_bookyear_periods( $item, $periods );
			}
		}

		if ( count( $periods ) > 1 ) {
			$unique = array();
			foreach ( $periods as $period ) {
				$key = (string) $period['number'] . '|' . substr( (string) $period['start_date'], 0, 10 ) . '|' . substr( (string) $period['end_date'], 0, 10 );
				$unique[ $key ] = $period;
			}
			$periods = array_values( $unique );
		}
	}

	private function insertion_type_label( $value ) {
		$labels = array(
			1 => __( 'Boekingen', 'bros-webshop-connector-for-octopus' ),
			2 => __( 'Facturen excl. btw', 'bros-webshop-connector-for-octopus' ),
			3 => __( 'Facturen incl. btw', 'bros-webshop-connector-for-octopus' ),
			4 => __( 'Leveringsnota’s excl. btw', 'bros-webshop-connector-for-octopus' ),
			5 => __( 'Leveringsnota’s incl. btw', 'bros-webshop-connector-for-octopus' ),
		);

		return isset( $labels[ (int) $value ] ) ? $labels[ (int) $value ] : __( 'Onbekend', 'bros-webshop-connector-for-octopus' );
	}

}
