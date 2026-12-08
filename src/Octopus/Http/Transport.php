<?php

namespace Bros\OctopusWooFree\Octopus\Http;

use Bros\OctopusWooFree\Octopus\Security\SessionCookieJar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Transport {
	const BASE_URL = 'https://service.inaras.be/octopus-rest-api/v1';

	/**
	 * BROS FIX: Octopus sessiecookie-jar. Lui geïnitialiseerd zodat de
	 * bestaande `new Transport()`-aanroepen ongewijzigd blijven werken.
	 *
	 * @var SessionCookieJar|null
	 */
	private $cookie_jar = null;

	private function cookie_jar() {
		if ( null === $this->cookie_jar ) {
			$this->cookie_jar = new SessionCookieJar();
		}
		return $this->cookie_jar;
	}

	public function get( $path, array $headers = array() ) {
		return $this->request(
			'GET',
			$path,
			array(
				'headers' => $headers,
			)
		);
	}

	public function post_json( $path, array $headers = array(), array $body = array(), $timeout = 20 ) {
		$headers['Content-Type'] = 'application/json';
		$headers['Accept']       = isset( $headers['Accept'] ) ? $headers['Accept'] : 'application/json';

		return $this->request(
			'POST',
			$path,
			array(
				'headers' => $headers,
				'body'    => wp_json_encode( $body ),
				'timeout' => max( 1, absint( $timeout ) ),
			)
		);
	}

	public function post( $path, array $headers = array(), $timeout = 20 ) {
		$headers['Accept'] = isset( $headers['Accept'] ) ? $headers['Accept'] : 'application/json';

		return $this->request(
			'POST',
			$path,
			array(
				'headers' => $headers,
				'timeout' => max( 1, absint( $timeout ) ),
			)
		);
	}

	public function put_json( $path, array $headers = array(), array $body = array() ) {
		$headers['Content-Type'] = 'application/json';
		$headers['Accept']       = isset( $headers['Accept'] ) ? $headers['Accept'] : 'application/json';

		return $this->request(
			'PUT',
			$path,
			array(
				'headers' => $headers,
				'body'    => wp_json_encode( $body ),
			)
		);
	}

	private function request( $method, $path, array $args = array() ) {
		$url = self::BASE_URL . '/' . ltrim( (string) $path, '/' );

		$jar = $this->cookie_jar();

		$request_args = wp_parse_args(
			$args,
			array(
				'method'      => strtoupper( (string) $method ),
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => array(),
				'user-agent'  => 'BROS-Octopus-WooCommerce/' . BROS_OCTOPUS_FREE_VERSION . '; ' . home_url( '/' ),
			)
		);

		// BROS FIX: Octopus sessiecookie meesturen. wp_remote_* is stateless en
		// stuurt eerder ontvangen cookies niet vanzelf opnieuw mee. Zonder dit
		// slaagt /authentication wel, maar faalt connectDossier met HTTP 401.
		$sent_cookie_names = array();
		$request_cookies   = $jar->to_request_cookies();
		if ( ! empty( $request_cookies ) ) {
			$request_args['cookies'] = $request_cookies;
			foreach ( $request_cookies as $sent_cookie ) {
				if ( $sent_cookie instanceof \WP_Http_Cookie ) {
					$sent_cookie_names[] = (string) $sent_cookie->name;
				}
			}
		}

		$response = wp_remote_request( $url, $request_args );

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'       => false,
				'wp_error' => true,
				'error'    => sanitize_text_field( $response->get_error_message() ),
				'status'   => 0,
				'body'     => '',
				'data'     => null,
			);
		}

		// BROS FIX: elke door Octopus gezette sessiecookie bewaren voor de
		// volgende (aparte) admin-post-request. Alleen naam/waarde worden
		// versleuteld opgeslagen; nooit ruwe Set-Cookie-attributen.
		$jar->capture_from_response( $response );

		$body   = (string) wp_remote_retrieve_body( $response );
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = '' !== $body ? json_decode( $body, true ) : null;

		$result = array(
			'ok'       => $status >= 200 && $status < 300,
			'wp_error' => false,
			'error'    => '',
			'status'   => $status,
			'body'     => $body,
			'data'     => $data,
		);

		// BROS FIX (v0.4.3): redacted 401-diagnose met uitsluitend veilige
		// aantallen. De keys bevatten bewust NIET het woord "cookie", omdat de
		// Logger via Redactor elke key met "cookie" volledig redigeert. We loggen
		// geen cookiewaarden en geen cookienamen - alleen tellingen die
		// aangeven of er sessiestatus meegestuurd/bewaard was toen 401 optrad.
		if ( 401 === $status ) {
			$snapshot                       = $jar->safe_debug_snapshot();
			$stored_count                   = isset( $snapshot['count'] ) ? (int) $snapshot['count'] : 0;
			$result['session_state_debug']  = array(
				'session_state_sent_count'   => count( $sent_cookie_names ),
				'session_state_stored_count' => $stored_count,
			);
		}

		return $result;
	}

	public static function safe_error_message( array $result ) {
		$info = self::safe_error_info( $result );
		return isset( $info['message'] ) ? (string) $info['message'] : '';
	}

	/**
	 * Return a small, screenshot-safe diagnostic object for an Octopus error.
	 * Secrets and raw response bodies are never returned.
	 */
	public static function safe_error_info( array $result ) {
		if ( ! empty( $result['wp_error'] ) && ! empty( $result['error'] ) ) {
			return array(
				'code'           => '',
				'message'        => sanitize_text_field( (string) $result['error'] ),
				'technical_info' => '',
			);
		}

		$data = isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array();
		self::strip_sensitive_keys( $data );

		$code = '';
		foreach ( array( 'errorCode', 'statusCode', 'code' ) as $field ) {
			if ( isset( $data[ $field ] ) && is_scalar( $data[ $field ] ) && '' !== (string) $data[ $field ] ) {
				$code = sanitize_text_field( (string) $data[ $field ] );
				break;
			}
		}

		$message = self::find_safe_message( $data );
		if ( '' === $message && isset( $result['body'] ) && is_string( $result['body'] ) ) {
			$body = trim( wp_strip_all_tags( (string) $result['body'] ) );
			if ( '' !== $body && strlen( $body ) <= 500 && false === stripos( $body, 'token' ) && false === stripos( $body, 'password' ) ) {
				$message = sanitize_text_field( $body );
			}
		}

		// Octopus' official ErrorResult model documents a separate TechnicalInfo
		// field ("Extra technical information about the error") next to the
		// user-facing ErrorMessage. This is the only place that could name the
		// actual invalid parameter for a generic message like "An invalid
		// parameter has been used"; it was never read before this diagnostic fix.
		$technical_info = self::find_technical_info( $data );

		return array(
			'code'           => $code,
			'message'        => $message,
			'technical_info' => $technical_info,
		);
	}

	private static function find_safe_message( $value ) {
		if ( ! is_array( $value ) ) {
			return '';
		}

		$fields = array( 'message', 'error', 'errorMessage', 'description', 'detail', 'title', 'comment' );
		foreach ( $fields as $field ) {
			if ( isset( $value[ $field ] ) && is_scalar( $value[ $field ] ) && '' !== trim( (string) $value[ $field ] ) ) {
				return sanitize_text_field( (string) $value[ $field ] );
			}
		}

		foreach ( $value as $item ) {
			if ( is_array( $item ) ) {
				$message = self::find_safe_message( $item );
				if ( '' !== $message ) {
					return $message;
				}
			}
		}

		return '';
	}

	/**
	 * Look for Octopus' documented TechnicalInfo field. Both the PascalCase
	 * model name and the camelCase JSON key are supported, since the exact
	 * casing actually returned for this field has not been observed yet.
	 * Never returned if it happens to mention "token"/"password" (defense in
	 * depth; this is free text from Octopus, not a B.R.O.S. secret).
	 */
	private static function find_technical_info( $value ) {
		if ( ! is_array( $value ) ) {
			return '';
		}

		foreach ( array( 'TechnicalInfo', 'technicalInfo' ) as $field ) {
			if ( isset( $value[ $field ] ) && is_scalar( $value[ $field ] ) && '' !== trim( (string) $value[ $field ] ) ) {
				$info = sanitize_text_field( (string) $value[ $field ] );
				if ( false === stripos( $info, 'token' ) && false === stripos( $info, 'password' ) ) {
					return $info;
				}
				return '';
			}
		}

		foreach ( $value as $item ) {
			if ( is_array( $item ) ) {
				$info = self::find_technical_info( $item );
				if ( '' !== $info ) {
					return $info;
				}
			}
		}

		return '';
	}

	private static function strip_sensitive_keys( array &$value ) {
		foreach ( array_keys( $value ) as $key ) {
			$normalized = strtolower( (string) $key );
			if ( false !== strpos( $normalized, 'token' ) || false !== strpos( $normalized, 'password' ) || false !== strpos( $normalized, 'secret' ) ) {
				unset( $value[ $key ] );
				continue;
			}
			if ( is_array( $value[ $key ] ) ) {
				self::strip_sensitive_keys( $value[ $key ] );
			}
		}
	}
}
