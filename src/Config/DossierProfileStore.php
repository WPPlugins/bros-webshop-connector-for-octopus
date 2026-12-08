<?php

namespace Bros\OctopusWooFree\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores non-secret, dossier-specific connector choices.
 *
 * Passwords and Octopus tokens are deliberately excluded. The goal is to make
 * reconnecting the same dossier fast without turning the profile store into a
 * credential vault.
 */
final class DossierProfileStore {
	const OPTION_NAME = 'bros_octopus_free_dossier_profiles';

	public function get( $dossier_id ) {
		$profiles = get_option( self::OPTION_NAME, array() );
		$profiles = is_array( $profiles ) ? $profiles : array();
		$key      = (string) absint( $dossier_id );
		return isset( $profiles[ $key ] ) && is_array( $profiles[ $key ] ) ? $profiles[ $key ] : array();
	}

	public function save_from_meta( $dossier_id, array $meta ) {
		$dossier_id = absint( $dossier_id );
		if ( $dossier_id <= 0 ) {
			return false;
		}

		$profiles = get_option( self::OPTION_NAME, array() );
		$profiles = is_array( $profiles ) ? $profiles : array();
		$key      = (string) $dossier_id;
		$existing = isset( $profiles[ $key ] ) && is_array( $profiles[ $key ] ) ? $profiles[ $key ] : array();

		// Mapping/document naming are only replaced when they were explicitly
		// confirmed/saved in the current state. This prevents an intermediate
		// reconnect or journal-selection screen from accidentally erasing a
		// previously confirmed dossier profile.
		$mapping = isset( $existing['accounting_mapping'] ) && is_array( $existing['accounting_mapping'] ) ? $existing['accounting_mapping'] : array();
		$mapping_confirmed_at = isset( $existing['mapping_confirmed_at'] ) ? sanitize_text_field( (string) $existing['mapping_confirmed_at'] ) : '';
		if ( ! empty( $meta['accounting_mapping_confirmed_at'] ) && isset( $meta['accounting_mapping'] ) && is_array( $meta['accounting_mapping'] ) && ! empty( $meta['accounting_mapping'] ) ) {
			$mapping = $meta['accounting_mapping'];
			$mapping_confirmed_at = sanitize_text_field( (string) $meta['accounting_mapping_confirmed_at'] );
		}

		$document_naming = ! empty( $existing['document_naming'] );
		$document_pattern = isset( $existing['document_pattern'] ) ? sanitize_text_field( (string) $existing['document_pattern'] ) : '';
		if ( ! empty( $meta['bros_document_naming_saved_at'] ) ) {
			$document_naming = ! empty( $meta['bros_document_naming_enabled'] );
			$document_pattern = isset( $meta['bros_document_naming_pattern'] ) ? sanitize_text_field( (string) $meta['bros_document_naming_pattern'] ) : $document_pattern;
		}

		$profiles[ $key ] = array(
			'dossier_id'             => $dossier_id,
			'dossier_label'          => isset( $meta['octopus_selected_dossier_label'] ) ? sanitize_text_field( (string) $meta['octopus_selected_dossier_label'] ) : ( isset( $existing['dossier_label'] ) ? sanitize_text_field( (string) $existing['dossier_label'] ) : '' ),
			'bookyear_id'            => isset( $meta['octopus_selected_bookyear_id'] ) ? absint( $meta['octopus_selected_bookyear_id'] ) : ( isset( $existing['bookyear_id'] ) ? absint( $existing['bookyear_id'] ) : 0 ),
			'bookyear_label'         => isset( $meta['octopus_selected_bookyear_label'] ) ? sanitize_text_field( (string) $meta['octopus_selected_bookyear_label'] ) : ( isset( $existing['bookyear_label'] ) ? sanitize_text_field( (string) $existing['bookyear_label'] ) : '' ),
			'journal_key'            => isset( $meta['octopus_selected_journal_key'] ) ? strtoupper( sanitize_text_field( (string) $meta['octopus_selected_journal_key'] ) ) : ( isset( $existing['journal_key'] ) ? strtoupper( sanitize_text_field( (string) $existing['journal_key'] ) ) : '' ),
			'journal_name'           => isset( $meta['octopus_selected_journal_name'] ) ? sanitize_text_field( (string) $meta['octopus_selected_journal_name'] ) : ( isset( $existing['journal_name'] ) ? sanitize_text_field( (string) $existing['journal_name'] ) : '' ),
			'journal_insertion_type' => isset( $meta['octopus_selected_journal_insertion_type'] ) ? (int) $meta['octopus_selected_journal_insertion_type'] : ( isset( $existing['journal_insertion_type'] ) ? (int) $existing['journal_insertion_type'] : 0 ),
			'journal_currency'       => isset( $meta['octopus_selected_journal_currency'] ) ? strtoupper( sanitize_text_field( (string) $meta['octopus_selected_journal_currency'] ) ) : ( isset( $existing['journal_currency'] ) ? strtoupper( sanitize_text_field( (string) $existing['journal_currency'] ) ) : '' ),
			'credit_journal_key'     => isset( $meta['octopus_selected_credit_journal_key'] ) ? strtoupper( sanitize_text_field( (string) $meta['octopus_selected_credit_journal_key'] ) ) : ( isset( $existing['credit_journal_key'] ) ? strtoupper( sanitize_text_field( (string) $existing['credit_journal_key'] ) ) : '' ),
			'credit_journal_name'    => isset( $meta['octopus_selected_credit_journal_name'] ) ? sanitize_text_field( (string) $meta['octopus_selected_credit_journal_name'] ) : ( isset( $existing['credit_journal_name'] ) ? sanitize_text_field( (string) $existing['credit_journal_name'] ) : '' ),
			'credit_journal_same_as_sales' => array_key_exists( 'octopus_credit_journal_same_as_sales', $meta ) ? ! empty( $meta['octopus_credit_journal_same_as_sales'] ) : ( array_key_exists( 'credit_journal_same_as_sales', $existing ) ? ! empty( $existing['credit_journal_same_as_sales'] ) : true ),
			'unit_price_4dp_confirmed' => array_key_exists( 'octopus_unit_price_4dp_confirmed', $meta ) ? ! empty( $meta['octopus_unit_price_4dp_confirmed'] ) : ! empty( $existing['unit_price_4dp_confirmed'] ),
			'batch_journal_scope_confirmed' => array_key_exists( 'octopus_batch_journal_scope_confirmed', $meta ) ? ! empty( $meta['octopus_batch_journal_scope_confirmed'] ) : ! empty( $existing['batch_journal_scope_confirmed'] ),
			'accounting_mapping'     => $mapping,
			'mapping_confirmed_at'   => $mapping_confirmed_at,
			'eu_b2c_account_rules'   => array(), // Legacy country/rate mappings are not used.
			'eu_b2c_oss_rules'       => isset( $meta['eu_b2c_oss_rules'] ) && is_array( $meta['eu_b2c_oss_rules'] ) ? $meta['eu_b2c_oss_rules'] : ( isset( $existing['eu_b2c_oss_rules'] ) && is_array( $existing['eu_b2c_oss_rules'] ) ? $existing['eu_b2c_oss_rules'] : array() ),
			'non_eu_export_account_rules' => isset( $meta['non_eu_export_account_rules'] ) && is_array( $meta['non_eu_export_account_rules'] ) ? $meta['non_eu_export_account_rules'] : ( isset( $existing['non_eu_export_account_rules'] ) && is_array( $existing['non_eu_export_account_rules'] ) ? $existing['non_eu_export_account_rules'] : array() ),
			'nl_b2c_mode'            => isset( $meta['nl_b2c_mode'] ) && in_array( (string) $meta['nl_b2c_mode'], array( 'be_threshold', 'oss_destination' ), true ) ? (string) $meta['nl_b2c_mode'] : ( isset( $existing['nl_b2c_mode'] ) && in_array( (string) $existing['nl_b2c_mode'], array( 'be_threshold', 'oss_destination' ), true ) ? (string) $existing['nl_b2c_mode'] : 'be_threshold' ),
			'nl_b2b_service_vat_code'=> isset( $meta['nl_b2b_service_vat_code'] ) ? strtoupper( sanitize_text_field( (string) $meta['nl_b2b_service_vat_code'] ) ) : ( isset( $existing['nl_b2b_service_vat_code'] ) ? strtoupper( sanitize_text_field( (string) $existing['nl_b2b_service_vat_code'] ) ) : '' ),
			'non_eu_export_vat_code' => isset( $meta['non_eu_export_vat_code'] ) ? strtoupper( sanitize_text_field( (string) $meta['non_eu_export_vat_code'] ) ) : ( isset( $existing['non_eu_export_vat_code'] ) ? strtoupper( sanitize_text_field( (string) $existing['non_eu_export_vat_code'] ) ) : '' ),
			'non_eu_export_account_number' => isset( $meta['non_eu_export_account_number'] ) ? absint( $meta['non_eu_export_account_number'] ) : ( isset( $existing['non_eu_export_account_number'] ) ? absint( $existing['non_eu_export_account_number'] ) : 0 ),
			'document_naming'        => $document_naming,
			'document_pattern'       => $document_pattern,
			'test_runtime'           => isset( $existing['test_runtime'] ) && is_array( $existing['test_runtime'] ) ? $existing['test_runtime'] : array(),
			'updated_at'             => current_time( 'mysql', true ),
		);

		return update_option( self::OPTION_NAME, $profiles, false );
	}

	public function runtime_preferences( $dossier_id ) {
		$profile = $this->get( $dossier_id );
		$runtime = isset( $profile['test_runtime'] ) && is_array( $profile['test_runtime'] ) ? $profile['test_runtime'] : array();
		return array(
			'order_processing'  => ! empty( $runtime['order_processing'] ),
			'bookthrough'       => ! empty( $runtime['bookthrough'] ),
			'b2c_delivery'      => ! empty( $runtime['b2c_delivery'] ),
			'peppol_delivery'   => ! empty( $runtime['peppol_delivery'] ),
			'write_authorized'  => ! empty( $runtime['write_authorized'] ),
			'authorized_at'     => isset( $runtime['authorized_at'] ) ? sanitize_text_field( (string) $runtime['authorized_at'] ) : '',
		);
	}

	public function save_runtime_preferences( $dossier_id, $order_processing, $bookthrough, $b2c_delivery, $peppol_delivery = false ) {
		$dossier_id = absint( $dossier_id );
		if ( $dossier_id <= 0 ) {
			return false;
		}
		$profiles = get_option( self::OPTION_NAME, array() );
		$profiles = is_array( $profiles ) ? $profiles : array();
		$key = (string) $dossier_id;
		$profile = isset( $profiles[ $key ] ) && is_array( $profiles[ $key ] ) ? $profiles[ $key ] : array( 'dossier_id' => $dossier_id );
		$existing_runtime = isset( $profile['test_runtime'] ) && is_array( $profile['test_runtime'] ) ? $profile['test_runtime'] : array();
		$authorized_at    = isset( $existing_runtime['authorized_at'] ) ? sanitize_text_field( (string) $existing_runtime['authorized_at'] ) : '';
		$write_authorized = ! empty( $existing_runtime['write_authorized'] );
		if ( $order_processing ) {
			$write_authorized = true;
			if ( '' === $authorized_at ) {
				$authorized_at = current_time( 'mysql', true );
			}
		}

		$profile['test_runtime'] = array(
			'order_processing' => (bool) $order_processing,
			'bookthrough'      => (bool) $bookthrough,
			'b2c_delivery'     => (bool) $b2c_delivery,
			'peppol_delivery'  => (bool) $peppol_delivery,
			'write_authorized' => (bool) $write_authorized,
			'authorized_at'    => $authorized_at,
			'updated_at'       => current_time( 'mysql', true ),
		);
		$profile['updated_at'] = current_time( 'mysql', true );
		$profiles[ $key ] = $profile;
		return update_option( self::OPTION_NAME, $profiles, false );
	}

	public function delete( $dossier_id ) {
		$profiles = get_option( self::OPTION_NAME, array() );
		$profiles = is_array( $profiles ) ? $profiles : array();
		$key      = (string) absint( $dossier_id );
		if ( ! isset( $profiles[ $key ] ) ) {
			return true;
		}
		unset( $profiles[ $key ] );
		return update_option( self::OPTION_NAME, $profiles, false );
	}
}
