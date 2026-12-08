<?php

namespace Bros\OctopusWooFree\Octopus\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class EphemeralTokenStore {
	const AUTH_TRANSIENT    = 'bros_octopus_free_auth_token';
	const DOSSIER_TRANSIENT = 'bros_octopus_free_dossier_token';
	const TTL               = 30 * MINUTE_IN_SECONDS;

	public function put_auth_token( $token ) {
		return $this->put( self::AUTH_TRANSIENT, $token );
	}

	public function get_auth_token() {
		return $this->get( self::AUTH_TRANSIENT );
	}

	public function put_dossier_token( $token ) {
		return $this->put( self::DOSSIER_TRANSIENT, $token );
	}

	public function get_dossier_token() {
		return $this->get( self::DOSSIER_TRANSIENT );
	}

	public function clear_auth_token() {
		delete_transient( self::AUTH_TRANSIENT );
	}

	public function clear_dossier_token() {
		delete_transient( self::DOSSIER_TRANSIENT );
	}

	public function clear_all() {
		$this->clear_auth_token();
		$this->clear_dossier_token();
		// BROS FIX: bij een sessie-reset (401-herstel of handmatige reconnect)
		// mag geen verlopen Octopus-sessiecookie blijven staan; anders herstart
		// de nieuwe login met een stale cookie.
		( new SessionCookieJar() )->clear();
	}

	private function put( $name, $token ) {
		$token = (string) $token;
		if ( '' === $token ) {
			return false;
		}

		$encrypted = $this->encrypt( $token );
		if ( '' === $encrypted ) {
			return false;
		}

		return set_transient( $name, $encrypted, self::TTL );
	}

	private function get( $name ) {
		$encrypted = get_transient( $name );
		if ( ! is_string( $encrypted ) || '' === $encrypted ) {
			return '';
		}

		return $this->decrypt( $encrypted );
	}

	private function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' ), true );
	}

	private function encrypt( $plaintext ) {
		if ( function_exists( 'openssl_encrypt' ) ) {
			try {
				$iv = random_bytes( 12 );
			} catch ( \Exception $e ) {
				return '';
			}

			$tag        = '';
			$ciphertext = openssl_encrypt(
				(string) $plaintext,
				'aes-256-gcm',
				$this->key(),
				OPENSSL_RAW_DATA,
				$iv,
				$tag
			);

			if ( false === $ciphertext ) {
				return '';
			}

			return base64_encode( $iv . $tag . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext transport.
		}

		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			try {
				$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			} catch ( \Exception $e ) {
				return '';
			}

			$ciphertext = sodium_crypto_secretbox( (string) $plaintext, $nonce, $this->key() );
			return base64_encode( $nonce . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext transport.
		}

		return '';
	}

	private function decrypt( $payload ) {
		$binary = base64_decode( (string) $payload, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary ciphertext transport.
		if ( false === $binary ) {
			return '';
		}

		if ( function_exists( 'openssl_decrypt' ) && strlen( $binary ) > 28 ) {
			$iv         = substr( $binary, 0, 12 );
			$tag        = substr( $binary, 12, 16 );
			$ciphertext = substr( $binary, 28 );
			$plaintext  = openssl_decrypt(
				$ciphertext,
				'aes-256-gcm',
				$this->key(),
				OPENSSL_RAW_DATA,
				$iv,
				$tag
			);

			return false === $plaintext ? '' : (string) $plaintext;
		}

		if ( function_exists( 'sodium_crypto_secretbox_open' ) && strlen( $binary ) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			$nonce      = substr( $binary, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$ciphertext = substr( $binary, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$plaintext  = sodium_crypto_secretbox_open( $ciphertext, $nonce, $this->key() );
			return false === $plaintext ? '' : (string) $plaintext;
		}

		return '';
	}
}
