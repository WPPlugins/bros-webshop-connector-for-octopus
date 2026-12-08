<?php

namespace Bros\OctopusWooFree\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Connector interface language preference.
 *
 * 1.0.37-test: "auto" follows the current WordPress user locale. A manual
 * NL/FR/EN/DE override remains available. Language selection is presentation
 * only and is never used by tax, customer-country or accounting routing.
 */
final class LanguagePreference {
	const USER_META_KEY          = 'bros_octopus_free_preferred_language';
	const AUTO_MIGRATION_META_KEY = 'bros_octopus_free_language_auto_migrated_1037';
	const TEXT_DOMAIN            = 'bros-webshop-connector-for-octopus';

	/** @var Settings */
	private $settings;

	/** @var array<string,array>|null */
	private static $catalogs = null;

	/** @var array<string,string> */
	private static $stored_translation_cache = array();

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	public static function allowed() {
		$options = array(
			'auto' => array( 'locale' => '' ),
			'nl'   => array( 'locale' => 'nl_NL' ),
			'fr'   => array( 'locale' => 'fr_FR' ),
			'en'   => array( 'locale' => 'en_GB' ),
			'de'   => array( 'locale' => 'de_DE' ),
		);
		return apply_filters( 'bros_octopus_free_language_options', $options );
	}

	public static function label( $key ) {
		switch ( self::normalize( $key ) ) {
			case 'auto':
				return __( 'Automatisch (WordPress)', 'bros-webshop-connector-for-octopus' );
			case 'fr':
				return 'Français';
			case 'en':
				return 'English';
			case 'de':
				return 'Deutsch';
			case 'nl':
			default:
				return 'Nederlands';
		}
	}

	/**
	 * 1.0.37-test migration: follow the WordPress user language by default.
	 * Legacy explicit language values came from the older connector selector and
	 * are migrated to AUTO exactly once per administrator. After that migration,
	 * any manual NL/FR/EN/DE choice is preserved as an intentional override.
	 */
	public function migrate_legacy_preference() {
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			$migrated = 'yes' === (string) get_user_meta( $user_id, self::AUTO_MIGRATION_META_KEY, true );
			$saved    = sanitize_key( (string) get_user_meta( $user_id, self::USER_META_KEY, true ) );

			if ( ! $migrated ) {
				update_user_meta( $user_id, self::USER_META_KEY, 'auto' );
				update_user_meta( $user_id, self::AUTO_MIGRATION_META_KEY, 'yes' );
			} elseif ( '' === $saved || ! isset( self::allowed()[ $saved ] ) ) {
				update_user_meta( $user_id, self::USER_META_KEY, 'auto' );
			}
		}

		$this->settings->set( 'preferred_language', self::current_key() );
	}

	public function register() {
		add_filter( 'plugin_locale', array( $this, 'filter_plugin_locale' ), 10, 2 );
		add_filter( 'gettext', array( $this, 'filter_gettext' ), 10, 3 );
		add_filter( 'gettext_with_context', array( $this, 'filter_gettext_with_context' ), 10, 4 );
		add_filter( 'ngettext', array( $this, 'filter_ngettext' ), 10, 5 );
		add_filter( 'ngettext_with_context', array( $this, 'filter_ngettext_with_context' ), 10, 6 );
		add_action( 'admin_post_bros_octopus_free_change_language', array( $this, 'handle_change_language' ) );
	}

	public function filter_plugin_locale( $locale, $domain ) {
		if ( self::TEXT_DOMAIN !== (string) $domain ) {
			return $locale;
		}
		return $this->resolved_locale();
	}

	/** Connector-owned fallback catalogs, scoped to this text domain only. */
	public function filter_gettext( $translation, $text, $domain ) {
		if ( self::TEXT_DOMAIN !== (string) $domain ) {
			return $translation;
		}

		$key = self::effective_key();
		if ( 'nl' === $key ) {
			return $translation;
		}

		$catalog = self::catalog( $key );
		return isset( $catalog[ $text ] ) ? (string) $catalog[ $text ] : $translation;
	}

	public function filter_gettext_with_context( $translation, $text, $context, $domain ) {
		return $this->filter_gettext( $translation, $text, $domain );
	}

	/** Connector-owned plural fallback, scoped to this text domain only. */
	public function filter_ngettext( $translation, $single, $plural, $number, $domain ) {
		if ( self::TEXT_DOMAIN !== (string) $domain ) {
			return $translation;
		}

		$key = self::effective_key();
		if ( 'nl' === $key ) {
			return $translation;
		}

		$catalog = self::catalog( $key );
		$source  = 1 === (int) $number ? (string) $single : (string) $plural;
		return isset( $catalog[ $source ] ) ? (string) $catalog[ $source ] : $translation;
	}

	public function filter_ngettext_with_context( $translation, $single, $plural, $number, $context, $domain ) {
		return $this->filter_ngettext( $translation, $single, $plural, $number, $domain );
	}

	private static function catalog( $key ) {
		if ( null === self::$catalogs ) {
			self::$catalogs = array();
		}
		$key = self::normalize_explicit( $key );
		if ( isset( self::$catalogs[ $key ] ) ) {
			return self::$catalogs[ $key ];
		}
		$allowed = self::allowed();
		$locale  = isset( $allowed[ $key ]['locale'] ) ? (string) $allowed[ $key ]['locale'] : '';
		$path    = '' !== $locale ? trailingslashit( BROS_OCTOPUS_FREE_DIR ) . 'languages/' . $locale . '.php' : '';
		$catalog = $path && is_readable( $path ) ? require $path : array();
		self::$catalogs[ $key ] = is_array( $catalog ) ? $catalog : array();
		return self::$catalogs[ $key ];
	}

	public function handle_change_language() {
		if ( ! current_user_can( 'manage_bros_connector_free' ) ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten voor deze actie.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'bros_octopus_free_change_language', 'bros_octopus_free_language_nonce' );

		$language = isset( $_POST['preferred_language'] ) ? self::normalize( sanitize_key( wp_unslash( $_POST['preferred_language'] ) ) ) : 'auto';
		$user_id  = get_current_user_id();
		if ( $user_id > 0 ) {
			update_user_meta( $user_id, self::USER_META_KEY, $language );
			update_user_meta( $user_id, self::AUTO_MIGRATION_META_KEY, 'yes' );
		}
		$this->settings->set( 'preferred_language', $language );

		$referer = wp_get_referer();
		$target  = $referer && false !== strpos( $referer, admin_url() ) ? $referer : admin_url( 'admin.php?page=bros-octopus-free-connector' );
		wp_safe_redirect( $target );
		exit;
	}

	/** Stored preference: auto or an explicit supported language. */
	public static function current_key() {
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			$saved = get_user_meta( $user_id, self::USER_META_KEY, true );
			if ( '' !== (string) $saved ) {
				return self::normalize( $saved );
			}
		}
		return 'auto';
	}

	/** Effective presentation language after resolving the WordPress locale. */
	public static function effective_key( $preference = null ) {
		$preference = null === $preference ? self::current_key() : self::normalize( $preference );
		if ( 'auto' !== $preference ) {
			return self::normalize_explicit( $preference );
		}

		$locale  = '';
		$user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		if ( $user_id > 0 && function_exists( 'get_user_locale' ) ) {
			$locale = (string) get_user_locale( $user_id );
		}
		if ( '' === $locale && function_exists( 'determine_locale' ) ) {
			$locale = (string) determine_locale();
		}
		if ( '' === $locale && function_exists( 'get_locale' ) ) {
			$locale = (string) get_locale();
		}

		$prefix = strtolower( substr( str_replace( '-', '_', $locale ), 0, 2 ) );
		return in_array( $prefix, array( 'nl', 'fr', 'en', 'de' ), true ) ? $prefix : 'nl';
	}

	public function resolved_locale() {
		$key     = self::effective_key();
		$allowed = self::allowed();
		if ( ! empty( $allowed[ $key ]['locale'] ) ) {
			return (string) $allowed[ $key ]['locale'];
		}
		return 'nl_NL';
	}

	public static function normalize( $language ) {
		$language = sanitize_key( (string) $language );
		$allowed  = self::allowed();
		return isset( $allowed[ $language ] ) ? $language : 'auto';
	}

	private static function normalize_explicit( $language ) {
		$language = sanitize_key( (string) $language );
		return in_array( $language, array( 'nl', 'fr', 'en', 'de' ), true ) ? $language : 'nl';
	}

	/**
	 * Translate a connector-owned sentence that was persisted in order meta by
	 * an older/current build. This prevents a status written while the UI was NL
	 * from remaining Dutch after the administrator switches to DE/FR/EN.
	 * Unknown/API-provided text is returned unchanged.
	 */
	public static function translate_stored_text( $text ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return '';
		}

		$target_key = self::effective_key();
		$cache_key  = $target_key . '|' . md5( $text );
		if ( isset( self::$stored_translation_cache[ $cache_key ] ) ) {
			return self::$stored_translation_cache[ $cache_key ];
		}

		$catalogs = array(
			'nl' => array(),
			'fr' => self::catalog( 'fr' ),
			'en' => self::catalog( 'en' ),
			'de' => self::catalog( 'de' ),
		);

		$sources = array();
		foreach ( array( 'fr', 'en', 'de' ) as $key ) {
			$sources += array_fill_keys( array_keys( $catalogs[ $key ] ), true );
		}

		foreach ( array_keys( $sources ) as $source ) {
			$candidates = array( (string) $source );
			foreach ( array( 'fr', 'en', 'de' ) as $key ) {
				if ( isset( $catalogs[ $key ][ $source ] ) ) {
					$candidates[] = (string) $catalogs[ $key ][ $source ];
				}
			}

			$target = 'nl' === $target_key
				? (string) $source
				: ( isset( $catalogs[ $target_key ][ $source ] ) ? (string) $catalogs[ $target_key ][ $source ] : (string) $source );

			if ( in_array( $text, $candidates, true ) ) {
				self::$stored_translation_cache[ $cache_key ] = $target;
				return $target;
			}

			// Persisted messages can contain sprintf values (order number, journal,
			// support code, amount, ...). Reconstruct those values from any known
			// language template and apply them to the target-language template.
			foreach ( $candidates as $candidate ) {
				$formatted = self::translate_formatted_stored_text( $text, $candidate, $target );
				if ( null !== $formatted ) {
					self::$stored_translation_cache[ $cache_key ] = $formatted;
					return $formatted;
				}
			}
		}

		self::$stored_translation_cache[ $cache_key ] = $text;
		return $text;
	}

	/**
	 * Translate one already-formatted connector sentence. Returns null when the
	 * supplied text does not match the template. External/API messages are never
	 * guessed or machine-translated.
	 */
	private static function translate_formatted_stored_text( $text, $template, $target_template ) {
		$template = (string) $template;
		if ( false === strpos( $template, '%' ) ) {
			return null;
		}

		$placeholder_pattern = '/%(?:(\\d+)\\$)?[-+0-9.]*[bcdeEfFgGosuxX]/';
		$matches = array();
		if ( ! preg_match_all( $placeholder_pattern, $template, $matches, PREG_OFFSET_CAPTURE ) || empty( $matches[0] ) ) {
			return null;
		}

		$regex          = '~^';
		$cursor         = 0;
		$next_arg_index = 0;
		$capture_map    = array();
		$capture_index  = 1;

		foreach ( $matches[0] as $index => $match ) {
			$placeholder = (string) $match[0];
			$offset      = (int) $match[1];
			$literal     = substr( $template, $cursor, $offset - $cursor );
			$literal     = str_replace( '%%', '%', $literal );
			$regex      .= preg_quote( $literal, '~' );

			$type   = substr( $placeholder, -1 );
			$regex .= in_array( $type, array( 'd', 'i', 'u' ), true ) ? '(-?[0-9]+)' : '(.+?)';

			$explicit_position = isset( $matches[1][ $index ][0] ) ? (string) $matches[1][ $index ][0] : '';
			$arg_index = '' !== $explicit_position ? max( 0, (int) $explicit_position - 1 ) : $next_arg_index++;
			$capture_map[ $capture_index++ ] = $arg_index;
			$cursor = $offset + strlen( $placeholder );
		}

		$tail   = str_replace( '%%', '%', substr( $template, $cursor ) );
		$regex .= preg_quote( $tail, '~' ) . '$~us';
		$values = array();
		if ( 1 !== preg_match( $regex, (string) $text, $values ) ) {
			return null;
		}

		$args = array();
		foreach ( $capture_map as $capture => $arg_index ) {
			$args[ $arg_index ] = isset( $values[ $capture ] ) ? (string) $values[ $capture ] : '';
		}
		if ( empty( $args ) ) {
			return null;
		}
		ksort( $args );
		$max_index = max( array_keys( $args ) );
		for ( $i = 0; $i <= $max_index; $i++ ) {
			if ( ! array_key_exists( $i, $args ) ) {
				$args[ $i ] = '';
			}
		}
		ksort( $args );

		try {
			return vsprintf( (string) $target_template, array_values( $args ) );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

}
