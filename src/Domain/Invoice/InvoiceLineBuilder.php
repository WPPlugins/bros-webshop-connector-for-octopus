<?php

namespace Bros\OctopusWooFree\Domain\Invoice;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Converts the financial WooCommerce order lines into Octopus invoice lines.
 *
 * WooCommerce's stored line totals after discounts and stored line tax
 * amounts remain the acceptance source-of-truth. v0.5.11 optionally resolves
 * a locally saved WooCommerce -> Octopus article mapping. The mapping never
 * replaces WooCommerce amounts or VAT. The only article identifier sent is
 * the documented InvoiceLineServiceData.externProductNr, and only when that
 * value is present on the selected Octopus article.
 */
final class InvoiceLineBuilder {
	/**
	 * Sentinel returned when a single WooCommerce line genuinely carries more
	 * than one *charging* tax rate (compound/multi-rate on one line). This build
	 * refuses to guess that case. The value is never a real VAT percentage and
	 * is intercepted before it can reach the Octopus product/VAT mapping.
	 */
	const COMPOUND_TAX_SENTINEL = -9999.0;

	/**
	 * Phase 2A fiscal stripping: B.R.O.S. Free supports only Belgian 21% VAT.
	 * This is the single rate every taxable line must resolve to.
	 */
	const FREE_REQUIRED_RATE = 21.0;

	public function build( $order, array $mapping, array $tax_context = array(), array $article_context = array() ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
			return $this->error( __( 'De WooCommerce-order kon niet worden gelezen.', 'bros-webshop-connector-for-octopus' ) );
		}

		$rate_map      = $this->order_tax_rates( $order );

		/*
		 * Hard Free guard, independent of whatever rates the admin's WooCommerce
		 * -> Octopus mapping table happens to contain: refuse the WHOLE order
		 * before building a single line when its taxable lines are not uniformly
		 * effective 21%. This runs before any per-line mapping and before any
		 * Octopus write, and never lets some lines through while others are
		 * refused - Free never creates a partial invoice. Per-line compound-tax
		 * detection (COMPOUND_TAX_SENTINEL below) is left to fire with its own
		 * specific message; this check steps aside for those lines.
		 */
		$free_rate_error = $this->validate_free_single_rate( $order, $rate_map );
		if ( null !== $free_rate_error ) {
			return $free_rate_error;
		}

		$lines         = array();
		$diagnostics   = array();
		$captured_net  = 0.0;
		$captured_tax  = 0.0;
		$rates         = array();
		$source_counts = array( 'line_item' => 0, 'shipping' => 0, 'fee' => 0 );
		$rounding_adjustment_count = 0;
		$rounding_adjustment_cents = 0;

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$quantity = (float) $item->get_quantity();
			$total    = (float) $item->get_total(); // Excl. tax, after WooCommerce discounts.
			$tax      = method_exists( $item, 'get_total_tax' ) ? (float) $item->get_total_tax() : 0.0;
			if ( $quantity <= 0 || ( abs( $total ) < 0.000001 && abs( $tax ) < 0.000001 ) ) {
				continue;
			}

			$tax_class = method_exists( $item, 'get_tax_class' ) ? sanitize_title( (string) $item->get_tax_class() ) : '';
			$rate      = $this->item_tax_rate( $item, $rate_map );
			if ( self::COMPOUND_TAX_SENTINEL === $rate ) {
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				return $this->error( sprintf( __( 'Product “%s” heeft in WooCommerce meerdere btw-tarieven op één regel (samengestelde btw). De connector verwerkt dit nog niet automatisch en heeft niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ), $item->get_name() ) );
			}
			$match = $this->find_mapping( $mapping, $tax_class, $rate );
			if ( ! $match ) {
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				return $this->error( sprintf( __( 'Geen bevestigde Octopus-mapping gevonden voor product “%1$s” met %2$s%% btw.', 'bros-webshop-connector-for-octopus' ), $item->get_name(), wc_format_localized_decimal( $rate ) ) );
			}

			$article   = $this->resolve_article_mapping( $item, $article_context );
			$precision = $this->cent_safe_unit_price( $total, $tax, $quantity, $rate );
			if ( empty( $precision['ok'] ) ) {
				return $precision;
			}
			$lines[] = $this->line( $item->get_name(), $quantity, $precision['unit_price'], $match, $article );
			$diag = $this->source_diagnostic( $item, 'line_item', $rate, $total, $tax, $article );
			$diag['unit_price_sent']  = (float) $precision['unit_price'];
			$diag['rounding_adjusted'] = ! empty( $precision['adjusted'] );
			$diagnostics[] = $diag;
			if ( ! empty( $precision['adjusted'] ) ) {
				$rounding_adjustment_count++;
				$rounding_adjustment_cents += (int) $precision['adjustment_cents'];
			}
			$captured_net += $total;
			$captured_tax += $tax;
			$rates[ $this->rate_key( $rate ) ] = $rate;
			$source_counts['line_item']++;
		}

		foreach ( $order->get_items( 'shipping' ) as $item ) {
			$total = (float) $item->get_total();
			$tax   = method_exists( $item, 'get_total_tax' ) ? (float) $item->get_total_tax() : 0.0;
			if ( abs( $total ) < 0.000001 && abs( $tax ) < 0.000001 ) {
				continue;
			}
			$rate  = $this->item_tax_rate( $item, $rate_map );
			if ( self::COMPOUND_TAX_SENTINEL === $rate ) {
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				return $this->error( sprintf( __( 'Verzendkosten “%s” hebben in WooCommerce meerdere btw-tarieven op één regel (samengestelde btw). De connector verwerkt dit nog niet automatisch en heeft niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ), $item->get_name() ) );
			}
			$match = $this->find_mapping( $mapping, '', $rate );
			if ( ! $match ) {
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				return $this->error( sprintf( __( 'Geen bevestigde Octopus-mapping gevonden voor verzendkosten met %s%% btw. B.R.O.S. gebruikt het WooCommerce-tarief ongewijzigd en boekt pas wanneer dit profiel aan Octopus is gekoppeld.', 'bros-webshop-connector-for-octopus' ), wc_format_localized_decimal( $rate ) ) );
			}
			$precision = $this->cent_safe_unit_price( $total, $tax, 1.0, $rate );
			if ( empty( $precision['ok'] ) ) {
				return $precision;
			}
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$lines[] = $this->line( sprintf( __( 'Verzendkosten - %s', 'bros-webshop-connector-for-octopus' ), $item->get_name() ), 1.0, $precision['unit_price'], $match, array() );
			$diag = $this->source_diagnostic( $item, 'shipping', $rate, $total, $tax );
			$diag['unit_price_sent']   = (float) $precision['unit_price'];
			$diag['rounding_adjusted'] = ! empty( $precision['adjusted'] );
			$diagnostics[] = $diag;
			if ( ! empty( $precision['adjusted'] ) ) {
				$rounding_adjustment_count++;
				$rounding_adjustment_cents += (int) $precision['adjustment_cents'];
			}
			$captured_net += $total;
			$captured_tax += $tax;
			$rates[ $this->rate_key( $rate ) ] = $rate;
			$source_counts['shipping']++;
		}

		foreach ( $order->get_items( 'fee' ) as $item ) {
			$total = (float) $item->get_total();
			$tax   = method_exists( $item, 'get_total_tax' ) ? (float) $item->get_total_tax() : 0.0;
			if ( abs( $total ) < 0.000001 && abs( $tax ) < 0.000001 ) {
				continue;
			}
			$rate  = $this->item_tax_rate( $item, $rate_map );
			if ( self::COMPOUND_TAX_SENTINEL === $rate ) {
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				return $this->error( sprintf( __( 'Kostenregel “%s” heeft in WooCommerce meerdere btw-tarieven op één regel (samengestelde btw). De connector verwerkt dit nog niet automatisch en heeft niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ), $item->get_name() ) );
			}
			$match = $this->find_mapping( $mapping, '', $rate );
			if ( ! $match ) {
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				return $this->error( sprintf( __( 'Geen bevestigde Octopus-mapping gevonden voor kostenregel “%1$s” met %2$s%% btw. B.R.O.S. gebruikt het WooCommerce-tarief ongewijzigd en boekt pas wanneer dit profiel aan Octopus is gekoppeld.', 'bros-webshop-connector-for-octopus' ), $item->get_name(), wc_format_localized_decimal( $rate ) ) );
			}
			$precision = $this->cent_safe_unit_price( $total, $tax, 1.0, $rate );
			if ( empty( $precision['ok'] ) ) {
				return $precision;
			}
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$lines[] = $this->line( sprintf( __( 'Kosten - %s', 'bros-webshop-connector-for-octopus' ), $item->get_name() ), 1.0, $precision['unit_price'], $match, array() );
			$diag = $this->source_diagnostic( $item, 'fee', $rate, $total, $tax );
			$diag['unit_price_sent']   = (float) $precision['unit_price'];
			$diag['rounding_adjusted'] = ! empty( $precision['adjusted'] );
			$diagnostics[] = $diag;
			if ( ! empty( $precision['adjusted'] ) ) {
				$rounding_adjustment_count++;
				$rounding_adjustment_cents += (int) $precision['adjustment_cents'];
			}
			$captured_net += $total;
			$captured_tax += $tax;
			$rates[ $this->rate_key( $rate ) ] = $rate;
			$source_counts['fee']++;
		}

		if ( empty( $lines ) ) {
			return $this->error( __( 'De order bevat geen factureerbare regels met een positief of negatief bedrag.', 'bros-webshop-connector-for-octopus' ) );
		}

		$coupons = method_exists( $order, 'get_coupon_codes' ) ? array_values( array_filter( array_map( 'sanitize_text_field', (array) $order->get_coupon_codes() ) ) ) : array();
		$rates   = array_values( $rates );
		sort( $rates, SORT_NUMERIC );

		return array(
			'ok'                => true,
			'tax_route'         => isset( $tax_context['route'] ) ? sanitize_key( (string) $tax_context['route'] ) : '',
			'lines'             => $lines,
			'diagnostics'       => $diagnostics,
			'captured_net'      => round( $captured_net, 2 ),
			'captured_tax'      => round( $captured_tax, 2 ),
			'captured_gross'    => round( $captured_net + $captured_tax, 2 ),
			'vat_rates'         => $rates,
			'source_counts'     => $source_counts,
			'coupon_codes'      => $coupons,
			'discount_total'    => method_exists( $order, 'get_discount_total' ) ? round( (float) $order->get_discount_total(), 2 ) : 0.0,
			'discount_tax'      => method_exists( $order, 'get_discount_tax' ) ? round( (float) $order->get_discount_tax(), 2 ) : 0.0,
			'woo_total'         => method_exists( $order, 'get_total' ) ? round( (float) $order->get_total(), 2 ) : 0.0,
			'rounding_adjustment_count' => $rounding_adjustment_count,
			'rounding_adjustment_cents' => $rounding_adjustment_cents,
		);
	}

	/**
	 * Legacy estimator kept for compatibility/diagnostics. V0.4.0 processing
	 * uses captured_gross from WooCommerce's stored financial lines instead.
	 */
	public function estimated_gross_total( array $lines, array $mapping ) {
		$total = 0.0;
		foreach ( $lines as $line ) {
			if ( $this->is_comment_line( $line ) ) {
				continue;
			}
			if ( ! is_array( $line ) || ! isset( $line['count'], $line['unitPrice'], $line['vatCodeKey'] ) ) {
				continue;
			}
			$net  = (float) $line['count'] * (float) $line['unitPrice'];
			$rate = $this->rate_for_vat_code( $mapping, (string) $line['vatCodeKey'] );
			$total += $net * ( 1 + ( $rate / 100 ) );
		}
		return round( $total, 2 );
	}

	/**
	 * Keep WooCommerce gross authoritative when Octopus would otherwise round a
	 * taxable line one cent away from the stored WooCommerce net + VAT.
	 *
	 * This only changes hidden unit-price precision. VAT code, account, quantity
	 * and WooCommerce totals remain unchanged. Differences larger than one cent
	 * are not treated as rounding and stop before the invoice write.
	 */
	private function cent_safe_unit_price( $net_total, $tax_total, $quantity, $rate_percent ) {
		$quantity = abs( (float) $quantity );
		if ( $quantity <= 0.000001 ) {
			return $this->error( __( 'Een factureerbare regel bevat geen bruikbaar aantal.', 'bros-webshop-connector-for-octopus' ) );
		}

		$net_total    = (float) $net_total;
		$tax_total    = (float) $tax_total;
		$rate_percent = (float) $rate_percent;
		$default_unit = round( $net_total / $quantity, 6 );
		$target_gross = round( abs( $net_total ) + abs( $tax_total ), 2 );
		$default_gross = round( abs( $default_unit * $quantity ) * ( 1 + ( $rate_percent / 100 ) ), 2 );
		$delta_cents = (int) round( ( $target_gross - $default_gross ) * 100 );

		if ( 0 === $delta_cents ) {
			return array(
				'ok'               => true,
				'unit_price'       => $default_unit,
				'predicted_gross'  => $default_gross,
				'adjusted'         => false,
				'adjustment_cents' => 0,
			);
		}

		if ( abs( $delta_cents ) > 1 ) {
			return $this->error( __( 'WooCommerce en de verwachte Octopus-btwberekening verschillen met meer dan één cent. De connector behandelt dit niet als afronding en schrijft geen factuur.', 'bros-webshop-connector-for-octopus' ) );
		}

		if ( $rate_percent <= 0.000001 ) {
			return $this->error( __( 'Een 0%-regel wijkt één cent af van het WooCommerce-bedrag. Zonder btw-herberekening is dat geen veilige afrondingscorrectie; de connector stopt.', 'bros-webshop-connector-for-octopus' ) );
		}

		$sign = $net_total < 0 ? -1 : 1;
		$precise_net = $target_gross / ( 1 + ( $rate_percent / 100 ) );
		$candidate = round( $sign * $precise_net / $quantity, 6 );
		$candidate_gross = round( abs( $candidate * $quantity ) * ( 1 + ( $rate_percent / 100 ) ), 2 );

		if ( abs( $candidate_gross - $target_gross ) > 0.001 ) {
			return $this->error( __( 'De centcorrectie kon de factuurregel niet exact op hetzelfde WooCommerce-bedrag brengen. De connector schrijft geen factuur.', 'bros-webshop-connector-for-octopus' ) );
		}

		return array(
			'ok'               => true,
			'unit_price'       => $candidate,
			'predicted_gross'  => $candidate_gross,
			'adjusted'         => true,
			'adjustment_cents' => $delta_cents,
		);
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

	private function line( $description, $quantity, $unit_price, array $mapping, array $article = array() ) {
		$line = array(
			'description'      => substr( sanitize_text_field( (string) $description ), 0, 250 ),
			'count'            => round( (float) $quantity, 4 ),
			'unitPrice'        => round( (float) $unit_price, 6 ),
			'vatCodeKey'       => sanitize_text_field( (string) $mapping['vat_code'] ),
			'bookingAccountNr' => absint( $mapping['account_number'] ),
		);

		// Official Octopus InvoiceLineServiceData exposes externProductNr as the
		// optional external article reference. It does NOT document productKey
		// or articleCode on invoice lines. Never invent an undocumented field.
		if ( ! empty( $article['send_reference'] ) && ! empty( $article['extern_product_nr'] ) ) {
			$line['externProductNr'] = substr( sanitize_text_field( (string) $article['extern_product_nr'] ), 0, 100 );
		}

		return $line;
	}

	private function source_diagnostic( $item, $source_type, $rate, $net_total, $tax_total, array $article = array() ) {
		$product      = is_object( $item ) && method_exists( $item, 'get_product' ) ? $item->get_product() : false;
		$product_id   = is_object( $item ) && method_exists( $item, 'get_product_id' ) ? absint( $item->get_product_id() ) : 0;
		$variation_id = is_object( $item ) && method_exists( $item, 'get_variation_id' ) ? absint( $item->get_variation_id() ) : 0;
		$sku          = $product && method_exists( $product, 'get_sku' ) ? sanitize_text_field( (string) $product->get_sku() ) : '';
		$name         = is_object( $item ) && method_exists( $item, 'get_name' ) ? sanitize_text_field( (string) $item->get_name() ) : '';

		return array(
			'source_type'                => sanitize_key( (string) $source_type ),
			'woo_product_id'             => $product_id,
			'woo_variation_id'           => $variation_id,
			'woo_sku'                    => substr( $sku, 0, 100 ),
			'woo_name'                   => substr( $name, 0, 250 ),
			'woo_tax_rate'               => round( (float) $rate, 4 ),
			'woo_net_total'              => round( (float) $net_total, 2 ),
			'woo_tax_total'              => round( (float) $tax_total, 2 ),
			'octopus_article_mapped'     => ! empty( $article['mapped'] ),
			'octopus_article_sent'       => ! empty( $article['send_reference'] ),
			'octopus_article_key'        => isset( $article['product_key'] ) ? absint( $article['product_key'] ) : 0,
			'octopus_article_code'       => isset( $article['code'] ) ? substr( sanitize_text_field( (string) $article['code'] ), 0, 100 ) : '',
			'octopus_extern_product_nr'  => isset( $article['extern_product_nr'] ) ? substr( sanitize_text_field( (string) $article['extern_product_nr'] ), 0, 100 ) : '',
			'octopus_article_warning'    => isset( $article['warning'] ) ? substr( sanitize_text_field( (string) $article['warning'] ), 0, 250 ) : '',
		);
	}



	/**
	 * Resolve an optional local WooCommerce -> Octopus product mapping.
	 *
	 * Variation mapping wins. If no variation mapping exists, the parent
	 * WooCommerce product mapping is used. This method performs no API call.
	 */
	private function resolve_article_mapping( $item, array $context ) {
		$mappings = isset( $context['mappings'] ) && is_array( $context['mappings'] ) ? $context['mappings'] : array();
		$products = isset( $context['products'] ) && is_array( $context['products'] ) ? $context['products'] : array();

		if ( empty( $mappings ) ) {
			return array( 'mapped' => false, 'send_reference' => false );
		}

		$product_id   = is_object( $item ) && method_exists( $item, 'get_product_id' ) ? absint( $item->get_product_id() ) : 0;
		$variation_id = is_object( $item ) && method_exists( $item, 'get_variation_id' ) ? absint( $item->get_variation_id() ) : 0;
		$mapping      = null;

		if ( $variation_id > 0 && isset( $mappings[ (string) $variation_id ] ) && is_array( $mappings[ (string) $variation_id ] ) ) {
			$mapping = $mappings[ (string) $variation_id ];
		} elseif ( $product_id > 0 && isset( $mappings[ (string) $product_id ] ) && is_array( $mappings[ (string) $product_id ] ) ) {
			$mapping = $mappings[ (string) $product_id ];
		}

		if ( ! is_array( $mapping ) ) {
			return array( 'mapped' => false, 'send_reference' => false );
		}

		$product_key = isset( $mapping['octopus_product_key'] ) ? absint( $mapping['octopus_product_key'] ) : 0;
		if ( $product_key <= 0 ) {
			return array(
				'mapped'         => true,
				'send_reference' => false,
				'warning'        => __( 'De opgeslagen artikelmapping bevat geen geldige Octopus-productkey; de vrije factuurlijn blijft actief.', 'bros-webshop-connector-for-octopus' ),
			);
		}

		$catalog_product = null;
		foreach ( $products as $product ) {
			if ( is_array( $product ) && isset( $product['product_key'] ) && absint( $product['product_key'] ) === $product_key ) {
				$catalog_product = $product;
				break;
			}
		}

		if ( ! is_array( $catalog_product ) ) {
			return array(
				'mapped'         => true,
				'send_reference' => false,
				'product_key'    => $product_key,
				'code'           => isset( $mapping['code'] ) ? sanitize_text_field( (string) $mapping['code'] ) : '',
				'warning'        => __( 'Het gekoppelde Octopus-artikel staat niet meer in het lokale artikeloverzicht; de vrije factuurlijn blijft actief totdat het overzicht gecontroleerd is.', 'bros-webshop-connector-for-octopus' ),
			);
		}

		$catalog_extern = isset( $catalog_product['extern_product_nr'] ) ? trim( sanitize_text_field( (string) $catalog_product['extern_product_nr'] ) ) : '';
		$saved_extern   = isset( $mapping['extern_product_nr'] ) ? trim( sanitize_text_field( (string) $mapping['extern_product_nr'] ) ) : '';
		$active         = ! empty( $catalog_product['active'] );

		/*
		 * v0.5.43: the mapping stores an explicitly confirmed Extern Product Nr.
		 * This makes invoice creation independent from a stale local Products
		 * snapshot. If a newer snapshot contains a different non-empty value,
		 * fail closed for the article reference instead of sending an ambiguous ID.
		 */
		$extern = '' !== $saved_extern ? $saved_extern : $catalog_extern;
		$extern_conflict = '' !== $saved_extern && '' !== $catalog_extern && $saved_extern !== $catalog_extern;

		$result = array(
			'mapped'             => true,
			'send_reference'     => $active && '' !== $extern && ! $extern_conflict,
			'product_key'        => $product_key,
			'code'               => isset( $catalog_product['code'] ) ? sanitize_text_field( (string) $catalog_product['code'] ) : '',
			'description'        => isset( $catalog_product['description'] ) ? sanitize_text_field( (string) $catalog_product['description'] ) : '',
			'extern_product_nr'  => $extern,
			'active'             => $active,
		);

		if ( ! $active ) {
			$result['warning'] = __( 'Het gekoppelde Octopus-artikel is inactief; er wordt geen artikelreferentie verstuurd en de financiële factuurlijn blijft zelfstandig.', 'bros-webshop-connector-for-octopus' );
		} elseif ( $extern_conflict ) {
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			$result['warning'] = sprintf( __( 'De lokaal bevestigde Extern Product Nr. (%1$s) wijkt af van het actuele lokale Octopus-overzicht (%2$s). Controleer de productkoppeling; er wordt uit veiligheid geen artikelreferentie verstuurd.', 'bros-webshop-connector-for-octopus' ), $saved_extern, $catalog_extern );
		} elseif ( '' === $extern ) {
			$result['warning'] = __( 'Voor het gekoppelde Octopus-artikel is nog geen Extern Product Nr. bevestigd. Vul dit op Productkoppelingen exact in zoals het in Octopus staat.', 'bros-webshop-connector-for-octopus' );
		}

		return $result;
	}


	private function country_name_for_code( $country ) {
		if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) && is_object( WC()->countries ) && method_exists( WC()->countries, 'get_countries' ) ) {
			$countries = WC()->countries->get_countries();
			if ( isset( $countries[ $country ] ) ) {
				return sanitize_text_field( (string) $countries[ $country ] );
			}
		}
		return '';
	}

	private function find_mapping( array $mapping, $tax_class, $rate, $base_only = false ) {
		$tax_class  = sanitize_title( (string) $tax_class );
		$candidates = array();
		$has_scope_metadata = false;
		if ( $base_only ) {
			foreach ( $mapping as $scope_row ) {
				if ( is_array( $scope_row ) && array_key_exists( 'is_base_rate', $scope_row ) ) {
					$has_scope_metadata = true;
					break;
				}
			}
		}

		foreach ( $mapping as $row ) {
			if ( ! is_array( $row ) || empty( $row['vat_code'] ) || empty( $row['account_number'] ) ) {
				continue;
			}
			if ( $base_only && $has_scope_metadata && empty( $row['is_base_rate'] ) ) {
				continue;
			}
			if ( abs( (float) $row['rate'] - (float) $rate ) > 0.01 ) {
				continue;
			}
			$candidates[] = $row;
			if ( isset( $row['class_slug'] ) && sanitize_title( (string) $row['class_slug'] ) === $tax_class ) {
				return $row;
			}
		}

		return 1 === count( $candidates ) ? reset( $candidates ) : null;
	}


	private function order_tax_rates( $order ) {
		$map = array();
		foreach ( $order->get_items( 'tax' ) as $tax_item ) {
			if ( ! is_object( $tax_item ) || ! method_exists( $tax_item, 'get_rate_id' ) ) {
				continue;
			}
			$id   = absint( $tax_item->get_rate_id() );
			$rate = method_exists( $tax_item, 'get_rate_percent' ) ? (float) $tax_item->get_rate_percent() : 0.0;
			if ( $id > 0 ) {
				$map[ $id ] = $rate;
			}
		}
		return $map;
	}

	private function item_tax_rate( $item, array $rate_map ) {
		if ( ! is_object( $item ) || ! method_exists( $item, 'get_taxes' ) ) {
			return 0.0;
		}

		$taxes  = $item->get_taxes();
		$totals = is_array( $taxes ) && isset( $taxes['total'] ) && is_array( $taxes['total'] ) ? $taxes['total'] : array();

		// On a mixed-VAT order WooCommerce writes every order-level tax rate id
		// into each line's stored tax array, leaving the rates that do NOT apply
		// to this line as '' or 0. We must therefore key off the tax AMOUNT, not
		// the mere presence of a rate id, otherwise a plain 6% line on a
		// 6%+21% order looks like a compound line and hits the sentinel.
		$charging_ids = array(); // rate ids that actually charged tax on this line.
		$present_ids  = array(); // valid rate ids present for this line (incl. 0%).
		foreach ( $totals as $rate_id => $amount ) {
			$rate_id = absint( $rate_id );
			if ( 0 === $rate_id ) {
				continue;
			}
			// A non-applicable rate is stored as an empty string by WooCommerce.
			if ( '' === (string) $amount ) {
				continue;
			}
			$present_ids[ $rate_id ] = true;
			if ( abs( (float) $amount ) > 0.000001 ) {
				$charging_ids[ $rate_id ] = true;
			}
		}

		$charging = array_keys( $charging_ids );

		// Exactly one rate actually charged tax -> that is this line's VAT rate.
		if ( 1 === count( $charging ) && isset( $rate_map[ $charging[0] ] ) ) {
			return (float) $rate_map[ $charging[0] ];
		}

		// More than one rate genuinely charged tax on the same line: a real
		// compound/multi-rate line. This build refuses to guess it.
		if ( count( $charging ) > 1 ) {
			return self::COMPOUND_TAX_SENTINEL;
		}

		// No rate charged tax (0%-rated line). A single present rate id yields
		// its (0%) rate; anything else is treated as 0%.
		$present = array_keys( $present_ids );
		if ( 1 === count( $present ) && isset( $rate_map[ $present[0] ] ) ) {
			return (float) $rate_map[ $present[0] ];
		}

		return 0.0;
	}

	private function rate_for_vat_code( array $mapping, $vat_code ) {
		foreach ( $mapping as $row ) {
			if ( is_array( $row ) && isset( $row['vat_code'] ) && (string) $row['vat_code'] === (string) $vat_code ) {
				return isset( $row['rate'] ) ? (float) $row['rate'] : 0.0;
			}
		}
		return 0.0;
	}

	private function rate_key( $rate ) {
		return number_format( (float) $rate, 4, '.', '' );
	}

	/**
	 * Phase 2A fiscal stripping: refuse the whole order up front when its
	 * taxable lines (line items, shipping, fees - the same items and the same
	 * zero-amount skip rule as the main loops below) are not uniformly
	 * effective 21% Belgian VAT. Returns null when the order is fine (single
	 * 21% rate, or no taxable lines yet to judge) or when a line is itself
	 * compound/multi-rate - that specific, more precise message is left to the
	 * existing per-line COMPOUND_TAX_SENTINEL check in the main loops.
	 */
	private function validate_free_single_rate( $order, array $rate_map ) {
		$rates = array();

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$quantity = (float) $item->get_quantity();
			$total    = (float) $item->get_total();
			$tax      = method_exists( $item, 'get_total_tax' ) ? (float) $item->get_total_tax() : 0.0;
			if ( $quantity <= 0 || ( abs( $total ) < 0.000001 && abs( $tax ) < 0.000001 ) ) {
				continue;
			}
			$rate = $this->item_tax_rate( $item, $rate_map );
			if ( self::COMPOUND_TAX_SENTINEL === $rate ) {
				return null;
			}
			$rates[ $this->rate_key( $rate ) ] = round( (float) $rate, 4 );
		}

		foreach ( array( 'shipping', 'fee' ) as $item_type ) {
			foreach ( $order->get_items( $item_type ) as $item ) {
				$total = (float) $item->get_total();
				$tax   = method_exists( $item, 'get_total_tax' ) ? (float) $item->get_total_tax() : 0.0;
				if ( abs( $total ) < 0.000001 && abs( $tax ) < 0.000001 ) {
					continue;
				}
				$rate = $this->item_tax_rate( $item, $rate_map );
				if ( self::COMPOUND_TAX_SENTINEL === $rate ) {
					return null;
				}
				$rates[ $this->rate_key( $rate ) ] = round( (float) $rate, 4 );
			}
		}

		if ( count( $rates ) > 1 ) {
			ksort( $rates, SORT_NUMERIC );
			return $this->error(
				sprintf(
					/* translators: %s: the VAT rates found on the order, for example "6% / 21%". */
					__( 'Deze bestelling gebruikt gemengde btw-tarieven (%s). De gratis editie verwerkt alleen Belgische verkopen met 21%% btw. Er is geen factuur in Octopus aangemaakt. Je kunt deze verkoop via je gebruikelijke boekhoudproces verwerken.', 'bros-webshop-connector-for-octopus' ),
					implode( ' / ', array_map( static function ( $rate ) { return wc_format_localized_decimal( $rate ) . '%'; }, $rates ) )
				),
				'FREE_MIXED_VAT'
			);
		}

		if ( 1 === count( $rates ) ) {
			$only_rate = reset( $rates );
			if ( abs( $only_rate - self::FREE_REQUIRED_RATE ) > 0.01 ) {
				return $this->error(
					sprintf(
						/* translators: %s: the VAT rate of the order, for example "6". */
						__( 'Deze bestelling gebruikt %s%% btw. De gratis editie verwerkt alleen Belgische verkopen met 21%% btw. Er is geen factuur in Octopus aangemaakt. Je kunt deze verkoop via je gebruikelijke boekhoudproces verwerken.', 'bros-webshop-connector-for-octopus' ),
						wc_format_localized_decimal( $only_rate )
					),
					'FREE_VAT_RATE_NOT_SUPPORTED'
				);
			}
		}

		return null;
	}

	private function error( $message, $reason = '' ) {
		return array( 'ok' => false, 'message' => sanitize_text_field( $message ), 'lines' => array(), 'reason' => sanitize_key( (string) $reason ) );
	}
}
