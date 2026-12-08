<?php

namespace Bros\OctopusWooFree\Domain\Invoice;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds Octopus credit-note lines from a WooCommerce refund.
 *
 * v0.5.44 keeps the accounting identity of the already-created Octopus
 * invoice and adds cent-safe partial-refund precision. WooCommerce remains
 * authoritative for the refunded gross amount; when Octopus would otherwise
 * round a taxable partial line one cent away from that amount, the connector
 * may use extra unit-price precision so Octopus lands on the same cent total.
 *
 * Earlier design principle (v0.5.31): mirrors the accounting identity of the already-created
 * Octopus invoice instead of re-deciding VAT/accounts at refund time. The
 * original invoice remains the source for vatCodeKey / bookingAccountNr and
 * optional externProductNr; WooCommerce remains the source for the refunded
 * quantities and amounts.
 *
 * Safe cases:
 * - itemised full or partial refunds (line_item / shipping / fee);
 * - amount-only FULL refund, where the complete original Octopus invoice can be
 *   reversed line-for-line.
 *
 * Amount-only partial refunds are blocked because there is no deterministic way
 * to allocate the amount over VAT/accounts without guessing.
 */
final class RefundLineBuilder {
	/**
	 * Cached Octopus VAT-code percentages for the current build() call.
	 * Keys are normalised VAT codes; values are decimal rates (e.g. 0.09).
	 * This lets refunds preserve customer-defined Octopus codes such as
	 * VOSSNL09 without inferring the percentage from the code name.
	 *
	 * @var array<string,float>
	 */
	private $vat_code_rates = array();

	/** @var array<string,bool> */
	private $ambiguous_vat_codes = array();

	public function build( $order, $refund, array $original_invoice, array $known_vat_codes = array() ) {
		$this->prime_vat_code_rates( $known_vat_codes );
		if ( ! is_object( $order ) || ! is_object( $refund ) || ! method_exists( $refund, 'get_amount' ) ) {
			return $this->error( __( 'De WooCommerce-terugbetaling kon niet veilig worden gelezen.', 'bros-webshop-connector-for-octopus' ) );
		}

		$original_lines = isset( $original_invoice['invoiceLines'] ) && is_array( $original_invoice['invoiceLines'] )
			? array_values( $original_invoice['invoiceLines'] )
			: array();
		if ( empty( $original_lines ) ) {
			return $this->error( __( 'De oorspronkelijke Octopus-factuur bevat geen leesbare factuurlijnen. Er is geen creditnota aangemaakt.', 'bros-webshop-connector-for-octopus' ) );
		}

		$refund_amount = abs( (float) $refund->get_amount() );
		if ( $refund_amount <= 0.000001 ) {
			return $this->error( __( 'De WooCommerce-terugbetaling heeft geen positief terug te betalen bedrag.', 'bros-webshop-connector-for-octopus' ) );
		}

		$refund_items = $this->refund_items( $refund );
		if ( empty( $refund_items ) ) {
			$order_total = method_exists( $order, 'get_total' ) ? abs( (float) $order->get_total() ) : 0.0;
			if ( $order_total <= 0 || abs( $refund_amount - $order_total ) > 0.01 ) {
				return $this->error( __( 'Deze gedeeltelijke terugbetaling bevat geen uitgesplitste WooCommerce-regels. Zonder product-/btw-verdeling kan de connector geen boekhoudkundig veilige creditnota maken.', 'bros-webshop-connector-for-octopus' ), 'AMOUNT_ONLY_PARTIAL' );
			}

			$lines = array();
			foreach ( $original_lines as $original_line ) {
				$credit_line = $this->reverse_original_line( $original_line );
				if ( empty( $credit_line['ok'] ) ) {
					return $credit_line;
				}
				$lines[] = $credit_line['line'];
			}

			$clone_reconcile = $this->reconcile_full_clone_lines( $lines, $refund_amount );
			if ( empty( $clone_reconcile['ok'] ) ) {
				return $clone_reconcile;
			}
			$lines = $clone_reconcile['lines'];

			return array(
				'ok'                        => true,
				'mode'                      => 'FULL_CLONE',
				'lines'                     => $lines,
				'refund_amount'             => round( $refund_amount, 2 ),
				'captured_gross'            => round( -1 * $refund_amount, 2 ),
				'predicted_octopus_gross'   => -1 * round( $refund_amount, 2 ),
				'rounding_adjustment_cents' => isset( $clone_reconcile['adjustment_cents'] ) ? (int) $clone_reconcile['adjustment_cents'] : 0,
				'rounding_adjustment_count' => ! empty( $clone_reconcile['adjusted'] ) ? 1 : 0,
				'item_count'                => count( $lines ),
			);
		}

		$source_map = $this->map_original_woo_items_to_octopus_lines( $order, $original_lines );
		if ( empty( $source_map['ok'] ) ) {
			return $source_map;
		}

		$credit_lines              = array();
		$captured_net              = 0.0;
		$captured_tax              = 0.0;
		$predicted_octopus_gross   = 0.0;
		$rounding_adjustment_cents = 0;
		$rounding_adjustment_count = 0;
		$diagnostics               = array();

		foreach ( $refund_items as $refund_item ) {
			$item = $refund_item['item'];
			$type = $refund_item['type'];
			$original_item_id = absint( $item->get_meta( '_refunded_item_id', true ) );
			if ( $original_item_id <= 0 || empty( $source_map['map'][ $original_item_id ] ) ) {
				return $this->error( __( 'Een terugbetaalde WooCommerce-regel kon niet eenduidig aan de oorspronkelijke Octopus-factuurlijn worden gekoppeld. Er is geen creditnota aangemaakt.', 'bros-webshop-connector-for-octopus' ), 'LINE_LINK_MISSING' );
			}

			$source_line = $source_map['map'][ $original_item_id ];
			$net_total   = method_exists( $item, 'get_total' ) ? (float) $item->get_total() : 0.0;
			$tax_total   = method_exists( $item, 'get_total_tax' ) ? (float) $item->get_total_tax() : 0.0;
			$quantity    = method_exists( $item, 'get_quantity' ) ? abs( (float) $item->get_quantity() ) : 0.0;
			if ( 'line_item' !== $type || $quantity <= 0.000001 ) {
				$quantity = 1.0;
			}

			// WooCommerce stores refund line totals/taxes as negative values. Force
			// the Octopus Invoice-route convention: each credited line contributes a
			// negative amount, regardless of plugin/filter formatting upstream.
			$net_total = -1 * abs( $net_total );
			$tax_total = -1 * abs( $tax_total );
			if ( abs( $net_total ) < 0.000001 && abs( $tax_total ) < 0.000001 ) {
				continue;
			}

			$vat_code = isset( $source_line['vatCodeKey'] ) ? sanitize_text_field( (string) $source_line['vatCodeKey'] ) : '';
			$precision = $this->cent_safe_unit_price( $net_total, $tax_total, $quantity, $vat_code );
			if ( empty( $precision['ok'] ) ) {
				return $precision;
			}

			$line = array(
				'description'      => isset( $source_line['description'] ) ? substr( sanitize_text_field( (string) $source_line['description'] ), 0, 250 ) : __( 'Creditnota', 'bros-webshop-connector-for-octopus' ),
				'count'            => round( $quantity, 4 ),
				'unitPrice'        => (float) $precision['unit_price'],
				'vatCodeKey'       => $vat_code,
				'bookingAccountNr' => isset( $source_line['bookingAccountNr'] ) ? absint( $source_line['bookingAccountNr'] ) : 0,
			);
			if ( isset( $source_line['externProductNr'] ) && '' !== trim( (string) $source_line['externProductNr'] ) ) {
				$line['externProductNr'] = substr( sanitize_text_field( (string) $source_line['externProductNr'] ), 0, 100 );
			}

			if ( '' === $line['vatCodeKey'] || $line['bookingAccountNr'] <= 0 ) {
				return $this->error( __( 'De oorspronkelijke Octopus-factuurlijn bevat geen bruikbare btw-code of rekening. Er is geen creditnota aangemaakt.', 'bros-webshop-connector-for-octopus' ), 'SOURCE_MAPPING_MISSING' );
			}

			$credit_lines[]            = $line;
			$captured_net            += $net_total;
			$captured_tax            += $tax_total;
			$predicted_octopus_gross += isset( $precision['predicted_gross'] ) ? (float) $precision['predicted_gross'] : 0.0;
			$rounding_adjustment_cents += ! empty( $precision['adjusted'] ) ? (int) $precision['adjustment_cents'] : 0;
			$rounding_adjustment_count += ! empty( $precision['adjusted'] ) ? 1 : 0;
			$diagnostics[] = array(
				'refund_item_type'     => sanitize_key( $type ),
				'original_woo_item_id' => $original_item_id,
				'quantity'             => round( $quantity, 4 ),
				'net'                  => round( $net_total, 2 ),
				'tax'                  => round( $tax_total, 2 ),
				'vat_code'             => $line['vatCodeKey'],
				'account'              => $line['bookingAccountNr'],
				'unit_price_sent'      => (float) $line['unitPrice'],
				'predicted_gross'      => isset( $precision['predicted_gross'] ) ? round( (float) $precision['predicted_gross'], 2 ) : 0.0,
				'rounding_adjusted'     => ! empty( $precision['adjusted'] ),
			);
		}

		if ( $this->has_reverse_charge_comment( $original_lines ) && $this->has_vcmd_line( $credit_lines ) ) {
			$credit_lines[] = array( 'description' => __( 'Btw verlegd', 'bros-webshop-connector-for-octopus' ) );
		}

		if ( empty( $credit_lines ) ) {
			return $this->error( __( 'De terugbetaling bevat geen boekbare regels.', 'bros-webshop-connector-for-octopus' ), 'NO_CREDIT_LINES' );
		}

		$captured_gross = round( $captured_net + $captured_tax, 2 );
		$predicted_octopus_gross = round( $predicted_octopus_gross, 2 );
		if ( abs( abs( $captured_gross ) - $refund_amount ) > 0.01 ) {
			return $this->error(
				sprintf(
					/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
					__( 'De WooCommerce-refundregels (%1$s) sluiten niet aan op het refundbedrag (%2$s). De connector maakt geen creditnota totdat dit verschil is verklaard.', 'bros-webshop-connector-for-octopus' ),
					wc_price( abs( $captured_gross ), array( 'currency' => $order->get_currency() ) ),
					wc_price( $refund_amount, array( 'currency' => $order->get_currency() ) )
				),
				'REFUND_TOTAL_MISMATCH'
			);
		}

		if ( abs( abs( $predicted_octopus_gross ) - $refund_amount ) > 0.001 ) {
			return $this->error(
				sprintf(
					/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
					__( 'De creditnotaregels zouden in Octopus naar verwachting uitkomen op %1$s terwijl WooCommerce exact %2$s terugbetaalt. De connector stopt om een centverschil te voorkomen.', 'bros-webshop-connector-for-octopus' ),
					wc_price( abs( $predicted_octopus_gross ), array( 'currency' => $order->get_currency() ) ),
					wc_price( $refund_amount, array( 'currency' => $order->get_currency() ) )
				),
				'REFUND_OCTOPUS_ROUNDING_MISMATCH'
			);
		}

		return array(
			'ok'                        => true,
			'mode'                      => 'ITEMISED',
			'lines'                     => $credit_lines,
			'refund_amount'             => round( $refund_amount, 2 ),
			'captured_net'              => round( $captured_net, 2 ),
			'captured_tax'              => round( $captured_tax, 2 ),
			'captured_gross'            => $captured_gross,
			'predicted_octopus_gross'  => $predicted_octopus_gross,
			'rounding_adjustment_cents'=> $rounding_adjustment_cents,
			'rounding_adjustment_count'=> $rounding_adjustment_count,
			'item_count'                => count( $credit_lines ),
			'diagnostics'               => $diagnostics,
		);
	}


	/**
	 * Calculate the unit price that Octopus may safely receive for one refunded
	 * line. The Invoice API has no explicit VAT-amount field: Octopus calculates
	 * VAT from count × unitPrice × vatCodeKey. A two-decimal WooCommerce net
	 * amount can therefore produce a one-cent different gross after Octopus
	 * recalculates VAT (e.g. 82.64 + 21% => 99.99 instead of a €100 refund).
	 *
	 * We only correct that narrow rounding case. The VAT code/account remain the
	 * original invoice's values; only hidden unit-price precision is increased.
	 */
	private function cent_safe_unit_price( $net_total, $tax_total, $quantity, $vat_code ) {
		$quantity = abs( (float) $quantity );
		if ( $quantity <= 0.000001 ) {
			return $this->error( __( 'De refundregel bevat geen bruikbaar aantal.', 'bros-webshop-connector-for-octopus' ), 'REFUND_QUANTITY_INVALID' );
		}

		$default_unit = round( (float) $net_total / $quantity, 6 );
		$target_gross = round( abs( (float) $net_total ) + abs( (float) $tax_total ), 2 );
		$rate = $this->vat_rate_from_code( $vat_code, $tax_total );
		if ( null === $rate ) {
			return $this->error( __( 'De btw-code van deze gedeeltelijke refund kan niet veilig naar een percentage worden vertaald voor de centcontrole. De connector maakt geen creditnota.', 'bros-webshop-connector-for-octopus' ), 'REFUND_VAT_RATE_UNKNOWN' );
		}

		$default_gross = $this->predicted_gross_for_unit_price( $default_unit, $quantity, $rate );
		$delta_cents = (int) round( ( $target_gross - $default_gross ) * 100 );
		if ( 0 === $delta_cents ) {
			return array(
				'ok'               => true,
				'unit_price'       => $default_unit,
				'predicted_gross'  => -1 * $default_gross,
				'adjusted'         => false,
				'adjustment_cents' => 0,
			);
		}

		// Only solve genuine cent-rounding differences. Anything larger is a
		// financial mismatch, not a rounding problem, and must stop fail-closed.
		if ( abs( $delta_cents ) > 1 ) {
			return $this->error( __( 'De WooCommerce-refund en de Octopus-btwberekening verschillen met meer dan één cent. De connector behandelt dit niet als afronding en maakt geen creditnota.', 'bros-webshop-connector-for-octopus' ), 'REFUND_ROUNDING_TOO_LARGE' );
		}

		if ( $rate <= 0.0000001 ) {
			return $this->error( __( 'Een onbelaste refundregel wijkt één cent af van het WooCommerce-refundbedrag. Zonder btw-herberekening is dit geen verklaarbare Octopus-afronding; de connector stopt.', 'bros-webshop-connector-for-octopus' ), 'REFUND_ZERO_VAT_ROUNDING_MISMATCH' );
		}

		// Preserve WooCommerce gross to the cent. Octopus receives additional
		// precision only; its screen/PDF still displays the normal 2-decimal base.
		$precise_net  = $target_gross / ( 1 + $rate );
		$candidate    = round( -1 * $precise_net / $quantity, 6 );
		$candidate_gross = $this->predicted_gross_for_unit_price( $candidate, $quantity, $rate );
		if ( abs( $candidate_gross - $target_gross ) > 0.001 ) {
			return $this->error( __( 'De centcorrectie kon niet exact tot hetzelfde WooCommerce-refundbedrag worden gebracht. De connector maakt geen creditnota.', 'bros-webshop-connector-for-octopus' ), 'REFUND_ROUNDING_UNRESOLVED' );
		}

		return array(
			'ok'               => true,
			'unit_price'       => $candidate,
			'predicted_gross'  => -1 * $candidate_gross,
			'adjusted'         => true,
			'adjustment_cents' => $delta_cents,
		);
	}

	private function predicted_gross_for_unit_price( $unit_price, $quantity, $vat_rate ) {
		$net = abs( (float) $unit_price * (float) $quantity );
		return round( $net * ( 1 + (float) $vat_rate ), 2 );
	}

	/**
	 * Octopus' common numeric sales VAT codes (06, 12, 21...) encode the rate.
	 * Special zero-VAT routes used by this connector are resolved to 0% only
	 * when the WooCommerce refund line itself contains no VAT.
	 */
	private function vat_rate_from_code( $vat_code, $tax_total ) {
		$vat_code = $this->normalise_vat_code( $vat_code );
		if ( abs( (float) $tax_total ) < 0.000001 ) {
			return 0.0;
		}

		$known_rate = $this->known_vat_rate( $vat_code );
		if ( null !== $known_rate ) {
			return $known_rate;
		}

		if ( preg_match( '/^0*([0-9]+(?:[.,][0-9]+)?)$/', $vat_code, $matches ) ) {
			$rate = (float) str_replace( ',', '.', $matches[1] );
			if ( $rate >= 0 && $rate <= 100 ) {
				return $rate / 100;
			}
		}
		return null;
	}


	/** Resolve the percentage of an original Octopus invoice VAT code. */
	private function vat_rate_from_clone_code( $vat_code ) {
		$vat_code = $this->normalise_vat_code( $vat_code );

		$known_rate = $this->known_vat_rate( $vat_code );
		if ( null !== $known_rate ) {
			return $known_rate;
		}

		if ( preg_match( '/^0*([0-9]+(?:[.,][0-9]+)?)$/', $vat_code, $matches ) ) {
			$rate = (float) str_replace( ',', '.', $matches[1] );
			return ( $rate >= 0 && $rate <= 100 ) ? $rate / 100 : null;
		}
		if ( in_array( $vat_code, array( 'VCMD', 'EX', 'ICL', '0', '00' ), true ) ) {
			return 0.0;
		}
		return null;
	}

	/**
	 * Prime a fail-closed lookup from Octopus' own VAT-code data.
	 *
	 * Customer/accountant-defined codes are intentionally supported. The code
	 * label itself is never parsed to guess a rate; only Octopus'
	 * base_percentage is trusted. Duplicate code rows with conflicting rates are
	 * marked ambiguous and therefore remain blocked.
	 */
	private function prime_vat_code_rates( array $known_vat_codes ) {
		$this->vat_code_rates      = array();
		$this->ambiguous_vat_codes = array();

		foreach ( $known_vat_codes as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['code'] ) || ! array_key_exists( 'base_percentage', $row ) ) {
				continue;
			}

			$code = $this->normalise_vat_code( $row['code'] );
			if ( '' === $code || ! is_numeric( $row['base_percentage'] ) ) {
				continue;
			}

			$percentage = (float) $row['base_percentage'];
			if ( $percentage < 0 || $percentage > 100 ) {
				continue;
			}

			$rate = $percentage / 100;
			if ( isset( $this->vat_code_rates[ $code ] ) && abs( $this->vat_code_rates[ $code ] - $rate ) > 0.0000001 ) {
				unset( $this->vat_code_rates[ $code ] );
				$this->ambiguous_vat_codes[ $code ] = true;
				continue;
			}
			if ( ! isset( $this->ambiguous_vat_codes[ $code ] ) ) {
				$this->vat_code_rates[ $code ] = $rate;
			}
		}
	}

	private function known_vat_rate( $vat_code ) {
		$vat_code = $this->normalise_vat_code( $vat_code );
		if ( '' === $vat_code || isset( $this->ambiguous_vat_codes[ $vat_code ] ) ) {
			return null;
		}
		return array_key_exists( $vat_code, $this->vat_code_rates ) ? (float) $this->vat_code_rates[ $vat_code ] : null;
	}

	private function normalise_vat_code( $vat_code ) {
		return strtoupper( trim( sanitize_text_field( (string) $vat_code ) ) );
	}

	private function refund_items( $refund ) {
		$items = array();
		foreach ( array( 'line_item', 'shipping', 'fee' ) as $type ) {
			foreach ( $refund->get_items( $type ) as $item ) {
				$items[] = array( 'type' => $type, 'item' => $item );
			}
		}
		return $items;
	}

	/**
	 * InvoiceLineBuilder writes lines in a deterministic order: products,
	 * shipping, fees, omitting financially empty rows. Recreate that order and
	 * pair each WooCommerce source-item id with the read-back Octopus line.
	 */
	private function map_original_woo_items_to_octopus_lines( $order, array $octopus_lines ) {
		$woo_items = array();
		foreach ( array( 'line_item', 'shipping', 'fee' ) as $type ) {
			foreach ( $order->get_items( $type ) as $item_id => $item ) {
				$total = method_exists( $item, 'get_total' ) ? (float) $item->get_total() : 0.0;
				$tax   = method_exists( $item, 'get_total_tax' ) ? (float) $item->get_total_tax() : 0.0;
				$qty   = method_exists( $item, 'get_quantity' ) ? (float) $item->get_quantity() : 1.0;
				if ( 'line_item' === $type && $qty <= 0 ) {
					continue;
				}
				if ( abs( $total ) < 0.000001 && abs( $tax ) < 0.000001 ) {
					continue;
				}
				$woo_items[] = absint( $item_id );
			}
		}

		$financial_octopus_lines = array_values( array_filter( $octopus_lines, function ( $line ) {
			return is_array( $line ) && ! $this->is_comment_line( $line );
		} ) );

		if ( count( $woo_items ) !== count( $financial_octopus_lines ) ) {
			return $this->error( __( 'Het aantal oorspronkelijke WooCommerce-regels komt niet meer overeen met de financiële Octopus-factuurlijnen. De connector weigert een automatische creditnota om een verkeerde regel te voorkomen.', 'bros-webshop-connector-for-octopus' ), 'SOURCE_LINE_COUNT_MISMATCH' );
		}

		$map = array();
		foreach ( $woo_items as $index => $item_id ) {
			$line = isset( $financial_octopus_lines[ $index ] ) && is_array( $financial_octopus_lines[ $index ] ) ? $financial_octopus_lines[ $index ] : array();
			if ( empty( $line ) ) {
				return $this->error( __( 'Een oorspronkelijke Octopus-factuurlijn ontbreekt tijdens de refundcontrole.', 'bros-webshop-connector-for-octopus' ), 'SOURCE_LINE_MISSING' );
			}
			$map[ $item_id ] = $line;
		}

		return array( 'ok' => true, 'map' => $map );
	}

	/**
	 * Full amount-only refunds reverse the original Octopus invoice. Before that
	 * clone is written, verify that Octopus' own VAT recalculation would still
	 * land on the exact WooCommerce refund amount. A single-cent rounding gap may
	 * be repaired by adding hidden precision to one taxable source line.
	 */
	private function reconcile_full_clone_lines( array $lines, $refund_amount ) {
		$refund_amount = round( abs( (float) $refund_amount ), 2 );
		$grosses       = array();
		$predicted     = 0.0;
		$adjust_index  = null;
		$adjust_rate   = 0.0;

		foreach ( $lines as $index => $line ) {
			if ( $this->is_comment_line( $line ) ) {
				continue;
			}
			$quantity = isset( $line['count'] ) ? abs( (float) $line['count'] ) : 0.0;
			$unit      = isset( $line['unitPrice'] ) ? (float) $line['unitPrice'] : 0.0;
			$vat_code  = isset( $line['vatCodeKey'] ) ? (string) $line['vatCodeKey'] : '';
			if ( $quantity <= 0.000001 ) {
				return $this->error( __( 'De volledige creditnota bevat een financiële regel zonder bruikbaar aantal.', 'bros-webshop-connector-for-octopus' ), 'FULL_CLONE_QUANTITY_INVALID' );
			}

			$rate = $this->vat_rate_from_clone_code( $vat_code );
			if ( null === $rate ) {
				return $this->error( __( 'De volledige creditnota bevat een btw-code waarvan het percentage niet veilig kan worden afgeleid. De connector stopt vóór de write.', 'bros-webshop-connector-for-octopus' ), 'FULL_CLONE_VAT_RATE_UNKNOWN' );
			}
			$gross = $this->predicted_gross_for_unit_price( $unit, $quantity, $rate );
			$grosses[ $index ] = $gross;
			$predicted += $gross;
			if ( $rate > 0.0000001 && null === $adjust_index ) {
				$adjust_index = $index;
				$adjust_rate  = $rate;
			}
		}

		$predicted = round( $predicted, 2 );
		$delta_cents = (int) round( ( $refund_amount - $predicted ) * 100 );
		if ( 0 === $delta_cents ) {
			return array( 'ok' => true, 'lines' => $lines, 'adjusted' => false, 'adjustment_cents' => 0 );
		}
		if ( abs( $delta_cents ) > 1 || null === $adjust_index || $adjust_rate <= 0.0000001 ) {
			return $this->error( __( 'De volledige creditnota zou in Octopus niet exact aansluiten op het WooCommerce-refundbedrag. De connector stopt vóór de creditnota-write.', 'bros-webshop-connector-for-octopus' ), 'FULL_CLONE_ROUNDING_MISMATCH' );
		}

		$other_gross = $predicted - $grosses[ $adjust_index ];
		$target_line_gross = $refund_amount - $other_gross;
		$quantity = abs( (float) $lines[ $adjust_index ]['count'] );
		$precise_net = $target_line_gross / ( 1 + $adjust_rate );
		$lines[ $adjust_index ]['unitPrice'] = round( -1 * $precise_net / $quantity, 6 );
		$check_line = $this->predicted_gross_for_unit_price( $lines[ $adjust_index ]['unitPrice'], $quantity, $adjust_rate );
		$check_total = round( $other_gross + $check_line, 2 );
		if ( abs( $check_total - $refund_amount ) > 0.001 ) {
			return $this->error( __( 'De centcorrectie van de volledige creditnota kon niet exact worden opgelost. Er is niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ), 'FULL_CLONE_ROUNDING_UNRESOLVED' );
		}

		return array(
			'ok'               => true,
			'lines'            => $lines,
			'adjusted'         => true,
			'adjustment_cents' => $delta_cents,
		);
	}

	private function reverse_original_line( array $source_line ) {
		if ( $this->is_comment_line( $source_line ) ) {
			return array(
				'ok'   => true,
				'line' => array(
					'description' => substr( sanitize_text_field( (string) $source_line['description'] ), 0, 250 ),
				),
			);
		}

		$quantity = isset( $source_line['count'] ) ? (float) $source_line['count'] : 0.0;
		$price    = isset( $source_line['unitPrice'] ) ? (float) $source_line['unitPrice'] : 0.0;
		$vat      = isset( $source_line['vatCodeKey'] ) ? sanitize_text_field( (string) $source_line['vatCodeKey'] ) : '';
		$account  = isset( $source_line['bookingAccountNr'] ) ? absint( $source_line['bookingAccountNr'] ) : 0;
		if ( abs( $quantity ) < 0.000001 || '' === $vat || $account <= 0 ) {
			return $this->error( __( 'De oorspronkelijke Octopus-factuurlijn kan niet veilig worden omgekeerd.', 'bros-webshop-connector-for-octopus' ), 'SOURCE_LINE_INVALID' );
		}

		$line = array(
			'description'      => isset( $source_line['description'] ) ? substr( sanitize_text_field( (string) $source_line['description'] ), 0, 250 ) : __( 'Creditnota', 'bros-webshop-connector-for-octopus' ),
			'count'            => round( abs( $quantity ), 4 ),
			'unitPrice'        => round( -1 * $price, 6 ),
			'vatCodeKey'       => $vat,
			'bookingAccountNr' => $account,
		);
		if ( isset( $source_line['externProductNr'] ) && '' !== trim( (string) $source_line['externProductNr'] ) ) {
			$line['externProductNr'] = substr( sanitize_text_field( (string) $source_line['externProductNr'] ), 0, 100 );
		}
		return array( 'ok' => true, 'line' => $line );
	}

	private function is_comment_line( $line ) {
		if ( ! is_array( $line ) ) {
			return false;
		}
		$description = isset( $line['description'] ) ? trim( (string) $line['description'] ) : '';
		$quantity    = isset( $line['count'] ) ? abs( (float) $line['count'] ) : 0.0;
		$unit_price  = isset( $line['unitPrice'] ) ? abs( (float) $line['unitPrice'] ) : 0.0;
		$vat_code    = isset( $line['vatCodeKey'] ) ? trim( (string) $line['vatCodeKey'] ) : '';
		$account     = isset( $line['bookingAccountNr'] ) ? absint( $line['bookingAccountNr'] ) : 0;

		return '' !== $description
			&& $quantity <= 0.000001
			&& $unit_price <= 0.000001
			&& '' === $vat_code
			&& $account <= 0;
	}

	private function has_reverse_charge_comment( array $lines ) {
		foreach ( $lines as $line ) {
			if ( ! $this->is_comment_line( $line ) ) {
				continue;
			}
			$description = strtolower( trim( sanitize_text_field( (string) $line['description'] ) ) );
			if ( 'btw verlegd' === $description ) {
				return true;
			}
		}
		return false;
	}

	private function has_vcmd_line( array $lines ) {
		foreach ( $lines as $line ) {
			if ( is_array( $line ) && isset( $line['vatCodeKey'] ) && 'VCMD' === strtoupper( sanitize_text_field( (string) $line['vatCodeKey'] ) ) ) {
				return true;
			}
		}
		return false;
	}

	private function error( $message, $reason = 'UNSAFE_REFUND' ) {
		return array(
			'ok'      => false,
			'reason'  => sanitize_key( (string) $reason ),
			'message' => wp_strip_all_tags( (string) $message ),
		);
	}
}
