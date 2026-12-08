<?php
/** @var string $step */
/** @var int $progress */
/** @var array $checks */
/** @var array $state */
/** @var bool $authenticated */
/** @var array $dossiers */
/** @var int $selected_id */
/** @var string $selected_label */
/** @var array $bookyears */
/** @var int $selected_bookyear_id */
/** @var int $pending_bookyear_id */
/** @var string $selected_bookyear_label */
/** @var array $journals */
/** @var array $journals_by_bookyear */
/** @var string $selected_journal_key */
/** @var string $selected_journal_name */
/** @var array $connection_error */
/** @var array $config_error */
/** @var array $navigation */
/** @var array $mapping_error */
/** @var array $accounts */
/** @var array $vat_codes */
/** @var array $tax_profiles */
/** @var array $mapping_proposals */
/** @var array $saved_mapping */
/** @var string $mapping_loaded_at */
/** @var string $accounts_refreshed_at */
/** @var array $preflight */
/** @var bool $preflight_ready */
/** @var array $preflight_checks */
/** @var bool $test_b2c_delivery_enabled */
/** @var bool $wizard_delivery_automatic */
/** @var bool $test_runtime_allowed */
/** @var bool $test_dossier_selected */
/** @var int $test_runtime_dossier_id */
/** @var string $test_runtime_mode */
/** @var string $test_runtime_label */
/** @var bool $test_runtime_is_acceptance */
/** @var string $preferred_language */
/** @var array $language_options */
/** @var string $auth_method */
/** @var bool $oauth_connected */
/** @var bool $oauth_ready */
/** @var string $oauth_redirect_uri */
/** @var string $profile_restored_at */
/** @var string $installation_finished_at */
/** @var int $dossier_session_remaining */
/** @var string $dossier_session_refreshed_at */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$account_label = static function ( $number ) use ( $accounts ) {
	$number = absint( $number );
	if ( $number <= 0 ) {
		return __( 'Niet ingesteld', 'bros-webshop-connector-for-octopus' );
	}
	foreach ( $accounts as $account_item ) {
		if ( ! is_array( $account_item ) || empty( $account_item['number'] ) || (int) $account_item['number'] !== $number ) {
			continue;
		}
		$description = ! empty( $account_item['description'] ) ? sanitize_text_field( (string) $account_item['description'] ) : '';
		return (string) $number . ( '' !== $description ? ' - ' . $description : '' );
	}
	return (string) $number;
};

$orders_url = admin_url( 'edit.php?post_type=shop_order' );
if ( function_exists( 'wc_get_page_screen_id' ) && function_exists( 'wc_get_container' ) ) {
	$orders_url = admin_url( 'admin.php?page=wc-orders' );
}
$version_date = defined( 'BROS_OCTOPUS_FREE_BUILD_DATE' ) ? wp_date( 'd/m/Y', strtotime( BROS_OCTOPUS_FREE_BUILD_DATE ) ) : '';
?>
<div class="wrap bros-octopus-free-admin">
	<div class="bros-octopus-free-shell">
		<header class="bros-octopus-free-header bros-octopus-free-header--compact bros-octopus-free-brand-header">
			<img class="bros-octopus-free-brand-logo" src="<?php echo esc_url( BROS_OCTOPUS_FREE_URL . 'assets/images/bros-logo.png' ); ?>" alt="B.R.O.S. Systeemdenker" />
			<div>
				<p class="bros-octopus-free-kicker"><?php echo esc_html__( 'Door B.R.O.S. Systeemdenker', 'bros-webshop-connector-for-octopus' ); ?></p>
				<h1><?php echo esc_html__( 'B.R.O.S. Webshop Connector for Octopus', 'bros-webshop-connector-for-octopus' ); ?></h1>
				<p class="bros-octopus-free-subtitle"><?php echo esc_html__( 'Eenvoudig verbinden. Automatisch controleren. Veilig verwerken.', 'bros-webshop-connector-for-octopus' ); ?></p>
			</div>
		</header>


		<section class="bros-octopus-free-wizard-nav-card">
			<nav class="bros-octopus-free-step-navigation" aria-label="<?php echo esc_attr__( 'Installatiestappen', 'bros-webshop-connector-for-octopus' ); ?>">
				<?php foreach ( $navigation as $nav_step ) : ?>
					<?php if ( ! empty( $nav_step['current'] ) ) : ?>
						<span class="bros-octopus-free-step-link bros-octopus-free-step-link--current" aria-current="step"><?php echo esc_html( $nav_step['label'] ); ?></span>
					<?php elseif ( ! empty( $nav_step['available'] ) ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bros-octopus-free-nav-form">
							<input type="hidden" name="action" value="bros_octopus_free_navigate" />
							<input type="hidden" name="target_step" value="<?php echo esc_attr( $nav_step['key'] ); ?>" />
							<?php wp_nonce_field( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' ); ?>
							<button type="submit" class="bros-octopus-free-step-link"><?php echo esc_html( $nav_step['label'] ); ?></button>
						</form>
					<?php else : ?>
						<span class="bros-octopus-free-step-link bros-octopus-free-step-link--disabled" aria-disabled="true"><?php echo esc_html( $nav_step['label'] ); ?></span>
					<?php endif; ?>
				<?php endforeach; ?>
			</nav>
			<div class="bros-octopus-free-nav-tools">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bros-octopus-free-language-tabs bros-octopus-free-language-tabs--nav" aria-label="<?php echo esc_attr__( 'Taal kiezen', 'bros-webshop-connector-for-octopus' ); ?>">
					<input type="hidden" name="action" value="bros_octopus_free_change_language" />
					<?php wp_nonce_field( 'bros_octopus_free_change_language', 'bros_octopus_free_language_nonce' ); ?>
					<?php foreach ( array( 'auto' => 'AUTO', 'nl' => 'NL', 'fr' => 'FR', 'en' => 'EN', 'de' => 'DE' ) as $language_key => $language_short ) : ?>
						<button type="submit" name="preferred_language" value="<?php echo esc_attr( $language_key ); ?>" class="bros-octopus-free-language-tab<?php echo $language_key === $preferred_language ? ' is-active' : ''; ?>" <?php echo $language_key === $preferred_language ? 'aria-current="true"' : ''; ?> title="<?php echo esc_attr( \Bros\OctopusWooFree\Config\LanguagePreference::label( $language_key ) ); ?>"><?php echo esc_html( $language_short ); ?></button>
					<?php endforeach; ?>
				</form>
				<?php $help_topic = $step; include BROS_OCTOPUS_FREE_DIR . 'admin/views/help-menu.php'; ?>
			</div>
		</section>

		<?php if ( 'welcome' === $step ) : ?>
			<section class="bros-octopus-free-card bros-octopus-free-card--welcome">

				<div class="bros-octopus-free-welcome-purpose">
					<h2><?php echo esc_html__( 'Welkom bij de B.R.O.S. Webshop Connector for Octopus', 'bros-webshop-connector-for-octopus' ); ?></h2>
					<p><?php echo esc_html__( 'We helpen je stap voor stap om WooCommerce veilig met Octopus te verbinden. Je hoeft hiervoor geen technische kennis te hebben.', 'bros-webshop-connector-for-octopus' ); ?></p>
					<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
					<div class="bros-octopus-free-release-meta"><strong><?php echo esc_html( sprintf( __( 'Versie %s', 'bros-webshop-connector-for-octopus' ), BROS_OCTOPUS_FREE_VERSION ) ); ?></strong><?php if ( '' !== $version_date ) : ?><span><?php echo esc_html( sprintf( __( 'Laatst bijgewerkt: %s', 'bros-webshop-connector-for-octopus' ), $version_date ) ); ?></span><?php endif; ?></div>
					<?php if ( ! $authenticated && ! $selected_id && '' === $installation_finished_at ) : ?><p class="bros-octopus-free-installation-state"><?php echo esc_html__( 'Nieuwe installatie - nog niet verbonden met Octopus', 'bros-webshop-connector-for-octopus' ); ?></p><?php endif; ?>
					<?php if ( $selected_id || '' !== $installation_finished_at ) : ?><p class="bros-octopus-free-reassurance"><?php echo esc_html__( 'Bestaande configuratie gevonden. Je opgeslagen instellingen blijven behouden terwijl je deze controle doorloopt.', 'bros-webshop-connector-for-octopus' ); ?></p><?php endif; ?>
				</div>

				<div class="bros-octopus-free-welcome-hero bros-octopus-free-welcome-hero--compact">
					<h3><?php echo esc_html__( 'WooCommerce-bestellingen automatisch factureren in Octopus.', 'bros-webshop-connector-for-octopus' ); ?></h3>
					<p><?php echo esc_html__( 'Verbind je webshop veilig met Octopus. Na de installatie maakt de connector van een betaalde bestelling automatisch een verkoopfactuur in Octopus.', 'bros-webshop-connector-for-octopus' ); ?></p>
				</div>

				<div class="bros-octopus-free-prerequisites">
					<div>
						<p class="bros-octopus-free-kicker"><?php echo esc_html__( 'Voor je begint', 'bros-webshop-connector-for-octopus' ); ?></p>
						<h3><?php echo esc_html__( 'Dit heb je nodig', 'bros-webshop-connector-for-octopus' ); ?></h3>
						<ul class="bros-octopus-free-checklist">
							<li><?php echo esc_html__( 'Een actieve WooCommerce-webshop', 'bros-webshop-connector-for-octopus' ); ?></li>
							<li><?php echo esc_html__( 'Toegang tot je Octopus-account', 'bros-webshop-connector-for-octopus' ); ?></li>
							<li><?php echo esc_html__( 'Toegang tot de Octopus-administratie die je met deze webshop wilt gebruiken', 'bros-webshop-connector-for-octopus' ); ?></li>
						</ul>
					</div>
					<div class="bros-octopus-free-house-id-card">
						<strong><?php echo esc_html__( 'Veilig verbinden', 'bros-webshop-connector-for-octopus' ); ?></strong>
						<p><?php echo esc_html__( 'Je logt rechtstreeks in bij Octopus. De connector ontvangt je Octopus-wachtwoord niet en bewaart het dus ook niet.', 'bros-webshop-connector-for-octopus' ); ?></p>
						<p class="description"><?php echo esc_html__( 'Na het verbinden kies je de juiste Octopus-administratie. Er worden daarbij nog geen facturen of boekingen aangemaakt.', 'bros-webshop-connector-for-octopus' ); ?></p>
					</div>
				</div>

				<form id="bros-octopus-free-start-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bros-octopus-free-start-form">
					<input type="hidden" name="action" value="bros_octopus_free_start_installation" />
					<input type="hidden" name="preferred_language" value="<?php echo esc_attr( $preferred_language ); ?>" />
					<?php wp_nonce_field( 'bros_octopus_free_start_installation', 'bros_octopus_free_nonce' ); ?>

					<?php if ( $selected_id ) : ?>
						<div class="bros-octopus-free-compact-success">
							<span class="bros-octopus-free-status-check" aria-hidden="true">✓</span>
							<div><strong><?php echo esc_html__( 'Je vorige Octopus-administratie is herkend', 'bros-webshop-connector-for-octopus' ); ?></strong><span><?php echo esc_html( $selected_label ); ?></span></div>
						</div>
					<?php endif; ?>

					<div class="bros-octopus-free-process-flow bros-octopus-free-process-flow--compact" aria-label="<?php echo esc_attr__( 'Zo werkt de connector', 'bros-webshop-connector-for-octopus' ); ?>">
						<strong><?php echo esc_html__( 'Bestelling betaald', 'bros-webshop-connector-for-octopus' ); ?></strong><span aria-hidden="true">→</span><strong><?php echo esc_html__( 'Connector controleert', 'bros-webshop-connector-for-octopus' ); ?></strong><span aria-hidden="true">→</span><strong><?php echo esc_html__( 'Verkoopfactuur naar Octopus', 'bros-webshop-connector-for-octopus' ); ?></strong>
					</div>

					<div class="bros-octopus-free-brand-note">
						<strong><?php echo esc_html__( 'Werkt volgens de B.R.O.S.-methode', 'bros-webshop-connector-for-octopus' ); ?></strong>
						<p><?php echo esc_html__( 'Eerst structuur en controle. Daarna automatiseren.', 'bros-webshop-connector-for-octopus' ); ?></p>
					</div>

					<div class="bros-octopus-free-primary-action bros-octopus-free-primary-action--end">
						<?php submit_button( __( 'Verder naar Octopus →', 'bros-webshop-connector-for-octopus' ), 'primary', 'submit', false ); ?>
					</div>
				</form>
			</section>

		<?php elseif ( 'octopus_connect' === $step ) : ?>
			<section class="bros-octopus-free-card">
				<div class="bros-octopus-free-card-heading bros-octopus-free-card-heading--top">
					<h2><?php echo esc_html__( 'Octopus-verbinding', 'bros-webshop-connector-for-octopus' ); ?></h2>
				</div>

				<?php if ( ! empty( $connection_error['message'] ) ) : ?>
					<div class="bros-octopus-free-inline-error" role="alert">
						<strong><?php echo esc_html__( 'De verbinding heeft aandacht nodig', 'bros-webshop-connector-for-octopus' ); ?></strong>
						<p><?php echo esc_html( $connection_error['message'] ); ?></p>
					</div>
				<?php endif; ?>

				<?php if ( ! $authenticated ) : ?>
					<div class="bros-octopus-free-action-explainer bros-octopus-free-action-explainer--steps">
						<strong><?php echo esc_html__( 'Zo verbind je met Octopus', 'bros-webshop-connector-for-octopus' ); ?></strong>
						<ol class="bros-octopus-free-simple-steps">
							<li><?php echo esc_html__( 'Klik op "Verbinden met Octopus".', 'bros-webshop-connector-for-octopus' ); ?></li>
							<li><?php echo esc_html__( 'Log rechtstreeks in bij Octopus.', 'bros-webshop-connector-for-octopus' ); ?></li>
							<li><?php echo esc_html__( 'Je komt automatisch terug en kiest op deze pagina de administratie voor deze webshop.', 'bros-webshop-connector-for-octopus' ); ?></li>
						</ol>
						<p class="description"><strong><?php echo esc_html__( 'Goed om te weten:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html__( 'tijdens het verbinden worden geen facturen aangemaakt en geen boekhoudgegevens gewijzigd.', 'bros-webshop-connector-for-octopus' ); ?></p>
					</div>

					<div class="bros-octopus-free-form-panel bros-octopus-free-form-panel--connection-single">
						<h3><?php echo esc_html__( 'Veilig verbinden', 'bros-webshop-connector-for-octopus' ); ?></h3>
						<p><?php echo esc_html__( 'Je logt rechtstreeks in bij Octopus. B.R.O.S. ontvangt of bewaart je wachtwoord niet.', 'bros-webshop-connector-for-octopus' ); ?></p>
						<p class="description"><?php echo esc_html__( 'De verbinding wordt veilig opgeslagen, zodat je niet bij iedere bestelling opnieuw hoeft in te loggen.', 'bros-webshop-connector-for-octopus' ); ?></p>
						<?php if ( $oauth_ready ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="bros_octopus_free_oauth_start" />
								<?php wp_nonce_field( 'bros_octopus_free_oauth_start', 'bros_octopus_free_nonce' ); ?>
								<?php submit_button( __( 'Verbinden met Octopus', 'bros-webshop-connector-for-octopus' ), 'primary', 'submit', false ); ?>
							</form>
						<?php elseif ( 'https' !== wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) ) : ?>
							<div class="bros-octopus-free-inline-error" role="alert">
								<strong><?php echo esc_html__( 'De Octopus-verbinding vereist HTTPS', 'bros-webshop-connector-for-octopus' ); ?></strong>
								<p><?php echo esc_html__( 'Deze site gebruikt geen HTTPS. Activeer een geldig SSL-certificaat bij je hostingprovider en zet het websiteadres in WordPress op https://. Daarna kun je Octopus verbinden.', 'bros-webshop-connector-for-octopus' ); ?></p>
							</div>
						<?php else : ?>
							<div class="bros-octopus-free-inline-error" role="alert">
								<strong><?php echo esc_html__( 'Veilige Octopus-verbinding tijdelijk niet beschikbaar', 'bros-webshop-connector-for-octopus' ); ?></strong>
								<p><?php echo esc_html__( 'Neem contact op met support voordat je verdergaat.', 'bros-webshop-connector-for-octopus' ); ?></p>
							</div>
						<?php endif; ?>
					</div>

					<div class="bros-octopus-free-wizard-footer-actions">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="bros_octopus_free_navigate" />
							<input type="hidden" name="target_step" value="welcome" />
							<?php wp_nonce_field( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' ); ?>
							<button type="submit" class="button button-secondary"><?php echo esc_html__( '← Terug', 'bros-webshop-connector-for-octopus' ); ?></button>
						</form>
					</div>

				<?php else : ?>
					<div class="bros-octopus-free-success-summary bros-octopus-free-success-summary--connection">
						<div class="bros-octopus-free-success-summary__title">
							<span class="bros-octopus-free-status-check" aria-hidden="true">✓</span>
							<div><strong><?php echo esc_html__( 'Verbonden met Octopus', 'bros-webshop-connector-for-octopus' ); ?></strong><p class="description"><?php echo esc_html__( 'Je Octopus-wachtwoord blijft bij Octopus en wordt niet door B.R.O.S. opgeslagen.', 'bros-webshop-connector-for-octopus' ); ?></p></div>
						</div>
						<div class="bros-octopus-free-key-value-card bros-octopus-free-key-value-card--administration bros-octopus-free-administration-summary">
								<span><?php echo esc_html__( 'Octopus-administratie voor deze webshop', 'bros-webshop-connector-for-octopus' ); ?></span>
								<?php if ( ! $selected_id && 0 === $dossier_count ) : ?>
									<strong><?php echo esc_html__( 'Administraties konden nog niet worden opgehaald', 'bros-webshop-connector-for-octopus' ); ?></strong>
								<?php endif; ?>
								<p class="description"><?php echo esc_html__( 'Kies de Octopus-administratie waarin de verkoopfacturen van deze webshop moeten terechtkomen.', 'bros-webshop-connector-for-octopus' ); ?></p>

								<?php if ( $dossier_count > 0 ) : ?>
									<p class="description"><?php echo esc_html__( 'De gekozen administratie wordt pas bevestigd wanneer je onderaan op “Opslaan en verder” klikt.', 'bros-webshop-connector-for-octopus' ); ?></p>
								<?php else : ?>
									<p class="bros-octopus-free-reassurance"><?php echo esc_html__( 'De verbinding is actief, maar de administratielijst is nog niet beschikbaar.', 'bros-webshop-connector-for-octopus' ); ?></p>
									<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-connector&mode=wizard' ) ); ?>"><?php echo esc_html__( 'Administraties opnieuw ophalen', 'bros-webshop-connector-for-octopus' ); ?></a>
								<?php endif; ?>
						</div>

						<?php if ( $dossier_count > 0 ) : ?>
							<div class="bros-octopus-free-octopus-control-row">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bros-octopus-free-reset-account-form">
									<input type="hidden" name="action" value="bros_octopus_free_reset_connection" />
									<?php wp_nonce_field( 'bros_octopus_free_reset_connection', 'bros_octopus_free_nonce' ); ?>
									<button type="submit" class="button button-secondary"><?php echo esc_html__( 'Ander Octopus-account gebruiken', 'bros-webshop-connector-for-octopus' ); ?></button>
								</form>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bros-octopus-free-administration-form" id="bros-octopus-free-administration-form">
									<input type="hidden" name="action" value="bros_octopus_free_choose_dossier" />
									<?php wp_nonce_field( 'bros_octopus_free_choose_dossier', 'bros_octopus_free_nonce' ); ?>
									<label class="screen-reader-text" for="bros-octopus-free-dossier-id"><?php echo esc_html__( 'Octopus-administratie voor deze webshop', 'bros-webshop-connector-for-octopus' ); ?></label>
									<select id="bros-octopus-free-dossier-id" name="octopus_dossier_id" required aria-label="<?php echo esc_attr__( 'Octopus-administratie voor deze webshop', 'bros-webshop-connector-for-octopus' ); ?>">
										<?php if ( $dossier_count > 1 && 0 === $suggested_dossier_id ) : ?><option value=""><?php echo esc_html__( '- Kies een administratie -', 'bros-webshop-connector-for-octopus' ); ?></option><?php endif; ?>
										<?php foreach ( $dossiers as $dossier ) : if ( ! is_array( $dossier ) || empty( $dossier['id'] ) ) { continue; } $details = array(); if ( ! empty( $dossier['vat_nr'] ) ) { $details[] = sanitize_text_field( (string) $dossier['vat_nr'] ); } if ( ! empty( $dossier['city'] ) ) { $details[] = sanitize_text_field( (string) $dossier['city'] ); } $option_label = sanitize_text_field( (string) $dossier['label'] ) . ( $details ? ' - ' . implode( ' - ', $details ) : '' ); ?>
											<option value="<?php echo esc_attr( (string) absint( $dossier['id'] ) ); ?>" <?php selected( $suggested_dossier_id, absint( $dossier['id'] ) ); ?>><?php echo esc_html( $option_label ); ?></option>
										<?php endforeach; ?>
									</select>
								</form>
							</div>
						<?php endif; ?>

						<p class="bros-octopus-free-reassurance"><?php echo esc_html__( 'Een wijziging hier past geen bestaande facturen of boekingen in Octopus aan.', 'bros-webshop-connector-for-octopus' ); ?></p>

						<div class="bros-octopus-free-wizard-footer-actions">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="bros_octopus_free_navigate" /><input type="hidden" name="target_step" value="welcome" /><?php wp_nonce_field( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' ); ?><button type="submit" class="button button-secondary"><?php echo esc_html__( '← Terug', 'bros-webshop-connector-for-octopus' ); ?></button></form>
							<?php if ( $dossier_count > 0 ) : ?><button type="submit" form="bros-octopus-free-administration-form" class="button button-primary"><?php echo esc_html__( 'Opslaan en verder →', 'bros-webshop-connector-for-octopus' ); ?></button><?php endif; ?>
						</div>

					</div>
				<?php endif; ?>
			</section>
		<?php elseif ( 'system_check' === $step ) : ?>
			<section class="bros-octopus-free-card">
				<div class="bros-octopus-free-card-heading bros-octopus-free-card-heading--top">
					<h2><?php echo esc_html__( 'Systeemcontrole', 'bros-webshop-connector-for-octopus' ); ?></h2>
				</div>

				<div class="bros-octopus-free-selected-context bros-octopus-free-selected-context--wizard-compact"><span><?php echo esc_html__( 'Administratie', 'bros-webshop-connector-for-octopus' ); ?>:</span><strong><?php echo esc_html( $selected_label ); ?></strong></div>
				<p class="bros-octopus-free-step-intro"><?php echo esc_html__( 'De connector controleert automatisch of je webshop technisch klaar is.', 'bros-webshop-connector-for-octopus' ); ?></p>

				<?php
				$attention_checks = array_values(
					array_filter(
						$checks,
						static function ( $check ) {
							return is_array( $check ) && isset( $check['status'] ) && 'ok' !== $check['status'];
						}
					)
				);
				?>

				<?php if ( \Bros\OctopusWooFree\Admin\SystemStatus::requirements_pass() ) : ?>
					<div class="bros-octopus-free-success-hero">
						<div class="bros-octopus-free-success-hero__icon" aria-hidden="true">✓</div>
						<div>
							<h3><?php echo esc_html__( 'Je webshop is klaar voor de connector', 'bros-webshop-connector-for-octopus' ); ?></h3>
							<p><?php echo esc_html__( 'Alle noodzakelijke technische controles zijn geslaagd.', 'bros-webshop-connector-for-octopus' ); ?></p>
						</div>
					</div>

					<?php if ( ! empty( $attention_checks ) ) : ?>
						<div class="bros-octopus-free-attention-list">
							<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
							<strong><?php echo esc_html( sprintf( _n( '%d aandachtspunt gevonden', '%d aandachtspunten gevonden', count( $attention_checks ), 'bros-webshop-connector-for-octopus' ), count( $attention_checks ) ) ); ?></strong>
							<?php foreach ( $attention_checks as $check ) : ?>
								<div class="bros-octopus-free-status bros-octopus-free-status--<?php echo esc_attr( $check['status'] ); ?>">
									<span class="bros-octopus-free-status-dot" aria-hidden="true"></span>
									<div class="bros-octopus-free-status-copy">
										<div class="bros-octopus-free-status-title-row"><strong><?php echo esc_html( $check['label'] ); ?></strong><span class="bros-octopus-free-result-label"><?php echo esc_html( $check['result'] ); ?></span></div>
										<span><?php echo esc_html( $check['value'] ); ?></span>
										<?php if ( ! empty( $check['solution'] ) ) : ?><p><?php echo esc_html( $check['solution'] ); ?></p><?php endif; ?>
										<?php if ( ! empty( $check['action_url'] ) && ! empty( $check['action_label'] ) ) : ?><a class="button button-secondary" href="<?php echo esc_url( $check['action_url'] ); ?>"><?php echo esc_html( $check['action_label'] ); ?></a><?php endif; ?>
									</div>
								</div>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>

					<div class="bros-octopus-free-wizard-footer-actions">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="bros_octopus_free_navigate" /><input type="hidden" name="target_step" value="octopus_connect" /><?php wp_nonce_field( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' ); ?><button type="submit" class="button button-secondary"><?php echo esc_html__( '← Terug', 'bros-webshop-connector-for-octopus' ); ?></button></form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="bros_octopus_free_continue_to_accounting_setup" /><?php wp_nonce_field( 'bros_octopus_free_continue_to_accounting_setup', 'bros_octopus_free_nonce' ); ?><button type="submit" class="button button-primary"><?php echo esc_html__( 'Verder →', 'bros-webshop-connector-for-octopus' ); ?></button></form>
					</div>
				<?php else : ?>
					<div class="bros-octopus-free-inline-error" role="alert">
						<strong><?php echo esc_html__( 'Je webshop is nog niet klaar', 'bros-webshop-connector-for-octopus' ); ?></strong>
						<p><?php echo esc_html__( 'Los alleen de onderstaande blokkerende punten op. De connector toont bij elk probleem wat je moet doen.', 'bros-webshop-connector-for-octopus' ); ?></p>
					</div>

					<div class="bros-octopus-free-attention-list">
						<?php foreach ( $attention_checks as $check ) : ?>
							<div class="bros-octopus-free-status bros-octopus-free-status--<?php echo esc_attr( $check['status'] ); ?>">
								<span class="bros-octopus-free-status-dot" aria-hidden="true"></span>
								<div class="bros-octopus-free-status-copy">
									<div class="bros-octopus-free-status-title-row"><strong><?php echo esc_html( $check['label'] ); ?></strong><span class="bros-octopus-free-result-label"><?php echo esc_html( $check['result'] ); ?></span></div>
									<?php if ( ! empty( $check['problem'] ) ) : ?><p><?php echo esc_html( $check['problem'] ); ?></p><?php endif; ?>
									<?php if ( ! empty( $check['solution'] ) ) : ?><p><strong><?php echo esc_html__( 'Oplossing:', 'bros-webshop-connector-for-octopus' ); ?></strong> <?php echo esc_html( $check['solution'] ); ?></p><?php endif; ?>
									<?php if ( ! empty( $check['action_url'] ) && ! empty( $check['action_label'] ) ) : ?><a class="button button-secondary" href="<?php echo esc_url( $check['action_url'] ); ?>"><?php echo esc_html( $check['action_label'] ); ?></a><?php endif; ?>
								</div>
							</div>
						<?php endforeach; ?>
					</div>

					<div class="bros-octopus-free-primary-action">
						<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-connector&mode=wizard' ) ); ?>"><?php echo esc_html__( 'Opnieuw controleren', 'bros-webshop-connector-for-octopus' ); ?></a>
					</div>
				<?php endif; ?>

				<details class="bros-octopus-free-technical-details bros-octopus-free-technical-details--quiet">
					<summary><?php echo esc_html__( 'Technische details tonen', 'bros-webshop-connector-for-octopus' ); ?></summary>
					<div class="bros-octopus-free-status-grid">
						<?php foreach ( $checks as $check ) : ?>
							<div class="bros-octopus-free-status bros-octopus-free-status--<?php echo esc_attr( $check['status'] ); ?>">
								<span class="bros-octopus-free-status-dot" aria-hidden="true"></span>
								<div class="bros-octopus-free-status-copy">
									<div class="bros-octopus-free-status-title-row"><strong><?php echo esc_html( $check['label'] ); ?></strong><span class="bros-octopus-free-result-label"><?php echo esc_html( $check['result'] ); ?></span></div>
									<span><?php echo esc_html( $check['value'] ); ?></span>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				</details>
			</section>
		<?php elseif ( 'accounting_setup' === $step ) : ?>
			<section class="bros-octopus-free-card">
				<div class="bros-octopus-free-card-heading bros-octopus-free-card-heading--top">
					<h2><?php echo esc_html__( 'Boekjaar en dagboeken', 'bros-webshop-connector-for-octopus' ); ?></h2>
				</div>

				<div class="bros-octopus-free-selected-context"><strong><?php echo esc_html__( 'Octopus-administratie:', 'bros-webshop-connector-for-octopus' ); ?></strong><span><?php echo esc_html( $selected_label ); ?></span></div>
				<p class="bros-octopus-free-step-intro"><?php echo esc_html__( 'B.R.O.S. leest de bestaande verkoopdagboeken uit Octopus. Kies waar WooCommerce-verkoopfacturen en creditnota’s terechtkomen.', 'bros-webshop-connector-for-octopus' ); ?></p>

				<?php
				$bookyear_chosen_ui = $selected_bookyear_id > 0;
				$journal_chosen_ui  = '' !== (string) $selected_journal_key;
				?>
				<?php if ( ! empty( $config_error['message'] ) ) : ?>
					<div class="bros-octopus-free-inline-error" role="alert">
						<strong><?php echo esc_html__( 'Deze stap heeft aandacht nodig', 'bros-webshop-connector-for-octopus' ); ?></strong>
						<p><?php echo esc_html( $config_error['message'] ); ?></p>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $config_error['code'] ) && \Bros\OctopusWooFree\Support\SupportCode::DOSSIER_SESSION_EXPIRED === $config_error['code'] ) : ?>
					<div class="bros-octopus-free-repair-box">
						<strong><?php echo esc_html__( 'De verbinding moet even worden vernieuwd', 'bros-webshop-connector-for-octopus' ); ?></strong>
						<p><?php echo esc_html__( 'De connector probeerde dit automatisch. Dat lukte niet. Je keuzes zijn bewaard. Na het opnieuw verbinden kom je terug op deze stap.', 'bros-webshop-connector-for-octopus' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="bros_octopus_free_oauth_start" />
							<?php wp_nonce_field( 'bros_octopus_free_oauth_start', 'bros_octopus_free_nonce' ); ?>
							<?php submit_button( __( 'Verbinding vernieuwen', 'bros-webshop-connector-for-octopus' ), 'primary', 'submit', false ); ?>
						</form>
					</div>
				<?php endif; ?>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bros-octopus-free-journal-refresh-form">
					<input type="hidden" name="action" value="bros_octopus_free_refresh_journals" />
					<?php wp_nonce_field( 'bros_octopus_free_refresh_journals', 'bros_octopus_free_nonce' ); ?>
					<?php submit_button( __( 'Boekjaren en dagboeken vernieuwen', 'bros-webshop-connector-for-octopus' ), 'secondary', 'submit', false ); ?>
					<span class="description"><?php echo esc_html__( 'Gebruik dit nadat je in Octopus een boekjaar of verkoopdagboek hebt toegevoegd of gewijzigd. B.R.O.S. leest de actuele lijst opnieuw; het maakt zelf geen boekjaren of dagboeken aan.', 'bros-webshop-connector-for-octopus' ); ?></span>
				</form>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bros-octopus-free-accounting-direct-form" id="bros-octopus-free-accounting-form">
					<input type="hidden" name="action" value="bros_octopus_free_save_accounting_selection" />
					<?php wp_nonce_field( 'bros_octopus_free_save_accounting_selection', 'bros_octopus_free_nonce' ); ?>

					<div class="bros-octopus-free-accounting-direct-grid">
						<div class="bros-octopus-free-accounting-direct-field bros-octopus-free-accounting-direct-field--bookyear">
							<label for="bros-octopus-free-bookyear-id"><strong><?php echo esc_html__( 'Boekjaar in Octopus', 'bros-webshop-connector-for-octopus' ); ?></strong></label>
							<p><?php echo esc_html__( 'Het boekjaar bepaalt in welke periode de nieuwe facturen worden verwerkt. Kies het actieve boekjaar dat je normaal in Octopus gebruikt.', 'bros-webshop-connector-for-octopus' ); ?></p>
							<select id="bros-octopus-free-bookyear-id" name="octopus_bookyear_id" required data-bros-bookyear-select>
								<option value=""><?php echo esc_html__( '- Kies een boekjaar -', 'bros-webshop-connector-for-octopus' ); ?></option>
								<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
								<?php foreach ( $bookyears as $bookyear ) : if ( ! is_array( $bookyear ) || empty( $bookyear['id'] ) ) { continue; } $label = ! empty( $bookyear['description'] ) ? sanitize_text_field( (string) $bookyear['description'] ) : sprintf( __( 'Boekjaar %d', 'bros-webshop-connector-for-octopus' ), absint( $bookyear['id'] ) ); if ( ! empty( $bookyear['start_date'] ) && ! empty( $bookyear['end_date'] ) ) { $start_date = strtotime( $bookyear['start_date'] ); $end_date = strtotime( $bookyear['end_date'] ); $label .= ' - ' . ( $start_date ? wp_date( 'd/m/Y', $start_date ) : $bookyear['start_date'] ) . ' t/m ' . ( $end_date ? wp_date( 'd/m/Y', $end_date ) : $bookyear['end_date'] ); } $label .= ! empty( $bookyear['closed'] ) ? ' - ' . __( 'Gesloten', 'bros-webshop-connector-for-octopus' ) : ' - ' . __( 'Open', 'bros-webshop-connector-for-octopus' ); ?>
									<option value="<?php echo esc_attr( (string) absint( $bookyear['id'] ) ); ?>" <?php selected( $selected_bookyear_id, absint( $bookyear['id'] ) ); ?> <?php disabled( ! empty( $bookyear['closed'] ) ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>

						<div class="bros-octopus-free-accounting-direct-field" data-bros-progressive-stage="journal" <?php echo $bookyear_chosen_ui ? '' : 'hidden'; ?>>
							<label for="bros-octopus-free-journal-key"><strong><?php echo esc_html__( 'Verkoopfacturen', 'bros-webshop-connector-for-octopus' ); ?></strong></label>
							<p><?php echo esc_html__( 'Kies het bestaande Octopus-verkoopdagboek waarin nieuwe WooCommerce-verkoopfacturen moeten komen.', 'bros-webshop-connector-for-octopus' ); ?></p>
							<select id="bros-octopus-free-journal-key" name="octopus_journal_key" required data-bros-journal-select data-selected-journal="<?php echo esc_attr( $selected_journal_key ); ?>">
								<option value=""><?php echo esc_html__( '- Kies een verkoopdagboek -', 'bros-webshop-connector-for-octopus' ); ?></option>
								<?php $initial_journals = $selected_bookyear_id && isset( $journals_by_bookyear[ $selected_bookyear_id ] ) && is_array( $journals_by_bookyear[ $selected_bookyear_id ] ) ? $journals_by_bookyear[ $selected_bookyear_id ] : $journals; foreach ( $initial_journals as $journal ) : if ( ! is_array( $journal ) || empty( $journal['key'] ) || empty( $journal['is_sales'] ) ) { continue; } $journal_label = $journal['key'] . ( ! empty( $journal['name'] ) ? ' - ' . $journal['name'] : '' ); ?>
									<option value="<?php echo esc_attr( $journal['key'] ); ?>" <?php selected( $selected_journal_key, (string) $journal['key'] ); ?> <?php disabled( empty( $journal['eligible'] ) ); ?>><?php echo esc_html( $journal_label ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>

						<?php $selected_credit_journal_key = isset( $state['meta']['octopus_selected_credit_journal_key'] ) ? strtoupper( sanitize_text_field( (string) $state['meta']['octopus_selected_credit_journal_key'] ) ) : $selected_journal_key; $credit_same = ! array_key_exists( 'octopus_credit_journal_same_as_sales', $state['meta'] ) || ! empty( $state['meta']['octopus_credit_journal_same_as_sales'] ); ?>
						<div class="bros-octopus-free-accounting-direct-field" data-bros-progressive-stage="credit" <?php echo $journal_chosen_ui ? '' : 'hidden'; ?>>
							<label for="bros-octopus-free-credit-journal-key"><strong><?php echo esc_html__( 'Creditnota’s', 'bros-webshop-connector-for-octopus' ); ?></strong></label>
							<p><?php echo esc_html__( 'Gebruik hetzelfde dagboek als de verkoopfacturen, of kies een ander bestaand Octopus-verkoopdagboek voor creditnota’s.', 'bros-webshop-connector-for-octopus' ); ?></p>
							<select id="bros-octopus-free-credit-journal-key" name="octopus_credit_journal_key" required data-bros-credit-journal-select data-selected-credit-journal="<?php echo esc_attr( $credit_same ? '__same__' : $selected_credit_journal_key ); ?>">
								<option value="__same__" <?php selected( $credit_same ); ?>><?php echo esc_html__( 'Zelfde dagboek als verkoopfacturen', 'bros-webshop-connector-for-octopus' ); ?></option>
								<?php foreach ( $initial_journals as $journal ) : if ( ! is_array( $journal ) || empty( $journal['key'] ) || empty( $journal['is_sales'] ) ) { continue; } $journal_label = $journal['key'] . ( ! empty( $journal['name'] ) ? ' - ' . $journal['name'] : '' ); ?>
									<option value="<?php echo esc_attr( $journal['key'] ); ?>" <?php selected( ! $credit_same ? $selected_credit_journal_key : '', (string) $journal['key'] ); ?> <?php disabled( empty( $journal['eligible'] ) ); ?>><?php echo esc_html( $journal_label ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
					</div>

					<div class="bros-octopus-free-safety-note">
						<strong><?php echo esc_html__( 'Welke moet ik kiezen?', 'bros-webshop-connector-for-octopus' ); ?></strong>
						<p><?php echo esc_html__( 'Kies het actieve boekjaar en koppel WooCommerce aan de bestaande Octopus-dagboeken die bij jouw boekhouding passen. B.R.O.S. volgt je Octopus-structuur; het legt geen nieuwe dagboeken op.', 'bros-webshop-connector-for-octopus' ); ?></p>
					</div>

						</form>

					<div class="bros-octopus-free-wizard-footer-actions">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="bros_octopus_free_navigate" /><input type="hidden" name="target_step" value="octopus_connect" /><?php wp_nonce_field( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' ); ?><button type="submit" class="button button-secondary"><?php echo esc_html__( '← Terug', 'bros-webshop-connector-for-octopus' ); ?></button></form>
						<button type="submit" form="bros-octopus-free-accounting-form" class="button button-primary"><?php echo esc_html__( 'Opslaan en verder →', 'bros-webshop-connector-for-octopus' ); ?></button>
					</div>

				<div id="bros-octopus-free-journals-by-bookyear" hidden data-journals="<?php echo esc_attr( wp_json_encode( $journals_by_bookyear ) ); ?>"></div>
			</section>
		<?php elseif ( 'invoice_preflight' === $step ) : ?>
			<section class="bros-octopus-free-card">
				<div class="bros-octopus-free-card-heading bros-octopus-free-card-heading--top">
					<h2><?php echo esc_html__( 'Afronding', 'bros-webshop-connector-for-octopus' ); ?></h2>
				</div>

				<?php if ( ! empty( $config_error['message'] ) ) : ?>
					<div class="bros-octopus-free-inline-error" role="alert">
						<strong><?php echo esc_html__( 'Actie kon niet worden voltooid', 'bros-webshop-connector-for-octopus' ); ?></strong>
						<p><?php echo esc_html( $config_error['message'] ); ?></p>
					</div>
				<?php endif; ?>

				<?php if ( $preflight_ready ) : ?>
					<div class="bros-octopus-free-success-hero bros-octopus-free-success-hero--large">
						<div class="bros-octopus-free-success-hero__icon" aria-hidden="true">✓</div>
						<div>
							<?php if ( '' === $installation_finished_at ) : ?>
								<h3><?php echo esc_html__( 'Je connector is klaar om te activeren', 'bros-webshop-connector-for-octopus' ); ?></h3>
								<?php /* translators: The percent sign denotes the literal Belgian 21% VAT rate. */ ?>
								<p><?php echo esc_html__( 'WooCommerce en Octopus zijn veilig verbonden en de Belgische 21%-boekhoudinstellingen zijn automatisch bepaald. Maak na de afronding één testbestelling.', 'bros-webshop-connector-for-octopus' ); ?></p>
							<?php else : ?>
								<h3><?php echo esc_html__( 'Je connector is klaar voor gebruik', 'bros-webshop-connector-for-octopus' ); ?></h3>
								<p><?php echo esc_html__( 'De installatie is afgerond. Hieronder zie je de huidige samenvatting van je instellingen.', 'bros-webshop-connector-for-octopus' ); ?></p>
							<?php endif; ?>
						</div>
					</div>

					<div class="bros-octopus-free-final-summary bros-octopus-free-final-summary--compact">
						<div class="bros-octopus-free-final-summary__grid bros-octopus-free-final-summary__grid--essential">
							<div><span><?php echo esc_html__( 'Octopus-administratie', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( $selected_label ); ?></strong></div>
							<div><span><?php echo esc_html__( 'Boekjaar', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( $selected_bookyear_label ); ?></strong></div>
							<div><span><?php echo esc_html__( 'Verkoopdagboek', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( $selected_journal_key . ( $selected_journal_name ? ' - ' . $selected_journal_name : '' ) ); ?></strong></div>
							<div><span><?php echo esc_html__( 'Octopus-verbinding', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html__( 'Verbonden', 'bros-webshop-connector-for-octopus' ); ?></strong></div>
							<div><span><?php echo esc_html__( 'Automatische factuurmail', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html__( 'Via Octopus', 'bros-webshop-connector-for-octopus' ); ?></strong></div>
						</div>

						<div class="bros-octopus-free-final-routes" aria-label="<?php echo esc_attr__( 'Boekhoudinstelling', 'bros-webshop-connector-for-octopus' ); ?>">
							<div class="is-ok"><span aria-hidden="true">✓</span><div><strong><?php echo esc_html__( 'België 21%', 'bros-webshop-connector-for-octopus' ); ?></strong><small><?php echo esc_html__( 'Automatisch ingesteld', 'bros-webshop-connector-for-octopus' ); ?></small></div></div>
						</div>

						<details class="bros-octopus-free-technical-suite bros-octopus-free-final-technical">
							<summary><?php echo esc_html__( 'Technische details', 'bros-webshop-connector-for-octopus' ); ?></summary>
							<div class="bros-octopus-free-technical-suite__body bros-octopus-free-final-summary__grid">
								<?php $final_credit_journal_key = isset( $state['meta']['octopus_selected_credit_journal_key'] ) ? strtoupper( sanitize_text_field( (string) $state['meta']['octopus_selected_credit_journal_key'] ) ) : ''; $final_credit_journal_name = isset( $state['meta']['octopus_selected_credit_journal_name'] ) ? sanitize_text_field( (string) $state['meta']['octopus_selected_credit_journal_name'] ) : ''; $final_credit_journal_label = '' !== $final_credit_journal_key ? $final_credit_journal_key . ( '' !== $final_credit_journal_name ? ' - ' . $final_credit_journal_name : '' ) : __( 'Zelfde dagboek als verkoopfacturen', 'bros-webshop-connector-for-octopus' ); ?>
								<div><span><?php echo esc_html__( 'Creditnota’s', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( $final_credit_journal_label ); ?></strong></div>
							</div>
						</details>
					</div>


					<div class="bros-octopus-free-final-next-step">
						<strong><?php echo esc_html__( 'Nog één controle', 'bros-webshop-connector-for-octopus' ); ?></strong>
						<ol class="bros-octopus-free-final-steps"><li><?php echo esc_html__( 'Maak één testbestelling in WooCommerce.', 'bros-webshop-connector-for-octopus' ); ?></li><li><?php echo esc_html__( 'Controleer of de factuur correct in Octopus staat.', 'bros-webshop-connector-for-octopus' ); ?></li><li><?php echo esc_html__( 'Alles goed? Dan kan B.R.O.S. automatisch verwerken.', 'bros-webshop-connector-for-octopus' ); ?></li></ol>
						<p class="description"><?php echo esc_html__( 'Optioneel: wil je dat Octopus op elke factuurlijn ook een artikel toont? Maak de gewenste artikelen eerst in Octopus aan met een uniek Extern Product Nr. en koppel ze daarna via Productkoppelingen.', 'bros-webshop-connector-for-octopus' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-product-mappings' ) ); ?>"><?php echo esc_html__( 'Naar Productkoppelingen →', 'bros-webshop-connector-for-octopus' ); ?></a></p>
					</div>

					<div class="bros-octopus-free-bros-promo">
						<div>
							<strong><?php echo esc_html__( 'Meer doen met B.R.O.S.?', 'bros-webshop-connector-for-octopus' ); ?></strong>
							<p><?php echo esc_html__( 'Dezelfde aanpak kan ook helpen om je volledige digitale administratie te structureren.', 'bros-webshop-connector-for-octopus' ); ?></p>
							<p class="description"><?php echo esc_html__( 'Ontdek de B.R.O.S.-methode wanneer je daar klaar voor bent.', 'bros-webshop-connector-for-octopus' ); ?></p>
						</div>
						<a class="button button-secondary" href="https://bros-systeemdenker.be/" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Ontdek de B.R.O.S.-methode →', 'bros-webshop-connector-for-octopus' ); ?></a>
					</div>

					<?php if ( '' === $installation_finished_at ) : ?>
						<p class="description" style="margin:20px 0 0;"><?php echo esc_html__( 'Nieuwe facturen worden automatisch via Octopus verzonden (Peppol wanneer mogelijk) zodra de installatie is afgerond.', 'bros-webshop-connector-for-octopus' ); ?></p>
					<?php endif; ?>
					<div class="bros-octopus-free-wizard-footer-actions">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="bros_octopus_free_navigate" />
							<input type="hidden" name="target_step" value="accounting_setup" />
							<?php wp_nonce_field( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' ); ?>
							<button type="submit" class="button button-secondary"><?php echo esc_html__( '← Terug', 'bros-webshop-connector-for-octopus' ); ?></button>
						</form>
						<?php if ( '' === $installation_finished_at ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="bros_octopus_free_finish_installation" />
								<?php wp_nonce_field( 'bros_octopus_free_finish_installation', 'bros_octopus_free_nonce' ); ?>
								<button type="submit" class="button button-primary"><?php echo esc_html__( 'Afronden en activeren →', 'bros-webshop-connector-for-octopus' ); ?></button>
							</form>
						<?php else : ?>
							<a class="button button-primary" href="<?php echo esc_url( $orders_url ); ?>"><?php echo esc_html__( 'Naar WooCommerce-bestellingen →', 'bros-webshop-connector-for-octopus' ); ?></a>
						<?php endif; ?>
					</div>
				<?php else : ?>
					<div class="bros-octopus-free-inline-error bros-octopus-free-final-blocker" role="alert">
						<strong><?php echo esc_html__( 'Nog niet klaar voor gebruik', 'bros-webshop-connector-for-octopus' ); ?></strong>
						<p><?php echo esc_html__( 'Er zijn nog instellingen die eerst moeten worden opgelost. Alleen de punten hieronder blokkeren de installatie.', 'bros-webshop-connector-for-octopus' ); ?></p>
					</div>

					<div class="bros-octopus-free-preflight-grid">
						<?php foreach ( $preflight_checks as $preflight_check ) : ?>
							<?php if ( ! is_array( $preflight_check ) || empty( $preflight_check['blocking'] ) || ! empty( $preflight_check['ok'] ) ) { continue; } ?>
							<div class="bros-octopus-free-preflight-item bros-octopus-free-preflight-item--error">
								<div class="bros-octopus-free-preflight-title">
									<span class="bros-octopus-free-status-dot" aria-hidden="true"></span>
									<strong><?php echo esc_html( isset( $preflight_check['label'] ) ? $preflight_check['label'] : '' ); ?></strong>
									<span><?php echo esc_html__( 'Eerst oplossen', 'bros-webshop-connector-for-octopus' ); ?></span>
								</div>
								<p><?php echo esc_html( isset( $preflight_check['detail'] ) ? $preflight_check['detail'] : '' ); ?></p>
								<?php if ( ! empty( $preflight_check['repair_step'] ) ) : ?>
									<?php
									$repair_label = __( 'Instelling herstellen', 'bros-webshop-connector-for-octopus' );
									switch ( $preflight_check['repair_step'] ) {
										case 'octopus_connect': $repair_label = __( 'Octopus opnieuw verbinden', 'bros-webshop-connector-for-octopus' ); break;
										case 'system_check': $repair_label = __( 'Systeemcontrole openen', 'bros-webshop-connector-for-octopus' ); break;
										case 'accounting_setup': $repair_label = __( 'Boekjaar en dagboeken controleren', 'bros-webshop-connector-for-octopus' ); break;
									}
									?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bros-octopus-free-preflight-repair">
										<input type="hidden" name="action" value="bros_octopus_free_navigate" />
										<input type="hidden" name="target_step" value="<?php echo esc_attr( $preflight_check['repair_step'] ); ?>" />
										<?php wp_nonce_field( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' ); ?>
										<?php submit_button( $repair_label, 'secondary', 'submit', false ); ?>
									</form>
								<?php endif; ?>
							</div>
						<?php endforeach; ?>
					</div>
					<div class="bros-octopus-free-wizard-footer-actions">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="bros_octopus_free_navigate" />
							<input type="hidden" name="target_step" value="accounting_setup" />
							<?php wp_nonce_field( 'bros_octopus_free_navigate', 'bros_octopus_free_nonce' ); ?>
							<button type="submit" class="button button-secondary"><?php echo esc_html__( '← Terug', 'bros-webshop-connector-for-octopus' ); ?></button>
						</form>
					</div>
				<?php endif; ?>
			</section>
		<?php else : ?>
			<section class="bros-octopus-free-card"><h2><?php echo esc_html__( 'Installatiestap niet beschikbaar', 'bros-webshop-connector-for-octopus' ); ?></h2></section>
		<?php endif; ?>



		<footer class="bros-octopus-free-footer">
			<a href="<?php echo esc_url( 'https://bros-systeemdenker.be/' ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'B.R.O.S. Systeemdenker', 'bros-webshop-connector-for-octopus' ); ?></a>
		</footer>
	</div>
</div>
