<?php

namespace Bros\OctopusWooFree\Domain\Invoice;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure/local validation for the final installer step.
 *
 * This service deliberately performs no Octopus HTTP calls and no WooCommerce
 * writes. It only evaluates configuration that the wizard has already read and
 * confirmed.
 */
final class InvoicePreflightService {
	public function evaluate( array $meta, $system_ready ) {
		$checks = array();

		$dossier_id    = isset( $meta['octopus_selected_dossier_id'] ) ? absint( $meta['octopus_selected_dossier_id'] ) : 0;
		$dossier_label = isset( $meta['octopus_selected_dossier_label'] ) ? sanitize_text_field( (string) $meta['octopus_selected_dossier_label'] ) : '';
		$bookyear_id   = isset( $meta['octopus_selected_bookyear_id'] ) ? absint( $meta['octopus_selected_bookyear_id'] ) : 0;
		$bookyear      = isset( $meta['octopus_selected_bookyear_label'] ) ? sanitize_text_field( (string) $meta['octopus_selected_bookyear_label'] ) : '';
		$journal_key   = isset( $meta['octopus_selected_journal_key'] ) ? sanitize_text_field( (string) $meta['octopus_selected_journal_key'] ) : '';
		$journal_name  = isset( $meta['octopus_selected_journal_name'] ) ? sanitize_text_field( (string) $meta['octopus_selected_journal_name'] ) : '';
		$insertion     = isset( $meta['octopus_selected_journal_insertion_type'] ) ? (int) $meta['octopus_selected_journal_insertion_type'] : 0;
		$journal_curr  = isset( $meta['octopus_selected_journal_currency'] ) ? strtoupper( sanitize_text_field( (string) $meta['octopus_selected_journal_currency'] ) ) : '';
		$next_doc      = isset( $meta['octopus_selected_journal_next_document_number'] ) ? (int) $meta['octopus_selected_journal_next_document_number'] : 0;
		$mapping       = isset( $meta['accounting_mapping'] ) && is_array( $meta['accounting_mapping'] ) ? $meta['accounting_mapping'] : array();
		$profiles      = isset( $meta['woo_tax_profiles'] ) && is_array( $meta['woo_tax_profiles'] ) ? $meta['woo_tax_profiles'] : array();
		$woo_currency  = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : '';

		// Backfill journal snapshot fields from the already cached Step 4 journal list.
		// This lets an older wizard state continue into the current build without
		// forcing the administrator to select the same journal again.
		if ( '' !== $journal_key && ( $next_doc <= 0 || '' === $journal_curr || 0 === $insertion ) && ! empty( $meta['octopus_journals'] ) && is_array( $meta['octopus_journals'] ) ) {
			foreach ( $meta['octopus_journals'] as $journal ) {
				if ( ! is_array( $journal ) || ! isset( $journal['key'] ) || (string) $journal['key'] !== $journal_key ) {
					continue;
				}
				if ( $next_doc <= 0 && isset( $journal['next_document_number'] ) ) {
					$next_doc = (int) $journal['next_document_number'];
				}
				if ( '' === $journal_curr && ! empty( $journal['currency_code'] ) ) {
					$journal_curr = strtoupper( sanitize_text_field( (string) $journal['currency_code'] ) );
				}
				if ( 0 === $insertion && isset( $journal['insertion_type'] ) ) {
					$insertion = (int) $journal['insertion_type'];
				}
				break;
			}
		}

		$checks[] = $this->check(
			'octopus_dossier',
			__( 'Octopus-administratie', 'bros-webshop-connector-for-octopus' ),
			$dossier_id > 0,
			/* translators: 1: Octopus dossier label, 2: Octopus dossier ID. */
			$dossier_id > 0 ? sprintf( __( '%1$s - ID %2$d', 'bros-webshop-connector-for-octopus' ), $dossier_label, $dossier_id ) : __( 'Geen administratie geselecteerd.', 'bros-webshop-connector-for-octopus' ),
			true,
			'octopus_connect'
		);

		$checks[] = $this->check(
			'system',
			__( 'Webshopomgeving', 'bros-webshop-connector-for-octopus' ),
			(bool) $system_ready,
			$system_ready ? __( 'WordPress, WooCommerce, PHP, HTTPS en achtergrondtaken zijn geschikt.', 'bros-webshop-connector-for-octopus' ) : __( 'Eén of meer systeemcontroles vragen aandacht.', 'bros-webshop-connector-for-octopus' ),
			true,
			'system_check'
		);

		$checks[] = $this->check(
			'bookyear',
			__( 'Boekjaar', 'bros-webshop-connector-for-octopus' ),
			$bookyear_id > 0,
			$bookyear_id > 0 ? $bookyear : __( 'Geen boekjaar geselecteerd.', 'bros-webshop-connector-for-octopus' ),
			true,
			'accounting_setup'
		);

		$journal_ok     = '' !== $journal_key && in_array( $insertion, array( 2, 3 ), true );
		$journal_detail = $journal_ok
			? $journal_key . ( '' !== $journal_name ? ' - ' . $journal_name : '' )
			: __( 'Geen geschikt verkoopfacturendagboek bevestigd.', 'bros-webshop-connector-for-octopus' );
		if ( $journal_ok && $next_doc > 0 ) {
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$journal_detail .= ' · ' . sprintf( __( 'volgend documentnummer %d', 'bros-webshop-connector-for-octopus' ), $next_doc );
		}
		$checks[] = $this->check(
			'journal',
			__( 'Verkoopdagboek', 'bros-webshop-connector-for-octopus' ),
			$journal_ok,
			$journal_detail,
			true,
			'accounting_setup'
		);

		$currency_ok     = '' === $journal_curr || '' === $woo_currency || $journal_curr === $woo_currency;
		$currency_detail = ( '' !== $woo_currency && '' !== $journal_curr )
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			? sprintf( __( 'WooCommerce %1$s · Octopus %2$s', 'bros-webshop-connector-for-octopus' ), $woo_currency, $journal_curr )
			: __( 'Valuta is niet volledig beschikbaar in de lokale configuratie; dit wordt vóór factuurcreatie opnieuw gecontroleerd.', 'bros-webshop-connector-for-octopus' );
		$checks[] = $this->check(
			'currency',
			__( 'Valuta', 'bros-webshop-connector-for-octopus' ),
			$currency_ok,
			$currency_detail,
			true,
			'accounting_setup'
		);

		$numbering_error = isset( $meta['octopus_numbering_check_error']['message'] ) ? sanitize_text_field( (string) $meta['octopus_numbering_check_error']['message'] ) : '';
		$numbering_error_code = isset( $meta['octopus_numbering_check_error']['code'] ) ? sanitize_text_field( (string) $meta['octopus_numbering_check_error']['code'] ) : '';
		$numbering_detail = $next_doc > 0
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			? sprintf( __( 'Octopus meldt nu volgend documentnummer %d. Octopus blijft de enige bron voor de officiële nummerreeks; vóór toekomstige factuurcreatie wordt het actuele nummer opnieuw uit Octopus gelezen. WooCommerce houdt geen eigen factuurteller bij.', 'bros-webshop-connector-for-octopus' ), $next_doc )
			: ( '' !== $numbering_error ? $numbering_error : __( 'Het volgende Octopus-documentnummer is nog niet beschikbaar. De connector controleert hiervoor het gekozen verkoopdagboek in Octopus. Hij wijzigt geen nummerreeks en houdt zelf geen aparte factuurteller bij.', 'bros-webshop-connector-for-octopus' ) );
		$checks[] = $this->check(
			'numbering',
			__( 'Factuurnummering', 'bros-webshop-connector-for-octopus' ),
			$next_doc > 0,
			$numbering_detail,
			true,
			'accounting_setup'
		);

		/*
		 * Same Belgium-only selection as WizardController::resolve_automatic_mapping()
		 * -- not TaxProfile::is_base_rate, which depends on WooCommerce's store-location
		 * matching and can diverge from "the BE Standard rate" (see that method's own
		 * comment). Both places must agree on what counts as the relevant profile, or
		 * this readiness check can disagree with what was actually saved.
		 */
		$base_profiles = array_values(
			array_filter(
				$profiles,
				static function ( $profile ) {
					return is_array( $profile )
						&& isset( $profile['class_slug'] ) && '' === $profile['class_slug']
						&& isset( $profile['countries'] ) && is_array( $profile['countries'] )
						&& in_array( 'BE', $profile['countries'], true );
				}
			)
		);
		$mapping_ok = ! empty( $mapping ) && count( $mapping ) === count( $base_profiles );
		if ( $mapping_ok ) {
			foreach ( $mapping as $row ) {
				if ( ! is_array( $row ) || empty( $row['vat_code'] ) || empty( $row['account_number'] ) ) {
					$mapping_ok = false;
					break;
				}
			}
		}
		$checks[] = $this->check(
			'mapping',
			__( 'Boekhoudinstellingen', 'bros-webshop-connector-for-octopus' ),
			$mapping_ok,
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$mapping_ok ? sprintf( _n( '%d btw-profiel volledig gekoppeld.', '%d btw-profielen volledig gekoppeld.', count( $mapping ), 'bros-webshop-connector-for-octopus' ), count( $mapping ) ) : __( 'De automatische BE 21%-boekhoudinstellingen zijn nog niet volledig bevestigd.', 'bros-webshop-connector-for-octopus' ),
			true,
			'accounting_setup'
		);

		$eu_b2c_mode = isset( $meta['nl_b2c_mode'] ) && 'oss_destination' === (string) $meta['nl_b2c_mode'] ? 'oss_destination' : 'be_threshold';
		$oss_rules = isset( $meta['eu_b2c_oss_rules'] ) && is_array( $meta['eu_b2c_oss_rules'] ) ? $meta['eu_b2c_oss_rules'] : array();
		$oss_ok = 'oss_destination' !== $eu_b2c_mode || ! empty( $oss_rules );
		$checks[] = $this->check(
			'eu_b2c_oss',
			__( 'EU-particulier', 'bros-webshop-connector-for-octopus' ),
			$oss_ok,
			'oss_destination' !== $eu_b2c_mode
				? __( 'Belgische regeling geselecteerd.', 'bros-webshop-connector-for-octopus' )
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				: ( $oss_ok ? sprintf( _n( '%d OSS-koppeling naar bestaande Octopus-instellingen bevestigd.', '%d OSS-koppelingen naar bestaande Octopus-instellingen bevestigd.', count( $oss_rules ), 'bros-webshop-connector-for-octopus' ), count( $oss_rules ) ) : __( 'OSS is gekozen, maar er is nog geen bestaande Octopus-btw-code en omzetrekening gekoppeld. Voeg minstens de landen/tarieven toe die je webshop werkelijk gebruikt.', 'bros-webshop-connector-for-octopus' ) ),
			'oss_destination' === $eu_b2c_mode,
			'accounting_setup'
		);

		$checks[] = $this->check(
			'outbound_gate',
			__( 'Uitgaande verzending', 'bros-webshop-connector-for-octopus' ),
			true,
			__( 'Veiligheidsgrens: factuuraflevering gebeurt pas na de bestaande controles en doorboeking. De veilige standaard is eerst controleren; automatische Octopus-verzending is alleen beschikbaar na expliciete keuze van de beheerder.', 'bros-webshop-connector-for-octopus' ),
			false,
			''
		);

		$checks[] = $this->check(
			'invoice_write_gate',
			__( 'Schrijven naar Octopus', 'bros-webshop-connector-for-octopus' ),
			true,
			__( 'Schrijfacties zijn fail-closed. Alleen de administratie die volledig is ingesteld en expliciet is geactiveerd kan worden beschreven; automatische Octopus-verzending blijft een aparte opt-in en wordt per nieuwe factuur vastgelegd. WooCommerce-refunds gebruiken een aparte, duplicaatveilige creditnotaroute; onveilig verdeelbare refunds blijven geblokkeerd. EU-B2C volgt de door de beheerder gekozen regeling. B.R.O.S. bewaakt de €10.000-drempel niet: onder ‘Belgische regeling’ gebruikt WooCommerce vóór betaling de Belgische winkelbasis als btw-locatie; bij ‘btw volgens land van klant (OSS)’ blijft de bestemming leidend en gebruikt B.R.O.S. uitsluitend de door de gebruiker bevestigde bestaande Octopus-btw-code en omzetrekening voor het betreffende land en tarief.', 'bros-webshop-connector-for-octopus' ),
			false,
			''
		);

		$ready = true;
		foreach ( $checks as $check ) {
			if ( ! empty( $check['blocking'] ) && empty( $check['ok'] ) ) {
				$ready = false;
				break;
			}
		}

		return array(
			'ready'                    => $ready,
			'checks'                   => $checks,
			'woo_currency'             => $woo_currency,
			'journal_currency'         => $journal_curr,
			'next_document_number'     => $next_doc,
		);
	}

	private function check( $key, $label, $ok, $detail, $blocking, $repair_step ) {
		return array(
			'key'         => sanitize_key( $key ),
			'label'       => sanitize_text_field( $label ),
			'ok'          => (bool) $ok,
			'detail'      => sanitize_text_field( $detail ),
			'blocking'    => (bool) $blocking,
			'repair_step' => sanitize_key( $repair_step ),
		);
	}
}
