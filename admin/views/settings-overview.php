<?php
/**
 * Permanent post-install settings overview introduced in v0.6.2.
 * The guided wizard remains available through mode=wizard, but normal
 * settings visits land here so customers can see all configurable areas.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$meta = isset( $state['meta'] ) && is_array( $state['meta'] ) ? $state['meta'] : array();
$credit_journal_key = isset( $meta['octopus_selected_credit_journal_key'] ) ? strtoupper( sanitize_text_field( (string) $meta['octopus_selected_credit_journal_key'] ) ) : strtoupper( (string) $selected_journal_key );
$credit_journal_name = isset( $meta['octopus_selected_credit_journal_name'] ) ? sanitize_text_field( (string) $meta['octopus_selected_credit_journal_name'] ) : sanitize_text_field( (string) $selected_journal_name );
$unit_price_confirmed = ! empty( $meta['octopus_unit_price_4dp_confirmed'] );
$batch_scope_confirmed = ! empty( $meta['octopus_batch_journal_scope_confirmed'] );
$journal_safety_notice = isset( $_GET['journal_safety'] ) ? sanitize_key( wp_unslash( $_GET['journal_safety'] ) ) : '';
$settings_notice = isset( $_GET['settings_notice'] ) ? sanitize_key( wp_unslash( $_GET['settings_notice'] ) ) : '';
$settings_url = admin_url( 'admin.php?page=bros-octopus-free-settings' );
$start_url = admin_url( 'admin.php?page=bros-octopus-free-connector' );
$product_url = admin_url( 'admin.php?page=bros-octopus-free-product-mappings' );
$version_date = defined( 'BROS_OCTOPUS_FREE_BUILD_DATE' ) ? wp_date( 'd/m/Y', strtotime( BROS_OCTOPUS_FREE_BUILD_DATE ) ) : '';
$connection_label = ( 'oauth' === $auth_method || $oauth_connected ) ? __( 'Veilig verbonden met Octopus', 'bros-webshop-connector-for-octopus' ) : __( 'Niet verbonden', 'bros-webshop-connector-for-octopus' );
$mapping_count = is_array( $saved_mapping ) ? count( $saved_mapping ) : 0;
?>
<div class="wrap bros-octopus-free-admin">
	<div class="bros-octopus-free-shell bros-octopus-free-settings-shell">
		<header class="bros-octopus-free-header bros-octopus-free-header--compact">
			<div>
				<p class="bros-octopus-free-kicker"><?php echo esc_html__( 'Door B.R.O.S. Systeemdenker', 'bros-webshop-connector-for-octopus' ); ?></p>
				<h1><?php echo esc_html__( 'B.R.O.S. Webshop Connector for Octopus', 'bros-webshop-connector-for-octopus' ); ?></h1>
				<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
				<p class="bros-octopus-free-subtitle"><?php echo esc_html__( 'Instellingen', 'bros-webshop-connector-for-octopus' ); ?> · <?php echo esc_html( sprintf( __( 'Versie %s', 'bros-webshop-connector-for-octopus' ), BROS_OCTOPUS_FREE_VERSION ) ); ?><?php if ( '' !== $version_date ) : ?> · <?php echo esc_html( sprintf( __( 'Bijgewerkt %s', 'bros-webshop-connector-for-octopus' ), $version_date ) ); ?><?php endif; ?></p>
			</div>
			<?php $help_topic = 'settings'; include BROS_OCTOPUS_FREE_DIR . 'admin/views/help-menu.php'; ?>
		</header>

		<?php if ( 'document_naming_saved' === $settings_notice ) : ?>
			<div class="bros-octopus-free-next-step bros-octopus-free-next-step--success"><strong><?php echo esc_html__( 'Documentinstellingen opgeslagen.', 'bros-webshop-connector-for-octopus' ); ?></strong></div>
		<?php endif; ?>
		<?php if ( 'saved' === $journal_safety_notice ) : ?>
			<div class="bros-octopus-free-next-step bros-octopus-free-next-step--success"><strong><?php echo esc_html__( 'Octopus-controle voltooid en opgeslagen.', 'bros-webshop-connector-for-octopus' ); ?></strong></div>
		<?php elseif ( 'partial' === $journal_safety_notice ) : ?>
			<div class="bros-octopus-free-next-step bros-octopus-free-next-step--warning"><strong><?php echo esc_html__( 'Je bevestiging is bewaard. Bevestig ook het andere controlepunt om deze controle af te ronden.', 'bros-webshop-connector-for-octopus' ); ?></strong></div>
		<?php endif; ?>

		<section class="bros-octopus-free-card bros-octopus-free-settings-intro">
			<div>
				<h2><?php echo esc_html__( 'Alle connectorinstellingen op één plaats', 'bros-webshop-connector-for-octopus' ); ?></h2>
				<p><?php echo esc_html__( 'Bekijk hier je huidige configuratie. Gebruik “Wijzigen” alleen bij het onderdeel dat je wilt aanpassen; je hoeft de volledige installatiewizard niet opnieuw te doorlopen.', 'bros-webshop-connector-for-octopus' ); ?></p>
			</div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="bros_octopus_free_navigate" />
				<input type="hidden" name="target_step" value="welcome" />
				<?php wp_nonce_field( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' ); ?>
				<?php submit_button( __( 'Installatiewizard opnieuw doorlopen', 'bros-webshop-connector-for-octopus' ), 'secondary', 'submit', false ); ?>
			</form>
		</section>

		<div class="bros-octopus-free-settings-grid">
			<section id="octopus" class="bros-octopus-free-card bros-octopus-free-settings-card">
				<div class="bros-octopus-free-settings-card__head">
					<div><span class="bros-octopus-free-settings-eyebrow"><?php echo esc_html__( 'Octopus', 'bros-webshop-connector-for-octopus' ); ?></span><h2><?php echo esc_html__( 'Verbinding & administratie', 'bros-webshop-connector-for-octopus' ); ?></h2></div>
					<span class="bros-octopus-free-inline-status bros-octopus-free-inline-status--ok">✓ <?php echo esc_html__( 'Verbonden', 'bros-webshop-connector-for-octopus' ); ?></span>
				</div>
				<dl class="bros-octopus-free-definition-list">
					<dt><?php echo esc_html__( 'Administratie', 'bros-webshop-connector-for-octopus' ); ?></dt><dd><?php echo esc_html( $selected_label ); ?></dd>
					<dt><?php echo esc_html__( 'Verbinding', 'bros-webshop-connector-for-octopus' ); ?></dt><dd><?php echo esc_html( $connection_label ); ?></dd>
				</dl>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bros-octopus-free-settings-action">
					<input type="hidden" name="action" value="bros_octopus_free_navigate" /><input type="hidden" name="target_step" value="octopus_connect" />
					<?php wp_nonce_field( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' ); ?>
					<?php submit_button( __( 'Wijzigen', 'bros-webshop-connector-for-octopus' ), 'secondary', 'submit', false ); ?>
				</form>
			</section>

			<section id="boekjaar-dagboeken" class="bros-octopus-free-card bros-octopus-free-settings-card">
				<div class="bros-octopus-free-settings-card__head"><div><span class="bros-octopus-free-settings-eyebrow"><?php echo esc_html__( 'Boekhouding', 'bros-webshop-connector-for-octopus' ); ?></span><h2><?php echo esc_html__( 'Boekjaar & dagboeken', 'bros-webshop-connector-for-octopus' ); ?></h2></div></div>
				<dl class="bros-octopus-free-definition-list">
					<dt><?php echo esc_html__( 'Boekjaar', 'bros-webshop-connector-for-octopus' ); ?></dt><dd><?php echo esc_html( $selected_bookyear_label ); ?></dd>
					<dt><?php echo esc_html__( 'Verkoopfacturen', 'bros-webshop-connector-for-octopus' ); ?></dt><dd><?php echo esc_html( $selected_journal_key . ( $selected_journal_name ? ' - ' . $selected_journal_name : '' ) ); ?></dd>
					<dt><?php echo esc_html__( 'Creditnota’s', 'bros-webshop-connector-for-octopus' ); ?></dt><dd><?php echo esc_html( $credit_journal_key . ( $credit_journal_name ? ' - ' . $credit_journal_name : '' ) . ( $credit_journal_key === strtoupper( (string) $selected_journal_key ) ? ' (' . __( 'zelfde dagboek', 'bros-webshop-connector-for-octopus' ) . ')' : '' ) ); ?></dd>
				</dl>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bros-octopus-free-settings-action">
					<input type="hidden" name="action" value="bros_octopus_free_navigate" /><input type="hidden" name="target_step" value="accounting_setup" />
					<?php wp_nonce_field( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' ); ?>
					<?php submit_button( __( 'Dagboeken wijzigen', 'bros-webshop-connector-for-octopus' ), 'secondary', 'submit', false ); ?>
				</form>
			</section>

			<section id="boekhoudinstellingen" class="bros-octopus-free-card bros-octopus-free-settings-card bros-octopus-free-settings-card--wide">
				<div class="bros-octopus-free-settings-card__head">
					<div><span class="bros-octopus-free-settings-eyebrow"><?php echo esc_html__( 'Btw & rekeningen', 'bros-webshop-connector-for-octopus' ); ?></span><h2><?php echo esc_html__( 'Boekhoudinstellingen', 'bros-webshop-connector-for-octopus' ); ?></h2></div>
					<span class="bros-octopus-free-inline-status <?php echo ! empty( $saved_mapping ) ? 'bros-octopus-free-inline-status--ok' : 'bros-octopus-free-inline-status--warning'; ?>"><?php echo ! empty( $saved_mapping ) ? '✓ ' . esc_html__( 'Ingesteld', 'bros-webshop-connector-for-octopus' ) : '! ' . esc_html__( 'Controleren', 'bros-webshop-connector-for-octopus' ); ?></span>
				</div>
				<div class="bros-octopus-free-route-status-list bros-octopus-free-route-status-list--settings">
					<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
					<div class="<?php echo ! empty( $saved_mapping ) ? 'is-ok' : 'is-warning'; ?>"><span><?php echo ! empty( $saved_mapping ) ? '✓' : '!'; ?></span><strong><?php echo esc_html__( 'België 21%', 'bros-webshop-connector-for-octopus' ); ?></strong><small><?php echo esc_html( ! empty( $saved_mapping ) ? sprintf( _n( '%d koppeling automatisch ingesteld', '%d koppelingen automatisch ingesteld', $mapping_count, 'bros-webshop-connector-for-octopus' ), $mapping_count ) : __( 'Nog niet ingesteld', 'bros-webshop-connector-for-octopus' ) ); ?></small></div>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bros-octopus-free-settings-action">
					<input type="hidden" name="action" value="bros_octopus_free_navigate" /><input type="hidden" name="target_step" value="accounting_setup" />
					<?php wp_nonce_field( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' ); ?>
					<?php submit_button( __( 'Boekjaar & dagboeken wijzigen', 'bros-webshop-connector-for-octopus' ), 'secondary', 'submit', false ); ?>
				</form>
			</section>

			<section id="factuurverzending" class="bros-octopus-free-card bros-octopus-free-settings-card bros-octopus-free-settings-card--wide">
				<div class="bros-octopus-free-settings-card__head">
					<div><span class="bros-octopus-free-settings-eyebrow"><?php echo esc_html__( 'Aflevering', 'bros-webshop-connector-for-octopus' ); ?></span><h2><?php echo esc_html__( 'Factuurverzending', 'bros-webshop-connector-for-octopus' ); ?></h2></div>
					<span class="bros-octopus-free-inline-status bros-octopus-free-inline-status--ok">✓ <?php echo esc_html__( 'Automatisch via Octopus', 'bros-webshop-connector-for-octopus' ); ?></span>
				</div>
				<p><?php echo esc_html__( 'De connector verstuurt facturen altijd automatisch via Octopus, zodra orderverwerking en doorboeken actief zijn (dit is na installatie het geval). Octopus gebruikt Peppol wanneer dat mogelijk is en kan volgens de relatie-instelling terugvallen op e-mail. Er is geen instelling om hierop terug te schakelen naar handmatige verzending.', 'bros-webshop-connector-for-octopus' ); ?></p>
			</section>

			<section id="octopus-controle" class="bros-octopus-free-card bros-octopus-free-settings-card bros-octopus-free-settings-card--wide">
				<div class="bros-octopus-free-settings-card__head">
					<div><span class="bros-octopus-free-settings-eyebrow"><?php echo esc_html__( 'Eenmalig', 'bros-webshop-connector-for-octopus' ); ?></span><h2><?php echo esc_html__( 'Octopus-controle', 'bros-webshop-connector-for-octopus' ); ?></h2></div>
					<span class="bros-octopus-free-inline-status <?php echo ( $unit_price_confirmed && $batch_scope_confirmed ) ? 'bros-octopus-free-inline-status--ok' : 'bros-octopus-free-inline-status--warning'; ?>"><?php echo ( $unit_price_confirmed && $batch_scope_confirmed ) ? '✓ ' . esc_html__( 'Voltooid', 'bros-webshop-connector-for-octopus' ) : '! ' . esc_html__( 'Nog te bevestigen', 'bros-webshop-connector-for-octopus' ); ?></span>
				</div>
				<p><?php echo esc_html__( 'Voor betrouwbare afronding en gebundeld doorboeken moeten deze twee Octopus-instellingen één keer worden gecontroleerd voor alle dagboeken die B.R.O.S. gebruikt.', 'bros-webshop-connector-for-octopus' ); ?></p>
				<details class="bros-octopus-free-technical-details bros-octopus-free-technical-details--quiet">
					<summary><?php echo esc_html__( 'Waarom is dit nodig?', 'bros-webshop-connector-for-octopus' ); ?></summary>
					<ol>
						<li><?php echo esc_html__( 'Octopus → Beheer → Dagboeken → elk door B.R.O.S. gekozen verkoopdagboek → Facturatie velden: zet “Decimalen eenheidsprijs” op 0,0001.', 'bros-webshop-connector-for-octopus' ); ?></li>
						<li><?php echo esc_html__( 'Gebruik bij voorkeur een apart verkoopdagboek voor WooCommerce/B.R.O.S.. Bij een batch kan Octopus eerdere nog openstaande documenten in hetzelfde dagboek mee doorboeken.', 'bros-webshop-connector-for-octopus' ); ?></li>
					</ol>
				</details>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bros-octopus-free-settings-check-form">
					<input type="hidden" name="action" value="bros_octopus_free_confirm_journal_safety" /><input type="hidden" name="return_to_settings" value="1" />
					<?php wp_nonce_field( 'bros_octopus_free_confirm_journal_safety', 'bros_octopus_free_journal_safety_nonce' ); ?>
					<label><input type="checkbox" name="octopus_unit_price_4dp_confirmed" value="1" <?php checked( $unit_price_confirmed ); ?> /> <?php echo esc_html__( 'Ik heb “Decimalen eenheidsprijs” op 0,0001 gecontroleerd in alle dagboeken die B.R.O.S. gebruikt.', 'bros-webshop-connector-for-octopus' ); ?></label>
					<label><input type="checkbox" name="octopus_batch_journal_scope_confirmed" value="1" <?php checked( $batch_scope_confirmed ); ?> /> <?php echo esc_html__( 'Ik gebruik een geschikt verkoopdagboek en begrijp hoe B.R.O.S. gebundeld doorboekt.', 'bros-webshop-connector-for-octopus' ); ?></label>
					<?php submit_button( ( $unit_price_confirmed && $batch_scope_confirmed ) ? __( 'Controle opnieuw opslaan', 'bros-webshop-connector-for-octopus' ) : __( 'Controle bevestigen', 'bros-webshop-connector-for-octopus' ), 'secondary', 'submit', false ); ?>
				</form>
			</section>

			<section id="documenten" class="bros-octopus-free-card bros-octopus-free-settings-card bros-octopus-free-settings-card--wide">
				<div class="bros-octopus-free-settings-card__head"><div><span class="bros-octopus-free-settings-eyebrow"><?php echo esc_html__( 'Documenten', 'bros-webshop-connector-for-octopus' ); ?></span><h2><?php echo esc_html__( 'Herkenbare bestandsnamen', 'bros-webshop-connector-for-octopus' ); ?></h2></div></div>
				<p><?php echo esc_html__( 'Deze instellingen bepalen alleen de herkenbare naam van de PDF die naar je klant wordt verzonden. Octopus-factuurnummers en bestaande DMS-documenten worden niet gewijzigd.', 'bros-webshop-connector-for-octopus' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bros-octopus-free-settings-document-form">
					<input type="hidden" name="action" value="bros_octopus_free_save_document_naming" /><input type="hidden" name="return_to_settings" value="1" />
					<?php wp_nonce_field( 'bros_octopus_free_save_document_naming', 'bros_octopus_free_nonce' ); ?>
					<div class="bros-octopus-free-settings-fields-two">
						<p><label for="bros-document-party-name-settings"><strong><?php echo esc_html__( 'Bedrijfsnaam in de documentnaam', 'bros-webshop-connector-for-octopus' ); ?></strong></label><input id="bros-document-party-name-settings" class="regular-text" type="text" name="document_party_name" value="<?php echo esc_attr( $document_party_name ); ?>" maxlength="120" /></p>
						<p><label for="bros-webshop-code-settings"><strong><?php echo esc_html__( 'Korte code voor je webshop', 'bros-webshop-connector-for-octopus' ); ?></strong></label><input id="bros-webshop-code-settings" class="regular-text" type="text" name="webshop_code" value="<?php echo esc_attr( $webshop_code ); ?>" maxlength="24" /></p>
					</div>
					<label class="bros-octopus-free-checkbox-line"><input type="checkbox" name="bros_document_naming_enabled" value="1" <?php checked( $document_naming_enabled ); ?> /> <strong><?php echo esc_html__( 'Facturen automatisch een herkenbare bestandsnaam geven', 'bros-webshop-connector-for-octopus' ); ?></strong></label>
					<p class="description"><strong><?php echo esc_html__( 'Voorbeeld:', 'bros-webshop-connector-for-octopus' ); ?></strong> <code><?php echo esc_html( $document_filename_preview ); ?></code></p>
					<?php submit_button( __( 'Documentinstellingen opslaan', 'bros-webshop-connector-for-octopus' ), 'primary', 'submit', false ); ?>
				</form>
			</section>

			<section id="systeem" class="bros-octopus-free-card bros-octopus-free-settings-card">
				<div class="bros-octopus-free-settings-card__head"><div><span class="bros-octopus-free-settings-eyebrow"><?php echo esc_html__( 'Controle', 'bros-webshop-connector-for-octopus' ); ?></span><h2><?php echo esc_html__( 'Systeem & afronding', 'bros-webshop-connector-for-octopus' ); ?></h2></div><span class="bros-octopus-free-inline-status <?php echo $preflight_ready ? 'bros-octopus-free-inline-status--ok' : 'bros-octopus-free-inline-status--warning'; ?>"><?php echo $preflight_ready ? '✓ ' . esc_html__( 'Gereed', 'bros-webshop-connector-for-octopus' ) : '! ' . esc_html__( 'Aandacht nodig', 'bros-webshop-connector-for-octopus' ); ?></span></div>
				<p><?php echo esc_html__( 'Controleer technische vereisten en de eindcontrole wanneer je configuratie of hosting wijzigt.', 'bros-webshop-connector-for-octopus' ); ?></p>
				<div class="bros-octopus-free-settings-inline-actions">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="bros_octopus_free_navigate" /><input type="hidden" name="target_step" value="system_check" /><?php wp_nonce_field( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' ); ?><?php submit_button( __( 'Systeemcontrole', 'bros-webshop-connector-for-octopus' ), 'secondary', 'submit', false ); ?></form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="bros_octopus_free_navigate" /><input type="hidden" name="target_step" value="invoice_preflight" /><?php wp_nonce_field( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' ); ?><?php submit_button( __( 'Afronding controleren', 'bros-webshop-connector-for-octopus' ), 'secondary', 'submit', false ); ?></form>
				</div>
			</section>
		</div>

		<div class="bros-octopus-free-action-bar bros-octopus-free-settings-bottom-nav">
			<a class="button button-primary" href="<?php echo esc_url( $start_url ); ?>"><?php echo esc_html__( '← Terug naar Start', 'bros-webshop-connector-for-octopus' ); ?></a>
			<a class="button button-secondary" href="<?php echo esc_url( $product_url ); ?>"><?php echo esc_html__( 'Optioneel: productkoppelingen beheren', 'bros-webshop-connector-for-octopus' ); ?></a>
		</div>
	</div>
</div>
