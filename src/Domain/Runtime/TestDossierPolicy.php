<?php

namespace Bros\OctopusWooFree\Domain\Runtime;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Controlled-write dossier policy.
 *
 * 20704 and 117333 remain pre-approved development/acceptance dossiers.
 * From v0.5.6 onward, any dossier returned by the authenticated Octopus
 * account may also be used after the administrator has completed the wizard
 * for that dossier and explicitly armed order processing for it.
 *
 * Only one dossier is globally active for writes at a time. Other dossier
 * profiles may remain stored and can be re-selected later.
 */
final class TestDossierPolicy {
	const DEMO_DOSSIER_ID       = 20704;
	const ACCEPTANCE_DOSSIER_ID = 117333;

	public static function allowed_ids() {
		return array(
			self::DEMO_DOSSIER_ID,
			self::ACCEPTANCE_DOSSIER_ID,
		);
	}

	/** Pre-approved internal test/acceptance dossiers. */
	public static function is_preapproved( $dossier_id ) {
		return in_array( absint( $dossier_id ), self::allowed_ids(), true );
	}

	/** Any real Octopus dossier id can be explicitly bound after setup. */
	public static function can_be_bound( $dossier_id ) {
		return absint( $dossier_id ) > 0;
	}

	/**
	 * Low-level defense-in-depth check for actual writes.
	 *
	 * Pre-approved dossiers are allowed by policy, but RuntimeGate still requires
	 * the exact selected + armed dossier. Other dossiers are allowed only when
	 * their per-dossier profile contains an explicit write authorization and the
	 * global runtime is armed for that same dossier.
	 */
	public static function is_allowed( $dossier_id ) {
		$dossier_id = absint( $dossier_id );
		if ( $dossier_id <= 0 ) {
			return false;
		}

		if ( self::is_preapproved( $dossier_id ) ) {
			return true;
		}

		$settings = get_option( 'bros_octopus_free_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
		if (
			empty( $settings['test_order_processing_enabled'] )
			|| absint( isset( $settings['test_write_dossier_id'] ) ? $settings['test_write_dossier_id'] : 0 ) !== $dossier_id
		) {
			return false;
		}

		$profiles = get_option( 'bros_octopus_free_dossier_profiles', array() );
		$profiles = is_array( $profiles ) ? $profiles : array();
		$key      = (string) $dossier_id;
		$profile  = isset( $profiles[ $key ] ) && is_array( $profiles[ $key ] ) ? $profiles[ $key ] : array();
		$runtime  = isset( $profile['test_runtime'] ) && is_array( $profile['test_runtime'] ) ? $profile['test_runtime'] : array();

		return ! empty( $runtime['order_processing'] ) && ! empty( $runtime['write_authorized'] );
	}

	public static function is_demo( $dossier_id ) {
		return self::DEMO_DOSSIER_ID === absint( $dossier_id );
	}

	public static function is_acceptance( $dossier_id ) {
		return self::ACCEPTANCE_DOSSIER_ID === absint( $dossier_id );
	}

	public static function mode( $dossier_id ) {
		if ( self::is_demo( $dossier_id ) ) {
			return 'demo';
		}
		if ( self::is_acceptance( $dossier_id ) ) {
			return 'acceptance';
		}
		if ( self::can_be_bound( $dossier_id ) ) {
			return 'bound';
		}
		return 'blocked';
	}

	public static function label( $dossier_id ) {
		if ( self::is_demo( $dossier_id ) ) {
			return __( 'Octopus demo-administratie 20704', 'bros-webshop-connector-for-octopus' );
		}
		if ( self::is_acceptance( $dossier_id ) ) {
			return __( 'Octopus acceptatie-administratie', 'bros-webshop-connector-for-octopus' );
		}
		if ( self::can_be_bound( $dossier_id ) ) {
			return __( 'GEKOPPELD DOSSIER - expliciet bevestigd', 'bros-webshop-connector-for-octopus' );
		}
		return __( 'Verwerking niet toegestaan', 'bros-webshop-connector-for-octopus' );
	}
}
