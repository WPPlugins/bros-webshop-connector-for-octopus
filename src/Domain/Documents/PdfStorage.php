<?php

namespace Bros\OctopusWooFree\Domain\Documents;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Secure local storage for Octopus PDFs.
 *
 * Since 1.0.6 every PDF is stored only in the WordPress uploads directory,
 * resolved at runtime with wp_upload_dir(), in a folder named after the plugin
 * slug. Files get a random name and contain only authenticated ciphertext
 * (AES-256-GCM, or libsodium secretbox when OpenSSL is unavailable), so a
 * direct web request can never return a readable invoice, even on servers that
 * ignore the deny files.
 *
 * Encryption key: a random 256-bit key created once and kept in a
 * non-autoloaded option. It does not depend on the WordPress salts, so a salt
 * change does not lock the stored invoices. Files written by 1.0.5 and earlier
 * with the salt-derived key stay readable through a second decryption attempt.
 *
 * Earlier versions could keep PDFs in a private folder outside the webroot or
 * in an encrypted uploads folder with another name. Those files stay readable
 * and are copied into the new storage by migrate_legacy_file(); the originals
 * are never deleted automatically.
 *
 * Downloads always go through SecurePdfController; no direct public PDF URL
 * is exposed by this class.
 */
final class PdfStorage {
	const STORAGE_FOLDER   = 'bros-webshop-connector-for-octopus';
	const TEMP_PREFIX      = 'tmp-';
	const TEMP_MAX_AGE     = 3600;
	const KEY_OPTION       = 'bros_octopus_free_pdf_key';
	const OPENSSL_MAGIC    = 'BROSENC2O';
	const SODIUM_MAGIC     = 'BROSENC2S';
	const LEGACY_OPENSSL   = 'BROSENC1O';
	const LEGACY_SODIUM    = 'BROSENC1S';
	const LEGACY_FOLDER_RE = '/^\.bros-octopus-free-(private|encrypted)-[0-9a-f]{16}$/';

	public function store( $filename, $pdf_binary ) {
		$display_name = sanitize_file_name( (string) $filename );
		$pdf_binary   = (string) $pdf_binary;

		if ( '' === $display_name || ! $this->is_pdf_binary( $pdf_binary ) ) {
			return array( 'ok' => false, 'message' => __( 'De ontvangen PDF is ongeldig en werd niet opgeslagen.', 'bros-webshop-connector-for-octopus' ) );
		}

		$directory = $this->ensure_storage_directory();
		if ( '' === $directory ) {
			return array( 'ok' => false, 'message' => __( 'Er is geen schrijfbare beveiligde opslag beschikbaar. De PDF is niet opgeslagen.', 'bros-webshop-connector-for-octopus' ) );
		}

		$encrypted = $this->encrypt_pdf( $pdf_binary );
		if ( '' === $encrypted ) {
			return array( 'ok' => false, 'message' => __( 'De PDF kon niet veilig worden versleuteld voor lokale opslag.', 'bros-webshop-connector-for-octopus' ) );
		}

		$path = trailingslashit( $directory ) . $this->random_token( 16 ) . '.brosenc';
		if ( ! $this->is_storage_path( $path ) ) {
			return array( 'ok' => false, 'message' => __( 'De beveiligde fallback-opslag heeft het doelpad geweigerd.', 'bros-webshop-connector-for-octopus' ) );
		}

		$written = @file_put_contents( $path, $encrypted, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Runtime order processing writes into its own protected uploads folder without a WP_Filesystem credential prompt.
		if ( false === $written || (int) $written !== strlen( $encrypted ) ) {
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
			return array( 'ok' => false, 'message' => __( 'Het versleutelde PDF-bestand kon niet volledig worden opgeslagen.', 'bros-webshop-connector-for-octopus' ) );
		}

		@chmod( $path, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce private encrypted-file permissions; WP_Filesystem cannot guarantee 0600 here.

		return array(
			'ok'       => true,
			'filename' => $display_name,
			'path'     => wp_normalize_path( $path ),
			'url'      => '',
			'mode'     => 'encrypted',
		);
	}

	/**
	 * Read a stored document and return plaintext PDF bytes only after the
	 * storage boundary has been validated.
	 */
	public function read( $path ) {
		$path = wp_normalize_path( (string) $path );
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return '';
		}

		$kind = $this->is_storage_path( $path ) ? 'storage' : $this->legacy_protected_kind( $path );
		if ( '' === $kind ) {
			return '';
		}

		$payload = @file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local private file, not a remote URL.
		if ( false === $payload || '' === $payload ) {
			return '';
		}

		if ( 'private' === $kind ) {
			// Plaintext PDF written by 1.0.5 or earlier outside the webroot.
			return $this->is_pdf_binary( $payload ) ? (string) $payload : '';
		}

		$pdf = $this->decrypt_pdf( (string) $payload );
		return $this->is_pdf_binary( $pdf ) ? $pdf : '';
	}

	/**
	 * Bring one older document into the current storage.
	 *
	 * - Protected B.R.O.S. files from 1.0.5 and earlier (private folder outside
	 *   the webroot, or the earlier encrypted uploads folder): copy, encrypt,
	 *   read back and compare. The original is never deleted.
	 * - A legacy v0.6.7 public PDF in uploads: same verified copy; the publicly
	 *   reachable original is then deleted, as since 0.6.8, so no readable
	 *   invoice stays behind at a public URL.
	 */
	public function migrate_legacy_file( $legacy_path, $display_name = '' ) {
		$legacy_path = wp_normalize_path( (string) $legacy_path );
		if ( '' === $legacy_path || ! is_file( $legacy_path ) || ! is_readable( $legacy_path ) ) {
			return array( 'ok' => false, 'message' => 'legacy_not_readable' );
		}

		$name = '' !== (string) $display_name ? sanitize_file_name( $display_name ) : sanitize_file_name( basename( $legacy_path ) );

		if ( $this->is_storage_path( $legacy_path ) ) {
			if ( '' === $this->read( $legacy_path ) ) {
				return array( 'ok' => false, 'message' => 'protected_file_not_readable' );
			}
			return array(
				'ok'       => true,
				'filename' => $name,
				'path'     => $legacy_path,
				'url'      => '',
			);
		}

		$protected_kind = $this->legacy_protected_kind( $legacy_path );
		if ( '' !== $protected_kind ) {
			$binary = $this->read( $legacy_path );
		} elseif ( $this->is_inside_uploads( $legacy_path ) ) {
			$binary = @file_get_contents( $legacy_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local legacy upload, not a remote URL.
		} else {
			return array( 'ok' => false, 'message' => 'legacy_path_not_allowed' );
		}

		if ( ! is_string( $binary ) || ! $this->is_pdf_binary( $binary ) ) {
			return array( 'ok' => false, 'message' => 'legacy_invalid_pdf' );
		}

		$stored = $this->store( $name, $binary );
		if ( empty( $stored['ok'] ) || empty( $stored['path'] ) ) {
			return $stored;
		}

		$read_back = $this->read( $stored['path'] );
		if ( '' === $read_back || ! hash_equals( hash( 'sha256', (string) $binary ), hash( 'sha256', $read_back ) ) ) {
			wp_delete_file( $stored['path'] );
			return array( 'ok' => false, 'message' => 'legacy_copy_verification_failed' );
		}

		if ( '' === $protected_kind ) {
			wp_delete_file( $legacy_path );
		}

		return $stored;
	}

	/**
	 * True when the document is protected from direct plaintext web access in
	 * the current storage. Older protected locations return false here, so the
	 * existing migration routes copy them into the current storage.
	 */
	public function is_private_path( $path ) {
		return $this->is_storage_path( $path );
	}

	public function security_status() {
		$directory = $this->ensure_storage_directory();
		if ( '' !== $directory && '' !== $this->data_key() ) {
			return array(
				'ok'      => true,
				'path'    => $directory,
				'mode'    => 'encrypted',
				'message' => __( 'Factuur-PDF’s worden versleuteld opgeslagen in de uploadmap van WordPress en alleen na PHP-autorisatie ontsleuteld.', 'bros-webshop-connector-for-octopus' ),
			);
		}

		return array(
			'ok'      => false,
			'path'    => '',
			'mode'    => 'unavailable',
			'message' => __( 'Geen schrijfbare beveiligde PDF-opslag gevonden.', 'bros-webshop-connector-for-octopus' ),
		);
	}

	public function private_directory() {
		return $this->ensure_storage_directory();
	}

	/**
	 * Fresh, randomly named folder inside the protected storage, for a short-lived
	 * plaintext mail attachment. Leftovers older than one hour (for example after
	 * a fatal error during sending) are removed first.
	 */
	public function create_temporary_directory() {
		$directory = $this->ensure_storage_directory();
		if ( '' === $directory ) {
			return '';
		}

		$this->remove_stale_temporary_directories( $directory );

		$temp = trailingslashit( $directory ) . self::TEMP_PREFIX . $this->random_token( 12 );
		if ( ! wp_mkdir_p( $temp ) ) {
			return '';
		}
		@chmod( $temp, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce private temporary-directory permissions; WP_Filesystem cannot guarantee 0700 here.
		$this->write_defence_in_depth_files( $temp );
		return wp_normalize_path( $temp );
	}

	/** Remove one temporary folder created by create_temporary_directory(), with its files. */
	public function remove_temporary_directory( $temp ) {
		$temp = untrailingslashit( wp_normalize_path( (string) $temp ) );
		if ( ! $this->is_temporary_directory( $temp ) ) {
			return;
		}

		$entries = scandir( $temp );
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$file = $temp . '/' . $entry;
			if ( is_file( $file ) && ! is_link( $file ) ) {
				wp_delete_file( $file );
			}
		}
		@rmdir( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes the plugin's own empty temporary folder.
	}

	private function remove_stale_temporary_directories( $directory ) {
		$entries = scandir( $directory );
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( 0 !== strpos( $entry, self::TEMP_PREFIX ) ) {
				continue;
			}
			$temp     = untrailingslashit( wp_normalize_path( $directory ) ) . '/' . $entry;
			$modified = @filemtime( $temp );
			if ( is_dir( $temp ) && false !== $modified && ( time() - (int) $modified ) > self::TEMP_MAX_AGE ) {
				$this->remove_temporary_directory( $temp );
			}
		}
	}

	private function is_temporary_directory( $temp ) {
		$base = $this->storage_directory_candidate();
		if ( '' === $base || '' === $temp || ! is_dir( $temp ) || is_link( $temp ) ) {
			return false;
		}
		return untrailingslashit( wp_normalize_path( $base ) ) === wp_normalize_path( dirname( $temp ) )
			&& 1 === preg_match( '/^' . preg_quote( self::TEMP_PREFIX, '/' ) . '[0-9a-f]{24}$/', basename( $temp ) );
	}

	private function ensure_storage_directory() {
		if ( ! $this->encryption_supported() ) {
			return '';
		}

		$directory = $this->storage_directory_candidate();
		if ( '' === $directory ) {
			return '';
		}
		if ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Runtime order processing needs a direct local writability check without a WP_Filesystem credential prompt.
		if ( ! is_dir( $directory ) || ! is_writable( $directory ) ) {
			return '';
		}
		if ( ! $this->write_probe( $directory ) ) {
			return '';
		}

		@chmod( $directory, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce private storage-directory permissions; WP_Filesystem cannot guarantee 0700 here.
		$this->write_defence_in_depth_files( $directory );
		return wp_normalize_path( $directory );
	}

	private function storage_directory_candidate() {
		$base = $this->uploads_basedir();
		if ( '' === $base ) {
			return '';
		}
		return untrailingslashit( $base ) . '/' . self::STORAGE_FOLDER;
	}

	private function uploads_basedir() {
		$uploads = wp_upload_dir( null, false );
		$base    = is_array( $uploads ) && empty( $uploads['error'] ) && ! empty( $uploads['basedir'] )
			? (string) $uploads['basedir']
			: '';
		if ( '' === $base ) {
			return '';
		}
		$real = realpath( $base );
		return untrailingslashit( wp_normalize_path( false !== $real ? $real : $base ) );
	}

	private function is_storage_path( $path ) {
		$base = $this->storage_directory_candidate();
		return '' !== $base && $this->is_inside( $path, $base );
	}

	private function is_inside_uploads( $path ) {
		$base = $this->uploads_basedir();
		return '' !== $base && $this->is_inside( $path, $base );
	}

	/** Path containment check that also resolves symbolic links of existing paths. */
	private function is_inside( $path, $base ) {
		$path = wp_normalize_path( (string) $path );
		if ( '' === $path || false !== strpos( $path, '/../' ) || false !== strpos( $path, '/./' ) ) {
			return false;
		}
		$real_dir = realpath( dirname( $path ) );
		if ( false !== $real_dir ) {
			$path = trailingslashit( wp_normalize_path( $real_dir ) ) . basename( $path );
		}
		return 0 === strpos( $path, trailingslashit( wp_normalize_path( $base ) ) );
	}

	/**
	 * Recognise a document written by 1.0.5 or earlier to its own protected
	 * folder. Returns 'private' (plaintext outside the webroot), 'encrypted'
	 * (earlier encrypted uploads folder) or '' when the path is not one of them.
	 * The path itself comes from order meta written by this plugin.
	 */
	private function legacy_protected_kind( $path ) {
		$path = wp_normalize_path( (string) $path );
		if ( '' === $path || ! is_file( $path ) || is_link( $path ) ) {
			return '';
		}
		$real_dir = realpath( dirname( $path ) );
		if ( false === $real_dir ) {
			return '';
		}
		$real_dir = untrailingslashit( wp_normalize_path( $real_dir ) );

		$custom = $this->legacy_custom_directory();
		if ( '' !== $custom && $real_dir === $custom ) {
			return 'private';
		}

		if ( 1 !== preg_match( self::LEGACY_FOLDER_RE, basename( $real_dir ), $match ) ) {
			return '';
		}
		return 'private' === $match[1] ? 'private' : 'encrypted';
	}

	/** Private folder that an administrator could configure in 1.0.5 and earlier (read-only since 1.0.6). */
	private function legacy_custom_directory() {
		$custom = defined( 'BROS_OCTOPUS_FREE_PRIVATE_STORAGE_DIR' ) ? trim( (string) BROS_OCTOPUS_FREE_PRIVATE_STORAGE_DIR ) : '';
		if ( '' === $custom ) {
			return '';
		}
		$real = realpath( $custom );
		return false !== $real ? untrailingslashit( wp_normalize_path( $real ) ) : '';
	}

	private function write_probe( $directory ) {
		$probe   = trailingslashit( $directory ) . '.bros-write-' . $this->random_token( 8 );
		$written = @file_put_contents( $probe, 'ok', LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writability probe in the plugin's own uploads folder.
		if ( is_file( $probe ) ) {
			wp_delete_file( $probe );
		}
		return 2 === $written;
	}

	private function write_defence_in_depth_files( $directory ) {
		$files = array(
			'index.php'  => "<?php\nhttp_response_code(404);\nexit;\n",
			'.htaccess'  => "Require all denied\nDeny from all\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?><configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>",
		);

		foreach ( $files as $name => $contents ) {
			$path = trailingslashit( $directory ) . $name;
			if ( ! file_exists( $path ) ) {
				@file_put_contents( $path, $contents, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Deny rules for the plugin's own uploads folder.
				@chmod( $path, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce private defence-file permissions; WP_Filesystem cannot guarantee 0600 here.
			}
		}
	}

	private function random_token( $bytes ) {
		try {
			return bin2hex( random_bytes( (int) $bytes ) );
		} catch ( \Exception $e ) {
			$token = '';
			while ( strlen( $token ) < 2 * (int) $bytes ) {
				$token .= hash( 'sha256', wp_generate_password( 64, true, true ) . microtime() );
			}
			return substr( $token, 0, 2 * (int) $bytes );
		}
	}

	private function encryption_supported() {
		return ( function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_decrypt' ) )
			|| ( function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' ) );
	}

	/**
	 * Random 256-bit data key, created once and kept in a non-autoloaded option.
	 * An existing value is never overwritten; when it is unusable, '' is
	 * returned and nothing new is encrypted.
	 */
	private function data_key() {
		$stored = get_option( self::KEY_OPTION, '' );
		$key    = $this->decode_key( $stored );
		if ( '' !== $key ) {
			return $key;
		}
		if ( '' !== (string) $stored ) {
			return '';
		}

		try {
			$fresh = random_bytes( 32 );
		} catch ( \Exception $e ) {
			return '';
		}
		add_option( self::KEY_OPTION, bin2hex( $fresh ), '', false );

		return $this->decode_key( get_option( self::KEY_OPTION, '' ) );
	}

	private function decode_key( $stored ) {
		$stored = is_string( $stored ) ? $stored : '';
		if ( 64 !== strlen( $stored ) || ! ctype_xdigit( $stored ) ) {
			return '';
		}
		$key = hex2bin( $stored );
		return is_string( $key ) && 32 === strlen( $key ) ? $key : '';
	}

	/** Key used by 1.0.5 and earlier; only for reading files written by those versions. */
	private function legacy_encryption_key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' ) . '|bros-octopus-free-pdf', true );
	}

	private function encrypt_pdf( $plaintext ) {
		$plaintext = (string) $plaintext;
		$key       = $this->data_key();
		if ( '' === $key || ! $this->is_pdf_binary( $plaintext ) ) {
			return '';
		}

		if ( function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_decrypt' ) ) {
			try {
				$iv = random_bytes( 12 );
			} catch ( \Exception $e ) {
				return '';
			}
			$tag        = '';
			$ciphertext = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			if ( false === $ciphertext || 16 !== strlen( $tag ) ) {
				return '';
			}
			return self::OPENSSL_MAGIC . $iv . $tag . $ciphertext;
		}

		if ( function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			try {
				$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			} catch ( \Exception $e ) {
				return '';
			}
			return self::SODIUM_MAGIC . $nonce . sodium_crypto_secretbox( $plaintext, $nonce, $key );
		}

		return '';
	}

	private function decrypt_pdf( $payload ) {
		$payload = (string) $payload;

		if ( 0 === strpos( $payload, self::OPENSSL_MAGIC ) ) {
			return $this->decrypt_openssl( substr( $payload, strlen( self::OPENSSL_MAGIC ) ), $this->data_key() );
		}
		if ( 0 === strpos( $payload, self::SODIUM_MAGIC ) ) {
			return $this->decrypt_sodium( substr( $payload, strlen( self::SODIUM_MAGIC ) ), $this->data_key() );
		}
		if ( 0 === strpos( $payload, self::LEGACY_OPENSSL ) ) {
			return $this->decrypt_openssl( substr( $payload, strlen( self::LEGACY_OPENSSL ) ), $this->legacy_encryption_key() );
		}
		if ( 0 === strpos( $payload, self::LEGACY_SODIUM ) ) {
			return $this->decrypt_sodium( substr( $payload, strlen( self::LEGACY_SODIUM ) ), $this->legacy_encryption_key() );
		}

		return '';
	}

	private function decrypt_openssl( $body, $key ) {
		if ( '' === $key || ! function_exists( 'openssl_decrypt' ) || strlen( $body ) <= 28 ) {
			return '';
		}
		$iv         = substr( $body, 0, 12 );
		$tag        = substr( $body, 12, 16 );
		$ciphertext = substr( $body, 28 );
		$plaintext  = openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		return false === $plaintext ? '' : (string) $plaintext;
	}

	private function decrypt_sodium( $body, $key ) {
		if ( '' === $key || ! function_exists( 'sodium_crypto_secretbox_open' ) || strlen( $body ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce      = substr( $body, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$ciphertext = substr( $body, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plaintext  = sodium_crypto_secretbox_open( $ciphertext, $nonce, $key );
		return false === $plaintext ? '' : (string) $plaintext;
	}

	private function is_pdf_binary( $binary ) {
		return is_string( $binary ) && strlen( $binary ) >= 5 && 0 === strncmp( $binary, '%PDF-', 5 );
	}
}
