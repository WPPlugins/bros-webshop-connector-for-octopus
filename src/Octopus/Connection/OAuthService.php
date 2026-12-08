<?php

namespace Bros\OctopusWooFree\Octopus\Connection;

use Bros\OctopusWooFree\Octopus\Security\OAuthTokenStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Central B.R.O.S. OAuth handoff client.
 *
 * v0.7.22 scalable OAuth routing:
 * - no hardcoded customer/client key;
 * - the browser receives only a short-lived central authorize URL;
 * - claim and refresh remain server-to-server;
 * - the B.R.O.S. Software House ID never leaves the central server.
 *
 * OAuth start/refresh identify this installation to the central server with
 * BROS_OCTOPUS_FREE_PRODUCT_CODE and a locally generated, non-secret
 * installation id (see installation_identity()). No licence key is involved.
 */
final class OAuthService {
	const INSTALLATION_ID_OPTION   = 'bros_octopus_free_installation_id';
	const INSTALLATION_SITE_OPTION = 'bros_octopus_free_installation_site';

	public function redirect_uri() {
		return esc_url_raw( rest_url( 'bros-octopus-free/v1/oauth/callback' ) );
	}

	/**
	 * Ask the central B.R.O.S. server to identify this Free installation and
	 * create a one-time OAuth start ticket.
	 *
	 * @return array{ok:bool,status:int,message?:string,authorize_url?:string}
	 */
	public function central_authorize_url( $plugin_state ) {
		$result = $this->start_request( $plugin_state );

		// An installation id registered for another site URL (moved or cloned site,
		// or an id from before 1.0.2): start once more with a fresh id for this site.
		if ( empty( $result['ok'] ) && 403 === (int) $result['status'] && 'site_mismatch' === (string) $result['message'] ) {
			$this->new_installation_identity();
			$result = $this->start_request( $plugin_state );
		}

		if ( empty( $result['ok'] ) ) {
			return $result;
		}

		$authorize_url = isset( $result['authorize_url'] ) ? esc_url_raw( (string) $result['authorize_url'] ) : '';
		$central_host  = wp_parse_url( $this->central_base(), PHP_URL_HOST );
		$authorize_host = wp_parse_url( $authorize_url, PHP_URL_HOST );

		if (
			'' === $authorize_url
			|| 'https' !== wp_parse_url( $authorize_url, PHP_URL_SCHEME )
			|| ! is_string( $central_host )
			|| '' === $central_host
			|| ! is_string( $authorize_host )
			|| ! hash_equals( strtolower( $central_host ), strtolower( $authorize_host ) )
		) {
			return array(
				'ok'      => false,
				'status'  => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'message' => 'invalid_central_authorize_url',
			);
		}

		return array(
			'ok'            => true,
			'status'        => isset( $result['status'] ) ? (int) $result['status'] : 200,
			'authorize_url' => $authorize_url,
		);
	}

	private function start_request( $plugin_state ) {
		return $this->central_start_request(
			'/oauth-start.php',
			array(
				'product_code' => BROS_OCTOPUS_FREE_PRODUCT_CODE,
				'install_id'   => $this->installation_identity(),
				'site_url'     => home_url( '/' ),
				'plugin_state' => (string) $plugin_state,
				// The broker returns here only when this exactly matches the registered site.
				'return_url'   => $this->redirect_uri(),
			)
		);
	}

	public function central_callback_url( array $args ) {
		return add_query_arg( $args, rtrim( $this->central_base(), '/' ) . '/callback.php' );
	}

	public function claim_handoff( $handoff, $plugin_state, $site ) {
		return $this->central_request(
			'/claim.php',
			array(
				'site'         => (string) $site,
				'plugin_state' => (string) $plugin_state,
				'handoff'      => (string) $handoff,
			)
		);
	}

	public function refresh_central( $refresh_token, $site ) {
		return $this->central_request(
			'/refresh.php',
			array(
				'product_code'  => BROS_OCTOPUS_FREE_PRODUCT_CODE,
				'install_id'    => $this->installation_identity(),
				'site'          => (string) $site,
				'refresh_token' => (string) $refresh_token,
			)
		);
	}

	/**
	 * Non-secret, locally generated installation identifier.
	 *
	 * Persisted in a non-autoloaded option together with the site URL it was
	 * made for. The broker binds an id to that URL for good, so a site on
	 * another URL (moved, www/https switch, staging copy, clone) gets its own
	 * new id instead of a permanent site_mismatch. Never a secret, never
	 * transmitted anywhere except as an identity hint alongside
	 * BROS_OCTOPUS_FREE_PRODUCT_CODE.
	 */
	private function installation_identity() {
		$existing = get_option( self::INSTALLATION_ID_OPTION, '' );
		$site     = get_option( self::INSTALLATION_SITE_OPTION, '' );
		if ( is_string( $existing ) && '' !== $existing ) {
			if ( ! is_string( $site ) || '' === $site ) {
				// Id from before 1.0.2: it was made for this site (a mismatch is handled on start).
				add_option( self::INSTALLATION_SITE_OPTION, OAuthTokenStore::current_site(), '', false );
				return $existing;
			}
			if ( hash_equals( $site, OAuthTokenStore::current_site() ) ) {
				return $existing;
			}
		}

		return $this->new_installation_identity();
	}

	private function new_installation_identity() {
		$identity = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'bros-free-', true );
		update_option( self::INSTALLATION_ID_OPTION, $identity, false );
		update_option( self::INSTALLATION_SITE_OPTION, OAuthTokenStore::current_site(), false );

		return $identity;
	}

	private function central_base() {
		return defined( 'BROS_OCTOPUS_FREE_OAUTH_SERVER' ) ? (string) BROS_OCTOPUS_FREE_OAUTH_SERVER : '';
	}

	/**
	 * Generic central request for oauth-start.php, whose successful response does
	 * not contain OAuth tokens.
	 */
	private function central_start_request( $path, array $body ) {
		$url = $this->central_url( $path );
		if ( '' === $url ) {
			return array( 'ok' => false, 'status' => 0, 'message' => 'invalid_central_oauth_url' );
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array( 'Accept' => 'application/json' ),
				'body'        => $body,
				'user-agent'  => 'BROS-Octopus-WooCommerce/' . BROS_OCTOPUS_FREE_VERSION . '; ' . home_url( '/' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'      => false,
				'status'  => 0,
				'message' => sanitize_text_field( $response->get_error_message() ),
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );
		$data   = '' !== $raw ? json_decode( $raw, true ) : array();
		$data   = is_array( $data ) ? $data : array();

		if ( $status < 200 || $status >= 300 || empty( $data['ok'] ) ) {
			return array(
				'ok'      => false,
				'status'  => $status,
				'message' => $this->safe_message( $data ),
			);
		}

		$data['ok']     = true;
		$data['status'] = $status;
		return $data;
	}

	private function central_url( $path ) {
		$url = esc_url_raw(
			(string) apply_filters(
				'bros_octopus_free_oauth_central_url',
				rtrim( $this->central_base(), '/' ) . $path,
				$path
			)
		);

		return 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ? $url : '';
	}

	private function central_request( $path, array $body ) {
		$url = $this->central_url( $path );
		if ( '' === $url ) {
			return array( 'ok' => false, 'status' => 0, 'message' => 'invalid_central_oauth_url' );
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array( 'Accept' => 'application/json' ),
				'body'        => $body,
				'user-agent'  => 'BROS-Octopus-WooCommerce/' . BROS_OCTOPUS_FREE_VERSION . '; ' . home_url( '/' ),
			)
		);

		return $this->parse_token_http_response( $response );
	}

	private function parse_token_http_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'      => false,
				'status'  => 0,
				'message' => sanitize_text_field( $response->get_error_message() ),
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );
		$data   = '' !== $raw ? json_decode( $raw, true ) : array();
		$data   = is_array( $data ) ? $data : array();

		$access        = $this->pick( $data, array( 'access_token', 'accessToken', 'AccessToken', 'token' ) );
		$refresh       = $this->pick( $data, array( 'refresh_token', 'refreshToken', 'RefreshToken' ) );
		$account_label = $this->identity_label( $data );

		if ( $status < 200 || $status >= 300 || '' === $access || '' === $refresh ) {
			return array(
				'ok'      => false,
				'status'  => $status,
				'message' => $this->safe_message( $data ),
			);
		}

		$access_ttl  = isset( $data['access_ttl'] ) ? absint( $data['access_ttl'] ) : 10 * MINUTE_IN_SECONDS;
		$refresh_ttl = isset( $data['refresh_ttl'] ) ? absint( $data['refresh_ttl'] ) : 60 * DAY_IN_SECONDS;

		return array(
			'ok'            => true,
			'access_token'  => $access,
			'refresh_token' => $refresh,
			'access_ttl'    => $access_ttl > 0 ? $access_ttl : 10 * MINUTE_IN_SECONDS,
			'refresh_ttl'   => $refresh_ttl > 0 ? $refresh_ttl : 60 * DAY_IN_SECONDS,
			'account_label' => $account_label,
		);
	}

	private function identity_label( array $data ) {
		$keys  = array( 'email', 'emailAddress', 'userEmail', 'username', 'userName', 'login', 'accountName' );
		$label = $this->pick( $data, $keys );
		if ( '' !== $label ) {
			return $label;
		}

		foreach ( array( 'user', 'account', 'profile' ) as $container ) {
			if ( empty( $data[ $container ] ) || ! is_array( $data[ $container ] ) ) {
				continue;
			}
			$label = $this->pick( $data[ $container ], $keys );
			if ( '' !== $label ) {
				return $label;
			}
		}

		return '';
	}

	private function pick( array $data, array $keys ) {
		foreach ( $keys as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) && '' !== trim( (string) $data[ $key ] ) ) {
				return trim( (string) $data[ $key ] );
			}
		}
		return '';
	}

	private function safe_message( array $data ) {
		foreach ( array( 'error_description', 'message', 'error', 'detail', 'title' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
				$value = sanitize_text_field( (string) $data[ $key ] );
				if ( '' !== $value && false === stripos( $value, 'token' ) ) {
					return $value;
				}
			}
		}
		return '';
	}
}
