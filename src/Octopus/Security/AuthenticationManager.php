<?php

namespace Bros\OctopusWooFree\Octopus\Security;

use Bros\OctopusWooFree\Config\Settings;
use Bros\OctopusWooFree\Logging\Logger;
use Bros\OctopusWooFree\Octopus\Connection\OAuthService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Single token provider for the central B.R.O.S. OAuth flow.
 * v0.6.8 deliberately contains no username/password or direct Octopus OAuth fallback.
 */
final class AuthenticationManager {
	private $settings;
	private $ephemeral;
	private $oauth_tokens;
	private $oauth;
	private $logger;

	public function __construct( Settings $settings, EphemeralTokenStore $ephemeral, OAuthTokenStore $oauth_tokens, OAuthService $oauth, Logger $logger ) {
		$this->settings     = $settings;
		$this->ephemeral    = $ephemeral;
		$this->oauth_tokens = $oauth_tokens;
		$this->oauth        = $oauth;
		$this->logger       = $logger;
	}

	public function method() {
		return $this->oauth_tokens->has_refresh_token() ? 'oauth' : 'none';
	}

	public function has_oauth_connection() {
		return $this->oauth_tokens->has_refresh_token();
	}

	public function access_token( $force_refresh = false ) {
		if ( ! $this->oauth_tokens->has_refresh_token() ) {
			return '';
		}

		if ( ! $force_refresh && $this->oauth_tokens->access_is_valid() ) {
			$token = $this->oauth_tokens->access_token();
			if ( '' !== $token ) {
				$this->ephemeral->put_auth_token( $token );
				return $token;
			}
		}

		return $this->refresh_oauth();
	}

	public function refresh_oauth() {
		$refresh = $this->oauth_tokens->refresh_token();
		if ( '' === $refresh || ! $this->oauth_tokens->refresh_is_valid() ) {
			return '';
		}

		$result = $this->oauth->refresh_central( $refresh, home_url( '/' ) );
		if ( empty( $result['ok'] ) ) {
			$this->logger->warning(
				'Octopus central OAuth refresh failed.',
				array(
					'status'       => isset( $result['status'] ) ? (int) $result['status'] : 0,
					'token_logged' => false,
				)
			);
			return '';
		}

		if ( ! $this->oauth_tokens->save( $result['access_token'], $result['refresh_token'], $result['access_ttl'], $result['refresh_ttl'] ) ) {
			$this->logger->error( 'Octopus OAuth refresh succeeded but encrypted token rotation could not be persisted.', array( 'token_logged' => false ) );
			return '';
		}

		$this->ephemeral->put_auth_token( $result['access_token'] );
		$this->logger->info( 'Octopus OAuth access token refreshed centrally and refresh token rotated.', array( 'token_logged' => false ) );
		return (string) $result['access_token'];
	}

	public function clear_all() {
		$this->oauth_tokens->clear();
		$this->ephemeral->clear_all();
		$this->settings->set( 'oauth_enabled', false );
	}
}
