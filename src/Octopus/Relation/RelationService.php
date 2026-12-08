<?php

namespace Bros\OctopusWooFree\Octopus\Relation;

use Bros\OctopusWooFree\Domain\Runtime\TestDossierPolicy;
use Bros\OctopusWooFree\Octopus\Http\Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RelationService {
	/** @var Transport */
	private $transport;

	public function __construct( Transport $transport ) {
		$this->transport = $transport;
	}

	public function find_by_external_id( $dossier_id, $external_id, $dossier_token ) {
		$path = add_query_arg(
			array( 'extRelationId' => absint( $external_id ) ),
			'/dossiers/' . absint( $dossier_id ) . '/relations'
		);

		return $this->find_one( $path, $dossier_token, 'external_id', absint( $external_id ) );
	}

	public function find_by_vat_nr( $dossier_id, $vat_nr, $dossier_token ) {
		$vat_nr = strtoupper( preg_replace( '/\s+/', '', (string) $vat_nr ) );
		if ( '' === $vat_nr ) {
			return array( 'ok' => true, 'found' => false, 'relation' => null, 'relation_id' => 0 );
		}

		$path = add_query_arg(
			array( 'vatNr' => $vat_nr ),
			'/dossiers/' . absint( $dossier_id ) . '/relations'
		);

		$result = $this->transport->get(
			$path,
			array(
				'Accept'       => 'application/json',
				'dossierToken' => (string) $dossier_token,
			)
		);

		if ( 404 === (int) $result['status'] ) {
			return array( 'ok' => true, 'found' => false, 'relation' => null, 'relation_id' => 0 );
		}

		if ( empty( $result['ok'] ) || ! is_array( $result['data'] ) ) {
			return array(
				'ok'      => false,
				'found'   => false,
				'status'  => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'fault'   => self::classify_failure( $result ),
				'message' => Transport::safe_error_message( $result ),
			);
		}

		$matches = array();
		foreach ( $result['data'] as $relation ) {
			if ( ! is_array( $relation ) ) {
				continue;
			}
			$candidate = isset( $relation['vatNr'] ) ? strtoupper( preg_replace( '/\s+/', '', (string) $relation['vatNr'] ) ) : '';
			if ( '' !== $candidate && $candidate === $vat_nr ) {
				$matches[] = $relation;
			}
		}

		if ( 1 !== count( $matches ) ) {
			return array(
				'ok'       => true,
				'found'    => false,
				'ambiguous'=> count( $matches ) > 1,
				'relation' => null,
				'relation_id' => 0,
			);
		}

		$relation = reset( $matches );
		return array(
			'ok'          => true,
			'found'       => true,
			'relation'    => $relation,
			'relation_id' => $this->relation_id( $relation ),
		);
	}


	/**
	 * Search Octopus by the current billing name for a conservative REL-207
	 * recovery attempt. The API name filter is only a discovery step: callers
	 * MUST still compare the returned identity fields before selecting a relation.
	 */
	public function find_candidates_by_name( $dossier_id, $name, $dossier_token ) {
		$name = trim( sanitize_text_field( (string) $name ) );
		if ( '' === $name ) {
			return array( 'ok' => true, 'relations' => array(), 'status' => 200 );
		}

		$path = add_query_arg(
			array( 'name' => $name ),
			'/dossiers/' . absint( $dossier_id ) . '/relations'
		);
		$result = $this->transport->get(
			$path,
			array(
				'Accept'       => 'application/json',
				'dossierToken' => (string) $dossier_token,
			)
		);

		if ( 404 === (int) $result['status'] ) {
			return array( 'ok' => true, 'relations' => array(), 'status' => 404 );
		}
		if ( empty( $result['ok'] ) || ! is_array( $result['data'] ) ) {
			return array(
				'ok'        => false,
				'relations' => array(),
				'status'    => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'fault'     => self::classify_failure( $result ),
				'message'   => Transport::safe_error_message( $result ),
			);
		}

		$relations = array();
		foreach ( $result['data'] as $relation ) {
			if ( is_array( $relation ) && $this->relation_id( $relation ) > 0 ) {
				$relations[] = $relation;
			}
		}
		return array( 'ok' => true, 'relations' => $relations, 'status' => (int) $result['status'] );
	}

	public function create( $dossier_id, array $payload, $dossier_token ) {
		// Defense in depth: relation writes are allowed only for the exact dossier
		// that the runtime policy has explicitly armed.
		if ( ! TestDossierPolicy::is_allowed( $dossier_id ) ) {
			return array(
				'ok'        => false,
				'status'    => 0,
				// 1.0.44-test: always include 'fault' so callers that switch on
				// it (mirroring classify_failure()'s contract below) do not hit
				// an undefined-index fallback for this local policy rejection.
				'fault'     => 'api',
				'message'   => __( 'Deze build blokkeert relation-writes buiten de expliciet geactiveerde administratie.', 'bros-webshop-connector-for-octopus' ),
				'uncertain' => false,
			);
		}
		$result = $this->transport->put_json(
			'/dossiers/' . absint( $dossier_id ) . '/relations',
			array(
				'Accept'       => 'application/json',
				'dossierToken' => (string) $dossier_token,
			),
			$payload
		);

		if ( empty( $result['ok'] ) ) {
			return array(
				'ok'      => false,
				'status'  => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'fault'   => self::classify_failure( $result ),
				'message' => Transport::safe_error_message( $result ),
				// 1.0.44-test: align with InvoiceService::create()'s 5xx-is-
				// ambiguous rule -- classify_failure() already labels this
				// 'retry' for the same response, so 'uncertain' must not
				// contradict that for a confirmed 5xx.
				'uncertain' => ! empty( $result['wp_error'] ) || 0 === (int) $result['status'] || (int) $result['status'] >= 500,
			);
		}

		$relation = is_array( $result['data'] ) ? $result['data'] : null;
		return array(
			'ok'          => true,
			'status'      => (int) $result['status'],
			'relation'    => $relation,
			'relation_id' => is_array( $relation ) ? $this->relation_id( $relation ) : 0,
		);
	}

	private function find_one( $path, $dossier_token, $mode, $expected ) {
		$result = $this->transport->get(
			$path,
			array(
				'Accept'       => 'application/json',
				'dossierToken' => (string) $dossier_token,
			)
		);

		if ( 404 === (int) $result['status'] ) {
			return array( 'ok' => true, 'found' => false, 'relation' => null, 'relation_id' => 0 );
		}

		if ( empty( $result['ok'] ) || ! is_array( $result['data'] ) ) {
			return array(
				'ok'      => false,
				'found'   => false,
				'status'  => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'fault'   => self::classify_failure( $result ),
				'message' => Transport::safe_error_message( $result ),
			);
		}

		$matches = array();
		foreach ( $result['data'] as $relation ) {
			if ( ! is_array( $relation ) ) {
				continue;
			}

			if ( 'external_id' === $mode ) {
				$external = isset( $relation['relationIdentificationServiceData']['externalRelationId'] )
					? absint( $relation['relationIdentificationServiceData']['externalRelationId'] )
					: 0;
				if ( $external === absint( $expected ) ) {
					$matches[] = $relation;
				}
			}
		}

		if ( 1 !== count( $matches ) ) {
			return array(
				'ok'          => true,
				'found'       => false,
				'ambiguous'   => count( $matches ) > 1,
				'relation'    => null,
				'relation_id' => 0,
			);
		}

		$relation = reset( $matches );
		return array(
			'ok'          => true,
			'found'       => true,
			'relation'    => $relation,
			'relation_id' => $this->relation_id( $relation ),
		);
	}

	private function relation_id( array $relation ) {
		return isset( $relation['relationIdentificationServiceData']['relationKey']['id'] )
			? absint( $relation['relationIdentificationServiceData']['relationKey']['id'] )
			: 0;
	}

	/**
	 * Classify a failed Transport result so the caller can distinguish an
	 * authentication problem (expired/invalid Octopus dossier session) from a
	 * genuine relation problem. Without this, an HTTP 401 was reported to the
	 * user as BROS-OCT-REL-201 ("relatie kon niet worden opgezocht"), hiding
	 * the real cause. Per the official Octopus API a 401 means "invalid/expired
	 * token"; it must never be presented as a relation error.
	 *
	 * @return string One of: 'auth' | 'retry' | 'api' | 'unexpected'.
	 */
	private static function classify_failure( array $result ) {
		$status = isset( $result['status'] ) ? (int) $result['status'] : 0;

		if ( 401 === $status ) {
			return 'auth';
		}

		// Transport-level (no HTTP response), rate limiting or Octopus server
		// errors are technically retryable: the request itself is valid.
		if ( ! empty( $result['wp_error'] ) || 0 === $status || 429 === $status || $status >= 500 ) {
			return 'retry';
		}

		// A definite HTTP client error (e.g. 400 invalid/missing params, 403)
		// that is not authentication is an Octopus API/parameter problem.
		if ( $status >= 400 ) {
			return 'api';
		}

		// A 2xx whose body could not be safely interpreted as a relation list.
		return 'unexpected';
	}
}
