<?php

namespace Bros\OctopusWooFree\Octopus\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persistent encrypted storage for Octopus OAuth tokens.
 *
 * Access tokens are short lived (10 minutes) and refresh tokens are long lived
 * (60 days). Both are encrypted at rest. The option is created with autoload=no.
 *
 * Tokens belong to the site URL they were issued for. On another URL (domain
 * move, www/https switch, staging copy, clone) they count as absent, so a copy
 * of the database never reuses another site's Octopus connection and a new
 * authorization is asked. They are kept, not deleted: back on the original URL
 * the connection works again.
 */
final class OAuthTokenStore {
	const OPTION_NAME         = 'bros_octopus_free_oauth_tokens';
	const ACCESS_TTL          = 10 * MINUTE_IN_SECONDS;
	const REFRESH_TTL         = 60 * DAY_IN_SECONDS;
	const EXPIRY_SAFETY       = 30;

	public function save( $access_token, $refresh_token, $access_ttl = self::ACCESS_TTL, $refresh_ttl = self::REFRESH_TTL ) {
		$access_token  = trim( (string) $access_token );
		$refresh_token = trim( (string) $refresh_token );
		if ( '' === $access_token || '' === $refresh_token ) {
			return false;
		}

		$payload = array(
			'access_token'       => $access_token,
			'refresh_token'      => $refresh_token,
			'access_expires_at'  => time() + max( 60, absint( $access_ttl ) ),
			'refresh_expires_at' => time() + max( HOUR_IN_SECONDS, absint( $refresh_ttl ) ),
			'updated_at'         => time(),
			'site'               => self::current_site(),
		);

		$encrypted = $this->encrypt( wp_json_encode( $payload ) );
		if ( '' === $encrypted ) {
			return false;
		}

		if ( false === get_option( self::OPTION_NAME, false ) ) {
			return add_option( self::OPTION_NAME, $encrypted, '', false );
		}
		return update_option( self::OPTION_NAME, $encrypted, false );
	}

	public function access_token() {
		$data = $this->read();
		return isset( $data['access_token'] ) ? (string) $data['access_token'] : '';
	}

	public function refresh_token() {
		$data = $this->read();
		return isset( $data['refresh_token'] ) ? (string) $data['refresh_token'] : '';
	}

	public function has_refresh_token() {
		$data = $this->read();
		return ! empty( $data['refresh_token'] ) && ! $this->refresh_expired( $data );
	}

	public function access_is_valid() {
		$data = $this->read();
		if ( empty( $data['access_token'] ) || empty( $data['access_expires_at'] ) ) {
			return false;
		}
		return (int) $data['access_expires_at'] > time() + self::EXPIRY_SAFETY;
	}

	public function refresh_is_valid() {
		$data = $this->read();
		return ! empty( $data['refresh_token'] ) && ! $this->refresh_expired( $data );
	}

	public function safe_status() {
		$data = $this->read();
		return array(
			'connected'          => ! empty( $data['refresh_token'] ),
			'access_valid'       => $this->access_is_valid(),
			'refresh_valid'      => $this->refresh_is_valid(),
			'access_expires_at'  => isset( $data['access_expires_at'] ) ? (int) $data['access_expires_at'] : 0,
			'refresh_expires_at' => isset( $data['refresh_expires_at'] ) ? (int) $data['refresh_expires_at'] : 0,
			'updated_at'         => isset( $data['updated_at'] ) ? (int) $data['updated_at'] : 0,
		);
	}

	public function clear() {
		delete_option( self::OPTION_NAME );
	}

	private function refresh_expired( array $data ) {
		if ( empty( $data['refresh_expires_at'] ) ) {
			return true;
		}
		return (int) $data['refresh_expires_at'] <= time() + self::EXPIRY_SAFETY;
	}

	private function read() {
		$encrypted = get_option( self::OPTION_NAME, '' );
		if ( ! is_string( $encrypted ) || '' === $encrypted ) {
			return array();
		}
		$json = $this->decrypt( $encrypted );
		if ( '' === $json ) {
			return array();
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		// Tokens saved before 1.0.2 carry no site; the next refresh records it.
		if ( isset( $data['site'] ) && ! hash_equals( (string) $data['site'], self::current_site() ) ) {
			return array();
		}
		return $data;
	}

	/** The site URL as the OAuth broker registers it (home URL without trailing slash). */
	public static function current_site() {
		return untrailingslashit( home_url( '/' ) );
	}

	private function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' ) . '|bros-octopus-free-oauth', true );
	}

	private function encrypt( $plaintext ) {
		if ( function_exists( 'openssl_encrypt' ) ) {
			try { $iv = random_bytes( 12 ); } catch ( \Exception $e ) { return ''; }
			$tag = '';
			$ciphertext = openssl_encrypt( (string) $plaintext, 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, $iv, $tag );
			return false === $ciphertext ? '' : base64_encode( $iv . $tag . $ciphertext );
		}
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			try { $nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ); } catch ( \Exception $e ) { return ''; }
			return base64_encode( $nonce . sodium_crypto_secretbox( (string) $plaintext, $nonce, $this->key() ) );
		}
		return '';
	}

	private function decrypt( $payload ) {
		$binary = base64_decode( (string) $payload, true );
		if ( false === $binary ) { return ''; }
		if ( function_exists( 'openssl_decrypt' ) && strlen( $binary ) > 28 ) {
			$plain = openssl_decrypt( substr( $binary, 28 ), 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, substr( $binary, 0, 12 ), substr( $binary, 12, 16 ) );
			return false === $plain ? '' : (string) $plain;
		}
		if ( function_exists( 'sodium_crypto_secretbox_open' ) && strlen( $binary ) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			$plain = sodium_crypto_secretbox_open( substr( $binary, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $binary, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $this->key() );
			return false === $plain ? '' : (string) $plain;
		}
		return '';
	}
}
