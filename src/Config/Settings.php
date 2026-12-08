<?php

namespace Bros\OctopusWooFree\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings {
	const OPTION_NAME = 'bros_octopus_free_settings';
	const TEST_RUNTIME_BUILD_OPTION = 'bros_octopus_free_test_runtime_build';

	public static function defaults() {
		return array(
			'outbound_delivery_enabled'      => false,
			'peppol_enabled'                 => false,
			'refund_enabled'                 => false,
			'oauth_enabled'                  => false,
			'test_order_processing_enabled'  => false,
			'test_bookthrough_enabled'       => false,
			'test_b2c_delivery_enabled'       => false,
			'test_peppol_delivery_enabled'    => false,
			'test_write_dossier_id'          => 0,
			'preferred_language'             => 'auto',
			'octopus_house_id'               => '',
			'octopus_username'               => '',
			'webshop_code'                    => '',
			'document_party_name'             => '',
		);
	}

	public static function seed() {
		$current = get_option( self::OPTION_NAME, false );

		if ( false === $current ) {
			add_option( self::OPTION_NAME, self::defaults(), '', false );
			return;
		}

		$current = is_array( $current ) ? $current : array();
		$merged  = wp_parse_args( $current, self::defaults() );

		if ( $merged !== $current ) {
			update_option( self::OPTION_NAME, $merged, false );
		}
	}

	public function reset_test_runtime_on_build_change( $build_version ) {
		// v0.5.2: build updates must not silently erase the administrator's
		// per-dossier runtime preferences. RuntimeGate still fails closed when the
		// selected dossier does not exactly match the explicitly armed dossier.
		$build_version = sanitize_text_field( (string) $build_version );
		if ( '' !== $build_version ) {
			update_option( self::TEST_RUNTIME_BUILD_OPTION, $build_version, false );
		}
	}


	/**
	 * Optional local Software House ID fallback.
	 *
	 * v0.5.19 FIX: the normal customer OAuth flow no longer requires this
	 * value. OAuth code exchange and refresh are handled by the central
	 * B.R.O.S. OAuth service. Keeping this resolver only preserves backwards
	 * compatibility for controlled test installs that explicitly define it.
	 */
	public function software_house_id() {
		if ( defined( 'BROS_OCTOPUS_FREE_SOFTWARE_HOUSE_ID' ) ) {
			$constant = sanitize_text_field( (string) BROS_OCTOPUS_FREE_SOFTWARE_HOUSE_ID );
			if ( '' !== $constant ) {
				return $constant;
			}
		}

		$filtered = sanitize_text_field( (string) apply_filters( 'bros_octopus_free_software_house_id', '' ) );
		if ( '' !== $filtered ) {
			return $filtered;
		}

		return sanitize_text_field( (string) $this->get( 'octopus_house_id', '' ) );
	}

	/**
	 * Short, stable webshop code used in external order references.
	 * Example: WC-BROS-47585 or WC-JANSSENS-1024.
	 */
	public function webshop_code() {
		$stored = strtoupper( sanitize_text_field( (string) $this->get( 'webshop_code', '' ) ) );
		$stored = preg_replace( '/[^A-Z0-9-]+/', '-', remove_accents( $stored ) );
		$stored = trim( (string) $stored, '-' );
		if ( '' !== $stored ) {
			return substr( $stored, 0, 24 );
		}

		$party = $this->document_party_name();
		$parts = preg_split( '/\s+/', trim( remove_accents( $party ) ) );
		$first = ! empty( $parts[0] ) ? strtoupper( (string) $parts[0] ) : 'SHOP';
		$first = preg_replace( '/[^A-Z0-9]+/', '', $first );
		return '' !== $first ? substr( $first, 0, 24 ) : 'SHOP';
	}

	/**
	 * Party name used in structured outbound document filenames and invoice mail.
	 */
	public function document_party_name() {
		$stored = sanitize_text_field( (string) $this->get( 'document_party_name', '' ) );
		if ( '' !== $stored ) {
			return substr( $stored, 0, 120 );
		}

		$site_name = sanitize_text_field( (string) get_bloginfo( 'name' ) );
		return '' !== $site_name ? substr( $site_name, 0, 120 ) : 'WooCommerce';
	}

	public function get_all() {
		$value = get_option( self::OPTION_NAME, array() );
		$value = is_array( $value ) ? $value : array();
		return wp_parse_args( $value, self::defaults() );
	}

	public function get( $key, $default = null ) {
		$all = $this->get_all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	public function set( $key, $value ) {
		$all         = $this->get_all();
		$all[ $key ] = $value;
		return update_option( self::OPTION_NAME, $all, false );
	}
}
