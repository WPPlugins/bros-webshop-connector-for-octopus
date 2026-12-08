<?php

namespace Bros\OctopusWooFree\Octopus\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * BROS FIX: Octopus sessiecookie-persistentie.
 *
 * De Octopus REST-manual vereist dat sessiecookies die bij /authentication
 * worden gezet, bij vervolgcalls (connectDossier en verder) opnieuw worden
 * meegestuurd. WordPress' wp_remote_* is stateless en bewaart cookies niet
 * tussen aparte admin-post-requests. Deze jar bewaart de ontvangen cookies
 * versleuteld in een transient, met exact hetzelfde encryptie- en TTL-patroon
 * als EphemeralTokenStore, zodat de volgende request ze weer kan meesturen.
 *
 * Er worden uitsluitend naam/waarde-paren bewaard; nooit het volledige
 * Set-Cookie-attribuutveld. Waarden verlaten deze klasse alleen als
 * WP_Http_Cookie-objecten richting de HTTP-laag.
 */
final class SessionCookieJar {
	const TRANSIENT = 'bros_octopus_free_session_cookies';
	const TTL       = 30 * MINUTE_IN_SECONDS;

	/**
	 * Return the persisted cookies as an array of WP_Http_Cookie objects,
	 * ready to hand to wp_remote_request()'s 'cookies' argument.
	 *
	 * @return \WP_Http_Cookie[]
	 */
	public function to_request_cookies() {
		$pairs   = $this->read_pairs();
		$cookies = array();
		foreach ( $pairs as $name => $value ) {
			$cookies[] = new \WP_Http_Cookie(
				array(
					'name'  => (string) $name,
					'value' => (string) $value,
				)
			);
		}
		return $cookies;
	}

	/**
	 * Merge the Set-Cookie values from an Octopus response into the jar.
	 * Existing cookies with the same name are overwritten (last-write-wins),
	 * other cookies are preserved so the full session context survives.
	 *
	 * @param array|\WP_Error $response Raw wp_remote_request() response.
	 * @return bool Whether anything was stored.
	 */
	public function capture_from_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return false;
		}

		$cookies = wp_remote_retrieve_cookies( $response );
		if ( empty( $cookies ) || ! is_array( $cookies ) ) {
			return false;
		}

		$pairs = $this->read_pairs();
		$added = false;

		foreach ( $cookies as $cookie ) {
			if ( ! ( $cookie instanceof \WP_Http_Cookie ) ) {
				continue;
			}
			$name = (string) $cookie->name;
			if ( '' === $name ) {
				continue;
			}
			$pairs[ $name ] = (string) $cookie->value;
			$added          = true;
		}

		if ( ! $added ) {
			return false;
		}

		return $this->write_pairs( $pairs );
	}

	/**
	 * Redacted diagnostic snapshot: only cookie NAMES and whether a value is
	 * present. Never returns cookie values. Safe for logs and screenshots.
	 *
	 * @return array{count:int, names:string[]}
	 */
	public function safe_debug_snapshot() {
		$pairs = $this->read_pairs();
		return array(
			'count' => count( $pairs ),
			'names' => array_values( array_map( 'strval', array_keys( $pairs ) ) ),
		);
	}

	public function clear() {
		delete_transient( self::TRANSIENT );
	}

	/**
	 * @return array<string,string>
	 */
	private function read_pairs() {
		$encrypted = get_transient( self::TRANSIENT );
		if ( ! is_string( $encrypted ) || '' === $encrypted ) {
			return array();
		}

		$json = $this->decrypt( $encrypted );
		if ( '' === $json ) {
			return array();
		}

		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$pairs = array();
		foreach ( $decoded as $name => $value ) {
			if ( is_scalar( $value ) ) {
				$pairs[ (string) $name ] = (string) $value;
			}
		}
		return $pairs;
	}

	/**
	 * @param array<string,string> $pairs
	 */
	private function write_pairs( array $pairs ) {
		if ( empty( $pairs ) ) {
			$this->clear();
			return true;
		}

		$json = wp_json_encode( $pairs );
		if ( ! is_string( $json ) || '' === $json ) {
			return false;
		}

		$encrypted = $this->encrypt( $json );
		if ( '' === $encrypted ) {
			return false;
		}

		return set_transient( self::TRANSIENT, $encrypted, self::TTL );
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
