<?php

namespace Bros\OctopusWooFree\Domain\Runtime;

use Bros\OctopusWooFree\Config\DossierProfileStore;
use Bros\OctopusWooFree\Config\InstallationState;
use Bros\OctopusWooFree\Config\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Controlled-write safety gate.
 *
 * The selected dossier must equal the dossier explicitly authorised through the
 * connector setup. From v0.5.6, non-demo dossiers can be bound after a complete
 * wizard and an explicit one-time write confirmation. Selecting another dossier
 * never implicitly enables writes.
 */
final class RuntimeGate {
	// Kept for the demo-date fallback and backwards-compatible references.
	const DEVELOPMENT_DOSSIER_ID = 20704;
	const ACCEPTANCE_DOSSIER_ID  = 117333;

	/** @var Settings */
	private $settings;

	/** @var InstallationState */
	private $state;

	public function __construct( Settings $settings, InstallationState $state ) {
		$this->settings = $settings;
		$this->state    = $state;
	}

	public function is_enabled() {
		return (bool) $this->settings->get( 'test_order_processing_enabled', false );
	}

	public function configured_test_dossier_id() {
		return absint( $this->settings->get( 'test_write_dossier_id', 0 ) );
	}

	public function can_bookthrough() {
		return $this->can_process()
			&& $this->can_bookthrough_dossier( $this->selected_dossier_id() );
	}

	public function can_send_b2c_pdf() {
		return $this->can_process()
			&& $this->can_send_b2c_pdf_for_dossier( $this->selected_dossier_id() );
	}

	public function selected_dossier_id() {
		$state = $this->state->get();
		return isset( $state['meta']['octopus_selected_dossier_id'] ) ? absint( $state['meta']['octopus_selected_dossier_id'] ) : 0;
	}

	/**
	 * v1.0.1-test: Free is volledig onafhankelijk van de commerciële
	 * B.R.O.S.-licentie. Deze gate controleert uitsluitend nog echte
	 * technische/veiligheidsvoorwaarden (geselecteerd en toegestaan dossier,
	 * expliciete orderverwerking/write-bevestiging per dossierprofiel). Er
	 * wordt hier bewust geen licentiestatus meer gecontroleerd of ververst.
	 */
	public function can_write_dossier( $dossier_id ) {
		$dossier_id = absint( $dossier_id );
		if ( $dossier_id <= 0 || ! TestDossierPolicy::is_allowed( $dossier_id ) || $dossier_id !== $this->selected_dossier_id() ) {
			return false;
		}

		// Fast path for the legacy/global runtime switches.
		if ( $this->is_enabled() && $dossier_id === $this->configured_test_dossier_id() ) {
			return true;
		}

		// v0.5.33: the per-dossier profile is the durable source of truth during
		// dossier switches. The global switches can be stale for one request while
		// WordPress/Action Scheduler boots. Never strand a paid order solely because
		// those mirrors lag behind an already authorised, selected dossier.
		$runtime = $this->runtime_preferences( $dossier_id );
		return ! empty( $runtime['order_processing'] )
			&& ( TestDossierPolicy::is_preapproved( $dossier_id ) || ! empty( $runtime['write_authorized'] ) );
	}

	public function can_write_selected_dossier() {
		return $this->can_write_dossier( $this->selected_dossier_id() );
	}

	public function can_bookthrough_dossier( $dossier_id ) {
		if ( ! $this->can_write_dossier( $dossier_id ) ) {
			return false;
		}
		if ( (bool) $this->settings->get( 'test_bookthrough_enabled', false ) ) {
			return true;
		}
		$runtime = $this->runtime_preferences( $dossier_id );
		return ! empty( $runtime['bookthrough'] );
	}

	public function can_send_b2c_pdf_for_dossier( $dossier_id ) {
		if ( ! $this->can_bookthrough_dossier( $dossier_id ) ) {
			return false;
		}
		if ( (bool) $this->settings->get( 'test_b2c_delivery_enabled', false ) ) {
			return true;
		}
		$runtime = $this->runtime_preferences( $dossier_id );
		return ! empty( $runtime['b2c_delivery'] );
	}

	/**
	 * Per-module gate. Fiscal modules that are not yet proven stay hard-blocked.
	 * Octopus outbound delivery is available only as an explicit, default-off
	 * explicit switch after book-through in the same armed dossier.
	 */
	public function is_module_enabled( $module_key ) {
		$module_key = sanitize_key( (string) $module_key );

		switch ( $module_key ) {
			case 'real_writes':
			case 'relations_sync':
			case 'invoices_create':
			case 'pdf_generate':
				return $this->can_write_selected_dossier();
			case 'bookthrough':
			case 'dms_attach':
				return $this->can_bookthrough();
			case 'refund_credit':
				return $this->can_write_credit_note();
			case 'oss':
				return $this->can_book_oss();
			case 'email_send':
				return $this->can_send_b2c_pdf();
			case 'peppol':
				return $this->can_send_peppol();
			default:
				return false;
		}
	}

	/**
	 * Octopus-managed outbound send (Peppol-first with documented mail fallback).
	 * Default OFF and only available after the same dossier is explicitly armed
	 * and automatic through-booking is enabled.
	 */
	public function can_send_peppol() {
		return $this->can_process()
			&& $this->can_send_peppol_for_dossier( $this->selected_dossier_id() );
	}

	public function can_send_peppol_for_dossier( $dossier_id ) {
		if ( ! $this->can_bookthrough_dossier( $dossier_id ) ) {
			return false;
		}
		if ( (bool) $this->settings->get( 'test_peppol_delivery_enabled', false ) ) {
			return true;
		}
		$runtime = $this->runtime_preferences( $dossier_id );
		return ! empty( $runtime['peppol_delivery'] );
	}

	/** OAuth is released for the verified single-site B.R.O.S. flow. */
	public function can_use_oauth() {
		return true;
	}

	/** Credit-note writes require the same armed dossier and book-through gate. */
	public function can_write_credit_note() {
		return $this->can_bookthrough();
	}

	/** EU-B2C uses the same armed-dossier write gate and only confirmed WooCommerce-to-Octopus mappings. */
	public function can_book_oss() {
		return $this->can_process();
	}


	private function runtime_preferences( $dossier_id ) {
		$store = new DossierProfileStore();
		return $store->runtime_preferences( absint( $dossier_id ) );
	}

	/**
	 * Read-only diagnostics for the controlled-write gate.
	 *
	 * Each entry mirrors one condition that can block can_process(). No options,
	 * order meta or Octopus data are changed here.
	 *
	 * @return array<string,array{ready:bool,reason:string}>
	 */
	public function readiness_report() {
		$state      = $this->state->get();
		$meta       = isset( $state['meta'] ) && is_array( $state['meta'] ) ? $state['meta'] : array();
		$dossier_id = $this->selected_dossier_id();
		$write_ready = $this->can_write_selected_dossier();

		return array(
			'dossier_write' => array(
				'ready'  => $write_ready,
				'reason' => $this->dossier_write_readiness_reason( $dossier_id, $write_ready ),
			),
			'bookyear' => array(
				'ready'  => ! empty( $meta['octopus_selected_bookyear_id'] ),
				'reason' => ! empty( $meta['octopus_selected_bookyear_id'] )
					? __( 'Boekjaar is geselecteerd.', 'bros-webshop-connector-for-octopus' )
					: __( 'Boekjaar ontbreekt in de connectorconfiguratie.', 'bros-webshop-connector-for-octopus' ),
			),
			'journal' => array(
				'ready'  => ! empty( $meta['octopus_selected_journal_key'] ),
				'reason' => ! empty( $meta['octopus_selected_journal_key'] )
					? __( 'Verkoopdagboek is geselecteerd.', 'bros-webshop-connector-for-octopus' )
					: __( 'Verkoopdagboek ontbreekt in de connectorconfiguratie.', 'bros-webshop-connector-for-octopus' ),
			),
			'accounting_mapping' => array(
				'ready'  => ! empty( $meta['accounting_mapping'] ),
				'reason' => ! empty( $meta['accounting_mapping'] )
					? __( 'Boekhoudmapping is aanwezig.', 'bros-webshop-connector-for-octopus' )
					: __( 'Boekhoudmapping ontbreekt of is nog niet bevestigd.', 'bros-webshop-connector-for-octopus' ),
			),
			'invoice_preflight' => array(
				'ready'  => ! empty( $meta['invoice_preflight_completed_at'] ),
				'reason' => ! empty( $meta['invoice_preflight_completed_at'] )
					? __( 'Factuur-preflight is afgerond.', 'bros-webshop-connector-for-octopus' )
					: __( 'Factuur-preflight is nog niet afgerond.', 'bros-webshop-connector-for-octopus' ),
			),
		);
	}

	/**
	 * Human-readable explanation for the dossier write gate.
	 *
	 * @param int  $dossier_id Selected dossier id.
	 * @param bool $write_ready Current aggregate write-gate result.
	 * @return string
	 */
	private function dossier_write_readiness_reason( $dossier_id, $write_ready ) {
		$dossier_id = absint( $dossier_id );
		if ( $write_ready ) {
			return sprintf(
				/* translators: %d: Octopus dossier id. */
				__( 'Octopus-administratie %d is voor gecontroleerde writes geactiveerd.', 'bros-webshop-connector-for-octopus' ),
				$dossier_id
			);
		}

		if ( $dossier_id <= 0 ) {
			return __( 'Er is geen Octopus-administratie geselecteerd.', 'bros-webshop-connector-for-octopus' );
		}

		if ( ! TestDossierPolicy::is_allowed( $dossier_id ) ) {
			if ( ! TestDossierPolicy::is_preapproved( $dossier_id ) ) {
				if ( ! $this->is_enabled() ) {
					return sprintf(
						/* translators: %d: Octopus dossier id. */
						__( 'Octopus-writes/orderverwerking zijn niet geactiveerd voor dossier %d.', 'bros-webshop-connector-for-octopus' ),
						$dossier_id
					);
				}

				$configured_id = $this->configured_test_dossier_id();
				if ( $configured_id !== $dossier_id ) {
					return sprintf(
						/* translators: 1: armed dossier id, 2: selected dossier id. */
						__( 'Orderverwerking is geactiveerd voor dossier %1$d, niet voor het geselecteerde dossier %2$d.', 'bros-webshop-connector-for-octopus' ),
						$configured_id,
						$dossier_id
					);
				}

				$runtime = $this->runtime_preferences( $dossier_id );
				if ( empty( $runtime['order_processing'] ) ) {
					return sprintf(
						/* translators: %d: Octopus dossier id. */
						__( 'Orderverwerking is niet geactiveerd in het dossierprofiel van dossier %d.', 'bros-webshop-connector-for-octopus' ),
						$dossier_id
					);
				}
				if ( empty( $runtime['write_authorized'] ) ) {
					return sprintf(
						/* translators: %d: Octopus dossier id. */
						__( 'De eenmalige write-bevestiging ontbreekt voor dossier %d.', 'bros-webshop-connector-for-octopus' ),
						$dossier_id
					);
				}
			}

			return sprintf(
				/* translators: %d: Octopus dossier id. */
				__( 'Dossier %d is volgens het huidige controlled-write beleid niet toegestaan.', 'bros-webshop-connector-for-octopus' ),
				$dossier_id
			);
		}

		$runtime = $this->runtime_preferences( $dossier_id );
		if ( empty( $runtime['order_processing'] ) && ! ( $this->is_enabled() && $dossier_id === $this->configured_test_dossier_id() ) ) {
			return sprintf(
				/* translators: %d: Octopus dossier id. */
				__( 'Echte Octopus-writes/orderverwerking staan uit voor dossier %d. Activeer dit gecontroleerd voordat betaalde orders mogen worden verwerkt.', 'bros-webshop-connector-for-octopus' ),
				$dossier_id
			);
		}

		return sprintf(
			/* translators: %d: Octopus dossier id. */
			__( 'Dossier %d voldoet niet aan de controlled-write voorwaarden.', 'bros-webshop-connector-for-octopus' ),
			$dossier_id
		);
	}

	public function can_process() {
		foreach ( $this->readiness_report() as $condition ) {
			if ( empty( $condition['ready'] ) ) {
				return false;
			}
		}
		return true;
	}
}
