<?php

namespace Bros\OctopusWooFree\Admin;

use Bros\OctopusWooFree\Config\DossierProfileStore;
use Bros\OctopusWooFree\Config\InstallationState;
use Bros\OctopusWooFree\Domain\Invoice\BookThroughQueue;
use Bros\OctopusWooFree\Domain\Invoice\PaidOrderProcessor;
use Bros\OctopusWooFree\Domain\Runtime\RuntimeGate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Quiet post-install overview. It deliberately reads only local WordPress/
 * WooCommerce state: opening the dashboard never triggers an Octopus write.
 */
final class Dashboard {
	/** @var InstallationState */
	private $state;

	/** @var RuntimeGate */
	private $gate;

	/** @var BookThroughQueue */
	private $bookthrough_queue;

	/** @var PaidOrderProcessor */
	private $order_processor;

	public function __construct( InstallationState $state, RuntimeGate $gate, BookThroughQueue $bookthrough_queue, PaidOrderProcessor $order_processor ) {
		$this->state             = $state;
		$this->gate              = $gate;
		$this->bookthrough_queue = $bookthrough_queue;
		$this->order_processor   = $order_processor;
	}

	public function register_actions() {
		add_action( 'admin_post_bros_octopus_free_dashboard_run_batch_now', array( $this, 'handle_run_batch_now' ) );
		add_action( 'admin_post_bros_octopus_free_confirm_journal_safety', array( $this, 'handle_confirm_journal_safety' ) );
	}

	public function handle_run_batch_now() {
		if ( ! current_user_can( WizardController::CAPABILITY ) ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten voor deze actie.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'bros_octopus_free_dashboard_run_batch_now', 'bros_octopus_free_dashboard_batch_nonce' );

		$state = $this->state->get();
		$meta  = isset( $state['meta'] ) && is_array( $state['meta'] ) ? $state['meta'] : array();
		$dossier_id  = isset( $meta['octopus_selected_dossier_id'] ) ? absint( $meta['octopus_selected_dossier_id'] ) : 0;
		$bookyear_id = isset( $meta['octopus_selected_bookyear_id'] ) ? absint( $meta['octopus_selected_bookyear_id'] ) : 0;
		$journal     = isset( $meta['octopus_selected_journal_key'] ) ? strtoupper( sanitize_text_field( (string) $meta['octopus_selected_journal_key'] ) ) : '';
		$credit_journal = isset( $meta['octopus_selected_credit_journal_key'] ) ? strtoupper( sanitize_text_field( (string) $meta['octopus_selected_credit_journal_key'] ) ) : $journal;

		$result = array( 'status' => 'empty' );
		if ( $dossier_id > 0 && $bookyear_id > 0 && '' !== $journal && $this->gate->can_bookthrough_dossier( $dossier_id ) ) {
			$routes = array_values( array_unique( array_filter( array( $journal, $credit_journal ) ) ) );
			$processed_any = false;
			foreach ( $routes as $route_journal ) {
				if ( $this->bookthrough_queue->count_for( $dossier_id, $bookyear_id, $route_journal ) <= 0 ) {
					continue;
				}
				$route_result = $this->order_processor->process_bookthrough_batch( $dossier_id, $bookyear_id, $route_journal );
				$route_status = isset( $route_result['status'] ) ? sanitize_key( (string) $route_result['status'] ) : 'error';
				if ( 'ok' !== $route_status && 'empty' !== $route_status ) {
					$result = $route_result;
					break;
				}
				if ( 'ok' === $route_status ) {
					$processed_any = true;
					$result = $route_result;
				}
			}
			if ( ! $processed_any && 'empty' === sanitize_key( (string) $result['status'] ) ) {
				$result = array( 'status' => 'empty' );
			}
		}

		$status = isset( $result['status'] ) ? sanitize_key( (string) $result['status'] ) : 'error';
		wp_safe_redirect( add_query_arg( 'batch', rawurlencode( $status ), admin_url( 'admin.php?page=bros-octopus-free-connector' ) ) );
		exit;
	}

	public function handle_confirm_journal_safety() {
		if ( ! current_user_can( WizardController::CAPABILITY ) ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten voor deze actie.', 'bros-webshop-connector-for-octopus' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'bros_octopus_free_confirm_journal_safety', 'bros_octopus_free_journal_safety_nonce' );

		$decimals_ok = isset( $_POST['octopus_unit_price_4dp_confirmed'] );
		$scope_ok    = isset( $_POST['octopus_batch_journal_scope_confirmed'] );

		// v0.6.2: persist every checkbox independently. A partially completed
		// control must never appear to have been forgotten after submitting.
		$this->state->set_meta( 'octopus_unit_price_4dp_confirmed', (bool) $decimals_ok );
		$this->state->set_meta( 'octopus_batch_journal_scope_confirmed', (bool) $scope_ok );
		$this->state->set_meta( 'octopus_journal_safety_confirmed_at', ( $decimals_ok && $scope_ok ) ? current_time( 'mysql', true ) : '' );

		$state = $this->state->get();
		$meta = isset( $state['meta'] ) && is_array( $state['meta'] ) ? $state['meta'] : array();
		$dossier_id = isset( $meta['octopus_selected_dossier_id'] ) ? absint( $meta['octopus_selected_dossier_id'] ) : 0;
		if ( $dossier_id > 0 ) {
			$profiles = new DossierProfileStore();
			$profiles->save_from_meta( $dossier_id, $meta );
		}

		$notice = ( $decimals_ok && $scope_ok ) ? 'saved' : 'partial';
		$return_to_settings = isset( $_POST['return_to_settings'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['return_to_settings'] ) );
		$url = $return_to_settings ? admin_url( 'admin.php?page=bros-octopus-free-settings' ) : admin_url( 'admin.php?page=bros-octopus-free-connector' );
		$url = add_query_arg( 'journal_safety', $notice, $url );
		if ( $return_to_settings ) {
			$url .= '#octopus-controle';
		}
		wp_safe_redirect( $url );
		exit;
	}

	public function is_finished() {
		$state = $this->state->get();
		$meta  = isset( $state['meta'] ) && is_array( $state['meta'] ) ? $state['meta'] : array();
		return ! empty( $meta['installation_finished_at'] );
	}

	public function render() {
		if ( ! current_user_can( WizardController::CAPABILITY ) ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten om deze pagina te bekijken.', 'bros-webshop-connector-for-octopus' ) );
		}

		$state = $this->state->get();
		$meta  = isset( $state['meta'] ) && is_array( $state['meta'] ) ? $state['meta'] : array();
		$dossier_label  = isset( $meta['octopus_selected_dossier_label'] ) ? sanitize_text_field( (string) $meta['octopus_selected_dossier_label'] ) : '';
		$bookyear_label = isset( $meta['octopus_selected_bookyear_label'] ) ? sanitize_text_field( (string) $meta['octopus_selected_bookyear_label'] ) : '';
		$journal_key    = isset( $meta['octopus_selected_journal_key'] ) ? strtoupper( sanitize_text_field( (string) $meta['octopus_selected_journal_key'] ) ) : '';
		$journal_name   = isset( $meta['octopus_selected_journal_name'] ) ? sanitize_text_field( (string) $meta['octopus_selected_journal_name'] ) : '';
		$credit_journal_key  = isset( $meta['octopus_selected_credit_journal_key'] ) ? strtoupper( sanitize_text_field( (string) $meta['octopus_selected_credit_journal_key'] ) ) : $journal_key;
		$credit_journal_name = isset( $meta['octopus_selected_credit_journal_name'] ) ? sanitize_text_field( (string) $meta['octopus_selected_credit_journal_name'] ) : $journal_name;
		$mapping        = isset( $meta['accounting_mapping'] ) && is_array( $meta['accounting_mapping'] ) ? $meta['accounting_mapping'] : array();
		// Connected only with OAuth tokens valid for this site URL (not after a domain change or clone).
		$auth_method    = isset( $meta['octopus_auth_method'] ) && 'oauth' === sanitize_key( (string) $meta['octopus_auth_method'] ) && ( new \Bros\OctopusWooFree\Octopus\Security\OAuthTokenStore() )->has_refresh_token() ? 'oauth' : 'none';
		$post_install_intro_pending = ! empty( $meta['post_install_intro_pending'] );
		if ( $post_install_intro_pending ) {
			// Show the stronger B.R.O.S. introduction only once, immediately after
			// the first completed installation. Later dashboard visits stay operational
			// and quiet, including after ordinary settings changes.
			$this->state->set_meta( 'post_install_intro_pending', false );
			$this->state->set_meta( 'post_install_intro_shown_at', current_time( 'mysql', true ) );
		}

		$readiness_report = $this->gate->readiness_report();
		$runtime_ready    = $this->gate->can_process();
		$order_snapshot   = $this->order_snapshot();
		$dashboard_attention = $runtime_ready && ! empty( $order_snapshot['action_needed'] );
		$selected_dossier_id  = isset( $meta['octopus_selected_dossier_id'] ) ? absint( $meta['octopus_selected_dossier_id'] ) : 0;
		$selected_bookyear_id = isset( $meta['octopus_selected_bookyear_id'] ) ? absint( $meta['octopus_selected_bookyear_id'] ) : 0;
		$batch_routes = array_values( array_unique( array_filter( array( $journal_key, $credit_journal_key ) ) ) );
		$batch_pending_by_journal = array();
		$batch_blockers = array();
		$batch_pending = 0;
		$batch_next_ts = 0;
		if ( $selected_dossier_id > 0 && $selected_bookyear_id > 0 ) {
			foreach ( $batch_routes as $route_journal ) {
				$count = $this->bookthrough_queue->count_for( $selected_dossier_id, $selected_bookyear_id, $route_journal );
				$batch_pending_by_journal[ $route_journal ] = $count;
				$batch_pending += $count;
				$blocker = $count > 0 ? $this->order_processor->bookthrough_blocker_for_route( $selected_dossier_id, $selected_bookyear_id, $route_journal ) : array();
				if ( ! empty( $blocker ) ) { $batch_blockers[ $route_journal ] = $blocker; }
				$next = $count > 0 ? $this->bookthrough_queue->next_scheduled_timestamp( $selected_dossier_id, $selected_bookyear_id, $route_journal ) : 0;
				if ( $next > 0 && ( 0 === $batch_next_ts || $next < $batch_next_ts ) ) { $batch_next_ts = $next; }
			}
		}
		$batch_blocker = ! empty( $batch_blockers ) ? reset( $batch_blockers ) : array();
		if ( ! empty( $batch_blocker ) ) { $dashboard_attention = true; }
		$batch_schedule_missing = $batch_pending > 0 && $batch_next_ts <= 0;
		$batch_usage   = $selected_dossier_id > 0 ? $this->bookthrough_queue->usage( $selected_dossier_id ) : array( 'date' => wp_date( 'Y-m-d' ), 'count' => 0 );
		$batch_last    = $selected_dossier_id > 0 ? $this->bookthrough_queue->last_batch( $selected_dossier_id ) : array();
		$unit_price_confirmed = ! empty( $meta['octopus_unit_price_4dp_confirmed'] );
		$batch_scope_confirmed = ! empty( $meta['octopus_batch_journal_scope_confirmed'] );
		$batch_notice = isset( $_GET['batch'] ) ? sanitize_key( wp_unslash( $_GET['batch'] ) ) : '';
		$journal_safety_notice = isset( $_GET['journal_safety'] ) ? sanitize_key( wp_unslash( $_GET['journal_safety'] ) ) : '';
		$configuration_ready = true;
		foreach ( $readiness_report as $readiness_key => $condition ) {
			if ( 'dossier_write' !== $readiness_key && empty( $condition['ready'] ) ) {
				$configuration_ready = false;
				break;
			}
		}
		$order_processing_ready = ! empty( $readiness_report['dossier_write']['ready'] );
		$settings_url   = admin_url( 'admin.php?page=bros-octopus-free-settings' );
		$orders_url     = admin_url( 'admin.php?page=bros-octopus-free-processing' );
		?>
		<div class="wrap bros-octopus-free-admin">
			<div class="bros-octopus-free-shell">
				<header class="bros-octopus-free-header bros-octopus-free-header--compact">
					<div>
						<p class="bros-octopus-free-kicker"><?php echo esc_html__( 'Door B.R.O.S. Systeemdenker', 'bros-webshop-connector-for-octopus' ); ?></p>
						<h1><?php echo esc_html__( 'B.R.O.S. Webshop Connector for Octopus', 'bros-webshop-connector-for-octopus' ); ?></h1>
						<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
						<p class="bros-octopus-free-subtitle"><?php echo esc_html__( 'Start', 'bros-webshop-connector-for-octopus' ); ?> · <?php echo esc_html( sprintf( __( 'Versie %s', 'bros-webshop-connector-for-octopus' ), BROS_OCTOPUS_FREE_VERSION ) ); ?> · <?php echo esc_html( sprintf( __( 'Bijgewerkt %s', 'bros-webshop-connector-for-octopus' ), wp_date( 'd/m/Y', strtotime( BROS_OCTOPUS_FREE_BUILD_DATE ) ) ) ); ?></p>
					</div>
					<?php $help_topic = 'overview'; include BROS_OCTOPUS_FREE_DIR . 'admin/views/help-menu.php'; ?>
				</header>


				<?php if ( $post_install_intro_pending ) : ?>
					<section class="bros-octopus-free-card bros-octopus-free-post-install-card">
						<div class="bros-octopus-free-post-install-success">
							<span class="bros-octopus-free-dashboard-status__icon" aria-hidden="true">✓</span>
							<div>
								<h2><?php echo esc_html__( 'Installatie voltooid', 'bros-webshop-connector-for-octopus' ); ?></h2>
								<p><?php echo esc_html__( 'Je B.R.O.S. Webshop Connector for Octopus is klaar voor gebruik. Nieuwe betaalde WooCommerce-bestellingen kunnen nu volgens je ingestelde regels worden gecontroleerd en verwerkt.', 'bros-webshop-connector-for-octopus' ); ?></p>
							</div>
						</div>

						<div class="bros-octopus-free-post-install-bros">
							<div class="bros-octopus-free-post-install-bros__content">
								<span class="bros-octopus-free-post-install-eyebrow"><?php echo esc_html__( 'B.R.O.S. Systeemdenker', 'bros-webshop-connector-for-octopus' ); ?></span>
								<h3><?php echo esc_html__( 'Je verkoopfacturen hebben nu een vaste route. Heeft de rest van je administratie die ook?', 'bros-webshop-connector-for-octopus' ); ?></h3>
								<p><?php echo esc_html__( 'Een klant belt. Een leverancier vraagt een document. Je wilt meteen weten waar alles staat, zonder te zoeken tussen e-mails, downloads en mappen.', 'bros-webshop-connector-for-octopus' ); ?></p>
								<p><?php echo esc_html__( 'Met deze connector heb je al één administratieve keten op orde gebracht. De B.R.O.S.-methode past dezelfde logica toe op de rest van je digitale administratie: minder zoeken, meer overzicht en meer controle - met de programma\'s die je vandaag al gebruikt.', 'bros-webshop-connector-for-octopus' ); ?></p>
							</div>
							<a class="button button-primary button-hero" href="https://bros-systeemdenker.be/" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Bekijk wat de B.R.O.S.-methode voor jou doet', 'bros-webshop-connector-for-octopus' ); ?></a>
						</div>
					</section>
				<?php endif; ?>

				<section class="bros-octopus-free-card bros-octopus-free-dashboard-card">
					<div class="bros-octopus-free-dashboard-status <?php echo ( $runtime_ready && ! $dashboard_attention ) ? 'bros-octopus-free-dashboard-status--ok' : 'bros-octopus-free-dashboard-status--warning'; ?>">
						<span class="bros-octopus-free-dashboard-status__icon" aria-hidden="true"><?php echo ( $runtime_ready && ! $dashboard_attention ) ? '✓' : '!'; ?></span>
						<div>
							<?php if ( $dashboard_attention ) : ?>
								<h2><?php echo esc_html__( 'Connector actief - aandachtspunten gevonden', 'bros-webshop-connector-for-octopus' ); ?></h2>
								<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
								<p><?php echo esc_html( sprintf( _n( '%d bestelling vraagt controle. Nieuwe betaalde bestellingen blijven volgens je opgeslagen instellingen verwerkt worden.', '%d bestellingen vragen controle. Nieuwe betaalde bestellingen blijven volgens je opgeslagen instellingen verwerkt worden.', absint( $order_snapshot['action_needed'] ), 'bros-webshop-connector-for-octopus' ), absint( $order_snapshot['action_needed'] ) ) ); ?></p>
							<?php elseif ( $runtime_ready ) : ?>
								<h2><?php echo esc_html__( 'Je connector is klaar voor gebruik', 'bros-webshop-connector-for-octopus' ); ?></h2>
								<p><?php echo esc_html__( 'Nieuwe betaalde bestellingen worden volgens je opgeslagen instellingen gecontroleerd en verwerkt.', 'bros-webshop-connector-for-octopus' ); ?></p>
							<?php elseif ( $configuration_ready && ! $order_processing_ready ) : ?>
								<h2><?php echo esc_html__( 'Configuratie compleet - orderverwerking uitgeschakeld', 'bros-webshop-connector-for-octopus' ); ?></h2>
								<p><?php echo esc_html__( 'Je dossier, boekjaar, dagboek, mapping en preflight zijn klaar, maar echte Octopus-writes/orderverwerking zijn nog niet geactiveerd voor deze administratie.', 'bros-webshop-connector-for-octopus' ); ?></p>
							<?php else : ?>
								<h2><?php echo esc_html__( 'Connector wacht op volledige dossierconfiguratie', 'bros-webshop-connector-for-octopus' ); ?></h2>
								<p><?php echo esc_html__( 'Betaalde bestellingen gaan niet verloren. Ze blijven veilig wachten totdat de ontbrekende connectorvoorwaarden zijn opgelost.', 'bros-webshop-connector-for-octopus' ); ?></p>
							<?php endif; ?>
							<?php if ( ! $runtime_ready ) : ?>
								<ul class="bros-octopus-free-readiness-reasons">
									<?php foreach ( $readiness_report as $condition ) : ?>
										<?php if ( empty( $condition['ready'] ) && ! empty( $condition['reason'] ) ) : ?>
											<li><?php echo esc_html( (string) $condition['reason'] ); ?></li>
										<?php endif; ?>
									<?php endforeach; ?>
								</ul>
								<?php if ( ! $configuration_ready ) : ?>
									<p><a class="button button-secondary" href="<?php echo esc_url( $settings_url ); ?>"><?php echo esc_html__( 'Ontbrekende instellingen controleren', 'bros-webshop-connector-for-octopus' ); ?></a></p>
								<?php endif; ?>
							<?php endif; ?>
						</div>
					</div>

					<div class="bros-octopus-free-dashboard-grid">
						<div class="bros-octopus-free-dashboard-panel">
							<h3><?php echo esc_html__( 'Verbinding', 'bros-webshop-connector-for-octopus' ); ?></h3>
							<dl class="bros-octopus-free-definition-list">
								<dt><?php echo esc_html__( 'Octopus-administratie', 'bros-webshop-connector-for-octopus' ); ?></dt><dd><?php echo esc_html( $dossier_label ); ?></dd>
								<dt><?php echo esc_html__( 'Boekjaar', 'bros-webshop-connector-for-octopus' ); ?></dt><dd><?php echo esc_html( $bookyear_label ); ?></dd>
								<dt><?php echo esc_html__( 'Verkoopfacturen', 'bros-webshop-connector-for-octopus' ); ?></dt><dd><?php echo esc_html( $journal_key . ( $journal_name ? ' - ' . $journal_name : '' ) ); ?></dd>
								<dt><?php echo esc_html__( 'Creditnota’s', 'bros-webshop-connector-for-octopus' ); ?></dt><dd><?php echo esc_html( $credit_journal_key . ( $credit_journal_name ? ' - ' . $credit_journal_name : '' ) . ( $credit_journal_key === $journal_key ? ' (' . __( 'zelfde dagboek', 'bros-webshop-connector-for-octopus' ) . ')' : '' ) ); ?></dd>
								<dt><?php echo esc_html__( 'Octopus-verbinding', 'bros-webshop-connector-for-octopus' ); ?></dt><dd><?php echo esc_html( 'oauth' === $auth_method ? __( 'Veilig verbonden met Octopus', 'bros-webshop-connector-for-octopus' ) : __( 'Niet verbonden', 'bros-webshop-connector-for-octopus' ) ); ?></dd>
								<dt><?php echo esc_html__( 'Orderverwerking', 'bros-webshop-connector-for-octopus' ); ?></dt><dd><?php echo esc_html( $order_processing_ready ? __( 'Actief', 'bros-webshop-connector-for-octopus' ) : __( 'Uitgeschakeld / geblokkeerd', 'bros-webshop-connector-for-octopus' ) ); ?></dd>
							</dl>
						</div>
						<div class="bros-octopus-free-dashboard-panel">
							<h3><?php echo esc_html__( 'Boekhouding', 'bros-webshop-connector-for-octopus' ); ?></h3>
							<ul class="bros-octopus-free-route-status-list">
								<li class="<?php echo ! empty( $mapping ) ? 'is-ok' : 'is-warning'; ?>"><span><?php echo ! empty( $mapping ) ? '✓' : '!'; ?></span><strong><?php echo esc_html__( 'België 21%', 'bros-webshop-connector-for-octopus' ); ?></strong><small><?php echo esc_html( ! empty( $mapping ) ? __( 'Automatisch ingesteld', 'bros-webshop-connector-for-octopus' ) : __( 'Nog niet ingesteld', 'bros-webshop-connector-for-octopus' ) ); ?></small></li>
							</ul>
						</div>
					</div>


					<?php if ( 'saved' === $journal_safety_notice ) : ?>
						<div class="bros-octopus-free-next-step bros-octopus-free-next-step--success"><strong><?php echo esc_html__( 'Octopus-dagboekcontrole bevestigd.', 'bros-webshop-connector-for-octopus' ); ?></strong></div>
					<?php elseif ( 'partial' === $journal_safety_notice ) : ?>
						<div class="bros-octopus-free-next-step bros-octopus-free-next-step--warning"><strong><?php echo esc_html__( 'Je bevestiging is bewaard. Bevestig ook het andere controlepunt via Instellingen.', 'bros-webshop-connector-for-octopus' ); ?></strong></div>
					<?php endif; ?>

					<?php if ( in_array( $batch_notice, array( 'ok', 'empty', 'blocked', 'partial', 'uncertain', 'limit', 'locked', 'auth' ), true ) ) : ?>
						<div class="bros-octopus-free-next-step <?php echo 'ok' === $batch_notice ? 'bros-octopus-free-next-step--success' : ( 'empty' === $batch_notice ? '' : 'bros-octopus-free-next-step--warning' ); ?>">
							<strong>
								<?php
								if ( 'ok' === $batch_notice ) { echo esc_html__( 'Facturen zijn verwerkt en doorgeboekt.', 'bros-webshop-connector-for-octopus' ); }
								elseif ( 'empty' === $batch_notice ) { echo esc_html__( 'Er stonden geen facturen te wachten. Er is niets uitgevoerd.', 'bros-webshop-connector-for-octopus' ); }
								else { echo esc_html__( 'De verwerking kon niet volledig worden uitgevoerd. Controleer de status hieronder.', 'bros-webshop-connector-for-octopus' ); }
								?>
							</strong>
						</div>
					<?php endif; ?>

					<section class="bros-octopus-free-processing-card">
						<div class="bros-octopus-free-processing-card__heading">
							<div>
								<h3><?php echo esc_html__( 'Factuurverwerking', 'bros-webshop-connector-for-octopus' ); ?></h3>
								<p><?php echo esc_html__( 'B.R.O.S. maakt betaalde facturen en creditnota’s meteen aan en verwerkt ze daarna automatisch in groepen. Zo blijft de koppeling met Octopus betrouwbaar, ook op drukke verkoopmomenten.', 'bros-webshop-connector-for-octopus' ); ?></p>
							</div>
							<span class="bros-octopus-free-processing-state <?php echo $order_snapshot['action_needed'] > 0 ? 'is-waiting' : 'is-ok'; ?>"><?php echo esc_html( $order_snapshot['action_needed'] > 0 ? __( 'Aandacht nodig', 'bros-webshop-connector-for-octopus' ) : __( 'Automatische verwerking actief', 'bros-webshop-connector-for-octopus' ) ); ?></span>
						</div>

						<?php if ( ! empty( $batch_blocker ) ) : ?>
							<div class="bros-octopus-free-processing-warning">
								<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
								<strong><?php echo esc_html( sprintf( __( 'Batch blocked by order #%d', 'bros-webshop-connector-for-octopus' ), absint( $batch_blocker['order_id'] ) ) ); ?></strong>
								<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
								<p><?php echo esc_html( sprintf( __( 'Document %1$d · support code %2$s · last attempt %3$s UTC. Later documents on route %4$s remain queued until this order is resolved or explicitly removed from the batch queue.', 'bros-webshop-connector-for-octopus' ), absint( $batch_blocker['document_nr'] ), '' !== (string) $batch_blocker['support_code'] ? (string) $batch_blocker['support_code'] : '-', '' !== (string) $batch_blocker['last_attempt_at'] ? (string) $batch_blocker['last_attempt_at'] : '-', (string) $batch_blocker['journal'] ) ); ?></p>
								<p><a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-orders&action=edit&id=' . absint( $batch_blocker['order_id'] ) ) ); ?>"><?php echo esc_html__( 'Open blocking order', 'bros-webshop-connector-for-octopus' ); ?></a></p>
							</div>
						<?php endif; ?>

						<div class="bros-octopus-free-processing-stats">
							<div><span><?php echo esc_html__( 'Wachtende documenten', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( (string) $batch_pending ); ?></strong><small><?php if ( $batch_pending > 0 && count( $batch_pending_by_journal ) > 1 ) { $parts = array(); foreach ( $batch_pending_by_journal as $route_key => $route_count ) { if ( $route_count > 0 ) { $parts[] = $route_key . ': ' . $route_count; } } echo esc_html( implode( ' · ', $parts ) ); } else { echo esc_html( $batch_pending > 0 ? __( 'Klaar voor de volgende verwerking', 'bros-webshop-connector-for-octopus' ) : __( 'Geen wachtrij', 'bros-webshop-connector-for-octopus' ) ); } ?></small></div>
							<div><span><?php echo esc_html__( 'Laatste verwerking', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( $this->last_batch_label( $batch_last ) ); ?></strong><small><?php echo esc_html( $this->last_batch_detail( $batch_last ) ); ?></small></div>
							<div><span><?php echo esc_html__( 'Volgende automatische verwerking', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( $batch_pending > 0 ? $this->next_batch_label( $batch_next_ts ) : __( 'Niet nodig', 'bros-webshop-connector-for-octopus' ) ); ?></strong><small><?php echo esc_html( $batch_schedule_missing ? __( 'De automatische verwerking is niet ingepland. Actie vereist.', 'bros-webshop-connector-for-octopus' ) : ( $batch_pending > 0 ? __( 'Je hoeft niets te doen', 'bros-webshop-connector-for-octopus' ) : __( 'B.R.O.S. plant automatisch zodra er iets wacht', 'bros-webshop-connector-for-octopus' ) ) ); ?></small></div>
							<div><span><?php echo esc_html__( 'Status', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( $order_snapshot['action_needed'] > 0 || $batch_schedule_missing ? __( 'Aandacht nodig', 'bros-webshop-connector-for-octopus' ) : ( $batch_pending > 0 ? __( 'Wacht op verwerking', 'bros-webshop-connector-for-octopus' ) : __( 'Alles werkt normaal', 'bros-webshop-connector-for-octopus' ) ) ); ?></strong><small><?php echo esc_html__( 'Octopus-koppeling bewaakt', 'bros-webshop-connector-for-octopus' ); ?></small></div>
						</div>

						<div class="bros-octopus-free-processing-explainer">
							<strong><?php echo esc_html__( 'Waarom wacht een factuur soms even?', 'bros-webshop-connector-for-octopus' ); ?></strong>
							<p><?php echo esc_html__( 'Octopus beperkt het aantal afzonderlijke doorboekopdrachten per dag. Daarom bundelt B.R.O.S. documenten per gekozen verkoopdagboek. Een betaalde factuur of creditnota is ondertussen al aangemaakt; B.R.O.S. boekt ze automatisch door en verzendt ze daarna volgens je ingestelde afleverroute.', 'bros-webshop-connector-for-octopus' ); ?></p>
						</div>

						<?php if ( absint( $batch_usage['count'] ) >= 16 ) : ?>
							<?php /* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */ ?>
							<div class="bros-octopus-free-processing-warning"><strong><?php echo esc_html__( 'Verwerkingsreserve wordt kleiner', 'bros-webshop-connector-for-octopus' ); ?></strong><p><?php echo esc_html( sprintf( __( '%1$d van de %2$d door B.R.O.S. toegestane doorboekmomenten zijn vandaag gebruikt. B.R.O.S. houdt extra reserve onder de Octopus-limiet.', 'bros-webshop-connector-for-octopus' ), absint( $batch_usage['count'] ), BookThroughQueue::BROS_DAILY_SOFT_CAP ) ); ?></p></div>
						<?php endif; ?>

					</section>


					<div class="bros-octopus-free-dashboard-metrics">
						<div><span><?php echo esc_html__( 'Vandaag verwerkt', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( (string) $order_snapshot['processed_today'] ); ?></strong></div>
						<div><span><?php echo esc_html__( 'In behandeling', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( (string) $order_snapshot['waiting'] ); ?></strong></div>
						<div><span><?php echo esc_html__( 'Aandachtspunten', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( (string) $order_snapshot['action_needed'] ); ?></strong></div>
					</div>

					<?php if ( ! empty( $order_snapshot['last'] ) ) : ?>
						<div class="bros-octopus-free-last-order">
							<div><strong><?php echo esc_html__( 'Laatste verwerkte bestelling', 'bros-webshop-connector-for-octopus' ); ?></strong><span>#<?php echo esc_html( (string) $order_snapshot['last']['id'] ); ?> - <?php echo esc_html( $order_snapshot['last']['label'] ); ?></span></div>
						</div>
					<?php endif; ?>

					<div class="bros-octopus-free-action-bar bros-octopus-free-action-bar--dashboard">
						<a class="button button-primary" href="<?php echo esc_url( $orders_url ); ?>"><?php echo esc_html__( 'Verwerking bekijken', 'bros-webshop-connector-for-octopus' ); ?></a>
					</div>
				</section>

				<div class="bros-octopus-free-brand-note bros-octopus-free-brand-note--dashboard">
					<strong><?php echo esc_html__( 'Ontwikkeld door B.R.O.S. Systeemdenker volgens de B.R.O.S.-methode', 'bros-webshop-connector-for-octopus' ); ?></strong>
					<p><?php echo esc_html__( 'Eerst structuur en controle. Daarna automatiseren.', 'bros-webshop-connector-for-octopus' ); ?> <a href="https://bros-systeemdenker.be/" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Over de B.R.O.S.-methode', 'bros-webshop-connector-for-octopus' ); ?></a></p>
				</div>
			</div>
		</div>
		<?php
	}


	/**
	 * Read-only operational overview of recent WooCommerce orders handled by
	 * B.R.O.S. No Octopus calls or writes are triggered by opening this page.
	 */
	public function render_processing_overview() {
		if ( ! current_user_can( WizardController::CAPABILITY ) ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten om deze pagina te bekijken.', 'bros-webshop-connector-for-octopus' ) );
		}

		$filter = isset( $_GET['bros_filter'] ) ? sanitize_key( wp_unslash( $_GET['bros_filter'] ) ) : 'all';
		$search = isset( $_GET['bros_q'] ) ? sanitize_text_field( wp_unslash( $_GET['bros_q'] ) ) : '';
		$allowed_filters = array( 'all', 'booked', 'waiting', 'action', 'credit' );
		if ( ! in_array( $filter, $allowed_filters, true ) ) {
			$filter = 'all';
		}

		$rows   = $this->processing_overview_rows( 120 );
		$counts = array( 'all' => count( $rows ), 'booked' => 0, 'waiting' => 0, 'action' => 0, 'credit' => 0 );
		foreach ( $rows as $row ) {
			if ( isset( $counts[ $row['bucket'] ] ) ) {
				$counts[ $row['bucket'] ]++;
			}
			if ( ! empty( $row['has_credit'] ) ) {
				$counts['credit']++;
			}
		}

		$visible = array();
		foreach ( $rows as $row ) {
			if ( 'all' !== $filter ) {
				if ( 'credit' === $filter && empty( $row['has_credit'] ) ) {
					continue;
				}
				if ( 'credit' !== $filter && $row['bucket'] !== $filter ) {
					continue;
				}
			}
			if ( '' !== $search && false === stripos( $row['search_blob'], $search ) ) {
				continue;
			}
			$visible[] = $row;
		}

		$base_url = admin_url( 'admin.php?page=bros-octopus-free-processing' );
		$tabs = array(
			'all'    => __( 'Alle', 'bros-webshop-connector-for-octopus' ),
			'booked' => __( 'Doorgeboekt', 'bros-webshop-connector-for-octopus' ),
			'waiting'=> __( 'Wacht op verwerking', 'bros-webshop-connector-for-octopus' ),
			'action' => __( 'Actie nodig', 'bros-webshop-connector-for-octopus' ),
			'credit' => __( 'Creditnota’s', 'bros-webshop-connector-for-octopus' ),
		);
		?>
		<div class="wrap bros-octopus-free-admin bros-octopus-free-processing-overview">
			<div class="bros-octopus-free-shell">
				<header class="bros-octopus-free-header bros-octopus-free-header--compact">
					<div>
						<p class="bros-octopus-free-kicker"><?php echo esc_html__( 'Door B.R.O.S. Systeemdenker', 'bros-webshop-connector-for-octopus' ); ?></p>
						<h1><?php echo esc_html__( 'Verwerking', 'bros-webshop-connector-for-octopus' ); ?></h1>
						<p class="bros-octopus-free-subtitle"><?php echo esc_html__( 'Eén overzicht van WooCommerce-bestellingen en hun verwerking in Octopus.', 'bros-webshop-connector-for-octopus' ); ?></p>
					</div>
					<?php $help_topic = 'processing'; include BROS_OCTOPUS_FREE_DIR . 'admin/views/help-menu.php'; ?>
				</header>

				<section class="bros-octopus-free-overview-card">
					<div class="bros-octopus-free-overview-summary">
						<div><span><?php echo esc_html__( 'Recent gevolgd', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( (string) $counts['all'] ); ?></strong></div>
						<div><span><?php echo esc_html__( 'Doorgeboekt', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( (string) $counts['booked'] ); ?></strong></div>
						<div><span><?php echo esc_html__( 'Wacht op verwerking', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( (string) $counts['waiting'] ); ?></strong></div>
						<div><span><?php echo esc_html__( 'Actie nodig', 'bros-webshop-connector-for-octopus' ); ?></span><strong><?php echo esc_html( (string) $counts['action'] ); ?></strong></div>
					</div>

					<div class="bros-octopus-free-overview-toolbar">
						<nav class="bros-octopus-free-overview-tabs" aria-label="<?php echo esc_attr__( 'Verwerkingsfilters', 'bros-webshop-connector-for-octopus' ); ?>">
							<?php foreach ( $tabs as $key => $label ) : ?>
								<?php $url = add_query_arg( 'bros_filter', $key, $base_url ); ?>
								<a class="<?php echo $filter === $key ? 'is-active' : ''; ?>" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?> <span><?php echo esc_html( (string) $counts[ $key ] ); ?></span></a>
							<?php endforeach; ?>
						</nav>
						<form method="get" class="bros-octopus-free-overview-search">
							<input type="hidden" name="page" value="bros-octopus-free-processing" />
							<input type="hidden" name="bros_filter" value="<?php echo esc_attr( $filter ); ?>" />
							<label class="screen-reader-text" for="bros-octopus-free-processing-search"><?php echo esc_html__( 'Zoeken', 'bros-webshop-connector-for-octopus' ); ?></label>
							<input id="bros-octopus-free-processing-search" type="search" name="bros_q" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php echo esc_attr__( 'Order, klant, Octopus-nr., supportcode…', 'bros-webshop-connector-for-octopus' ); ?>" />
							<button class="button" type="submit"><?php echo esc_html__( 'Zoeken', 'bros-webshop-connector-for-octopus' ); ?></button>
						</form>
					</div>

					<div class="bros-octopus-free-overview-table-wrap">
						<table class="widefat striped bros-octopus-free-overview-table">
							<thead><tr>
								<th><?php echo esc_html__( 'Bestelling', 'bros-webshop-connector-for-octopus' ); ?></th>
								<th><?php echo esc_html__( 'Datum', 'bros-webshop-connector-for-octopus' ); ?></th>
								<th><?php echo esc_html__( 'Klant', 'bros-webshop-connector-for-octopus' ); ?></th>
								<th><?php echo esc_html__( 'Bedrag', 'bros-webshop-connector-for-octopus' ); ?></th>
								<th><?php echo esc_html__( 'Octopus', 'bros-webshop-connector-for-octopus' ); ?></th>
								<th><?php echo esc_html__( 'Status', 'bros-webshop-connector-for-octopus' ); ?></th>
							</tr></thead>
							<tbody>
							<?php if ( empty( $visible ) ) : ?>
								<tr><td colspan="6" class="bros-octopus-free-overview-empty"><?php echo esc_html__( 'Geen bestellingen gevonden voor deze selectie.', 'bros-webshop-connector-for-octopus' ); ?></td></tr>
							<?php else : ?>
								<?php foreach ( $visible as $row ) : ?>
									<tr>
										<td><a href="<?php echo esc_url( $row['url'] ); ?>"><strong>#<?php echo esc_html( (string) $row['id'] ); ?></strong></a><small><?php echo esc_html( $row['type'] ); ?></small></td>
										<td><?php echo esc_html( $row['date'] ); ?></td>
										<td><strong><?php echo esc_html( $row['customer'] ); ?></strong><?php if ( '' !== $row['email'] ) : ?><small><?php echo esc_html( $row['email'] ); ?></small><?php endif; ?></td>
										<td><?php echo wp_kses_post( $row['amount_html'] ); ?><?php if ( '' !== $row['refund_html'] ) : ?><small class="is-refund"><?php echo wp_kses_post( $row['refund_html'] ); ?></small><?php endif; ?></td>
										<td><?php echo esc_html( $row['octopus'] ); ?><?php if ( '' !== $row['credit_octopus'] ) : ?><small><?php echo esc_html( $row['credit_octopus'] ); ?></small><?php endif; ?></td>
										<td><span class="bros-octopus-free-overview-badge is-<?php echo esc_attr( $row['bucket'] ); ?>"><?php echo esc_html( $row['status_label'] ); ?></span><?php if ( '' !== $row['support_code'] ) : ?><small><?php echo esc_html( $row['support_code'] ); ?></small><?php endif; ?></td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
							</tbody>
						</table>
					</div>
					<p class="description bros-octopus-free-overview-note"><?php echo esc_html__( 'Dit scherm leest alleen bestaande WooCommerce- en B.R.O.S.-statussen. Het opent geen Octopus-verbinding en voert niets uit.', 'bros-webshop-connector-for-octopus' ); ?></p>
				</section>
			</div>
		</div>
		<?php
	}

	private function processing_overview_rows( $limit = 120 ) {
		$rows = array();
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return $rows;
		}
		$orders = wc_get_orders(
			array(
				'limit'   => absint( $limit ),
				'orderby' => 'date',
				'order'   => 'DESC',
				'return'  => 'objects',
			)
		);
		foreach ( $orders as $order ) {
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
				continue;
			}
			$status = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_status', true ) ) );
			$booked = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_bookthrough_status', true ) ) );
			$credit_status = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_credit_note_status', true ) ) );
			$credit_booked = strtoupper( sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_credit_note_bookthrough_status', true ) ) );
			if ( '' === $status && '' === $booked && '' === $credit_status && '' === $credit_booked ) {
				continue;
			}

			$bucket = $this->processing_status_bucket( $status, $booked, $credit_status, $credit_booked );
			$customer = '';
			if ( method_exists( $order, 'get_formatted_billing_full_name' ) ) {
				$customer = trim( (string) $order->get_formatted_billing_full_name() );
			}
			if ( '' === $customer && method_exists( $order, 'get_billing_company' ) ) {
				$customer = trim( (string) $order->get_billing_company() );
			}
			if ( '' === $customer ) {
				$customer = __( 'Gast', 'bros-webshop-connector-for-octopus' );
			}
			$email = method_exists( $order, 'get_billing_email' ) ? sanitize_email( (string) $order->get_billing_email() ) : '';
			$date_obj = method_exists( $order, 'get_date_created' ) ? $order->get_date_created() : null;
			$date = $date_obj ? $date_obj->date_i18n( 'd/m/Y H:i' ) : '-';
			$currency = method_exists( $order, 'get_currency' ) ? (string) $order->get_currency() : get_woocommerce_currency();
			$total = method_exists( $order, 'get_total' ) ? (float) $order->get_total() : 0.0;
			$refunded = method_exists( $order, 'get_total_refunded' ) ? abs( (float) $order->get_total_refunded() ) : 0.0;
			$has_credit = $refunded > 0.00001 || '' !== $credit_status || '' !== $credit_booked;
			$invoice_ref = $this->processing_document_reference(
				(string) $order->get_meta( '_bros_octopus_free_invoice_journal', true ),
				absint( $order->get_meta( '_bros_octopus_free_invoice_document_nr', true ) )
			);
			$credit_ref = $this->processing_document_reference(
				(string) $order->get_meta( '_bros_octopus_free_credit_note_journal', true ),
				absint( $order->get_meta( '_bros_octopus_free_credit_note_document_nr', true ) )
			);
			if ( '' === $credit_ref ) {
				$credit_ref = $this->processing_document_reference(
					(string) $order->get_meta( '_bros_octopus_free_credit_journal', true ),
					absint( $order->get_meta( '_bros_octopus_free_credit_document_nr', true ) )
				);
			}
			$support_code = sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_support_code', true ) );
			if ( '' === $support_code ) {
				$support_code = sanitize_text_field( (string) $order->get_meta( '_bros_octopus_free_credit_support_code', true ) );
			}
			$id = absint( $order->get_id() );
			$url = method_exists( $order, 'get_edit_order_url' ) ? $order->get_edit_order_url() : admin_url( 'post.php?post=' . $id . '&action=edit' );
			$type = $has_credit ? __( 'Factuur + creditnota', 'bros-webshop-connector-for-octopus' ) : __( 'Factuur', 'bros-webshop-connector-for-octopus' );
			$search_blob = implode( ' ', array( (string) $id, $customer, $email, $invoice_ref, $credit_ref, $support_code, $status, $booked, $credit_status, $credit_booked ) );

			$rows[] = array(
				'id'             => $id,
				'url'            => $url,
				'date'           => $date,
				'customer'       => $customer,
				'email'          => $email,
				'amount_html'    => wc_price( $total, array( 'currency' => $currency ) ),
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				'refund_html'    => $refunded > 0.00001 ? sprintf( __( 'Terugbetaald %s', 'bros-webshop-connector-for-octopus' ), wc_price( $refunded, array( 'currency' => $currency ) ) ) : '',
				'octopus'        => '' !== $invoice_ref ? $invoice_ref : '-',
				/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
				'credit_octopus' => '' !== $credit_ref ? sprintf( __( 'CN %s', 'bros-webshop-connector-for-octopus' ), $credit_ref ) : '',
				'status_label'   => $bucket['label'],
				'bucket'         => $bucket['key'],
				'support_code'   => $support_code,
				'has_credit'     => $has_credit,
				'type'           => $type,
				'search_blob'    => $search_blob,
			);
		}
		return $rows;
	}

	private function processing_status_bucket( $status, $booked, $credit_status = '', $credit_booked = '' ) {
		$status        = strtoupper( (string) $status );
		$booked        = strtoupper( (string) $booked );
		$credit_status = strtoupper( (string) $credit_status );
		$credit_booked = strtoupper( (string) $credit_booked );

		$hard_fail = array( 'FAILED', 'DELIVERY_FAILED' );
		$needs_action = array( 'ACTION_REQUIRED', 'AUTH_REQUIRED', 'BLOCKED', 'BOOKTHROUGH_BLOCKED', 'DELIVERY_BLOCKED', 'INVOICE_CREATED_PDF_FAILED', 'INVOICE_CREATED_PDF_STORE_FAILED', 'QUEUE_UNAVAILABLE', 'WAITING_CONFIGURATION', 'CREDIT_NOTE_REQUIRED', 'CREDIT_NOTE_ACTION_REQUIRED', 'CREDIT_NOTE_AUTH_REQUIRED' );
		if ( in_array( $status, $hard_fail, true ) || 'NIET DOORGEBOEKT' === $booked || 'NIET DOORGEBOEKT' === $credit_booked ) {
			return array( 'key' => 'action', 'label' => __( 'Fout', 'bros-webshop-connector-for-octopus' ) );
		}
		if ( in_array( $status, $needs_action, true ) || in_array( $credit_status, $needs_action, true ) || in_array( $booked, array( 'SCHEDULING REQUIRED', 'BLOKKEERD BEDRAG' ), true ) || in_array( $credit_booked, array( 'SCHEDULING REQUIRED', 'BLOKKEERD BEDRAG' ), true ) ) {
			return array( 'key' => 'action', 'label' => __( 'Actie nodig', 'bros-webshop-connector-for-octopus' ) );
		}
		if ( in_array( $status, array( 'CREDIT_NOTE_WAITING_BATCH', 'CREDIT_NOTE_QUEUED', 'CREDIT_NOTE_CREATED', 'CREDIT_NOTE_RETRY_REQUIRED' ), true ) || in_array( $credit_status, array( 'WACHT OP BATCH', 'CREATE_PENDING', 'INVOICE_CREATED', 'RETRY_REQUIRED', 'QUEUED' ), true ) || 'WACHT OP BATCH' === $credit_booked ) {
			return array( 'key' => 'waiting', 'label' => __( 'Creditnota wacht op verwerking', 'bros-webshop-connector-for-octopus' ) );
		}
		if ( 'DOORGEBOEKT' === $credit_booked || in_array( $credit_status, array( 'DOORGEBOEKT', 'BOOKED' ), true ) || 'CREDIT_NOTE_BOOKED' === $status ) {
			return array( 'key' => 'booked', 'label' => __( 'Creditnota doorgeboekt', 'bros-webshop-connector-for-octopus' ) );
		}
		/*
		 * 1.0.50-test: non-green, non-terminal - see OrderStatusProjector::bucket()
		 * for the root cause (WooCommerce order #210 / Octopus V5/11) this status
		 * exists for. Deliberately reuses the existing 'waiting' bucket key (amber
		 * badge, "Wacht op verwerking" tab/count) rather than introducing a new
		 * tab/badge style, so this overview page needs no new UI surface for this
		 * fix - only the label text is distinct, so it is never confused with a
		 * real, book_through()-confirmed "Doorgeboekt".
		 */
		if ( 'MANUAL_CONFIRMED_UNVERIFIED' === $credit_booked || 'MANUAL_CONFIRMED_UNVERIFIED' === $credit_status || 'CREDIT_NOTE_MANUAL_CONFIRMED_UNVERIFIED' === $status ) {
			return array( 'key' => 'waiting', 'label' => __( 'Creditnota: handmatig uitgevoerd - niet technisch geverifieerd', 'bros-webshop-connector-for-octopus' ) );
		}
		if ( 'WAITING_BOOKTHROUGH_BATCH' === $status || 'WACHT OP BATCH' === $booked ) {
			return array( 'key' => 'waiting', 'label' => __( 'Factuur klaar - wacht op batch', 'bros-webshop-connector-for-octopus' ) );
		}
		if ( 'MANUAL_CONFIRMED_UNVERIFIED' === $booked || 'MANUAL_CONFIRMED_UNVERIFIED' === $status ) {
			return array( 'key' => 'waiting', 'label' => __( 'Handmatig uitgevoerd - niet technisch geverifieerd', 'bros-webshop-connector-for-octopus' ) );
		}
		if ( 'DOORGEBOEKT' === $booked || in_array( $status, array( 'BOOKED', 'B2C_PDF_SENT', 'OCTOPUS_EMAIL_SENT', 'PEPPOL_SENT', 'WAITING_DELIVERY' ), true ) ) {
			return array( 'key' => 'booked', 'label' => __( 'Doorgeboekt', 'bros-webshop-connector-for-octopus' ) );
		}
		return array( 'key' => 'waiting', 'label' => __( 'Wacht op verwerking', 'bros-webshop-connector-for-octopus' ) );
	}

	private function processing_document_reference( $journal, $document_nr ) {
		$journal = strtoupper( sanitize_text_field( (string) $journal ) );
		$document_nr = absint( $document_nr );
		if ( $document_nr <= 0 ) {
			return '';
		}
		return '' !== $journal ? $journal . '/' . $document_nr : (string) $document_nr;
	}


	private function next_batch_label( $timestamp ) {
		$timestamp = absint( $timestamp );
		if ( $timestamp <= 0 ) {
			return __( 'Not scheduled', 'bros-webshop-connector-for-octopus' );
		}
		return wp_date( 'H:i', $timestamp );
	}

	private function last_batch_label( array $batch ) {
		if ( empty( $batch['at'] ) ) {
			return __( 'Nog geen verwerking', 'bros-webshop-connector-for-octopus' );
		}
		$local = get_date_from_gmt( sanitize_text_field( (string) $batch['at'] ), 'Y-m-d H:i:s' );
		$ts = strtotime( $local );
		return $ts ? wp_date( 'H:i', $ts ) : __( 'Onbekend', 'bros-webshop-connector-for-octopus' );
	}

	private function last_batch_detail( array $batch ) {
		if ( empty( $batch ) ) {
			return __( 'Wordt gevuld na de eerste batch', 'bros-webshop-connector-for-octopus' );
		}
		$status = isset( $batch['status'] ) ? sanitize_key( (string) $batch['status'] ) : '';
		$count  = isset( $batch['processed_count'] ) ? absint( $batch['processed_count'] ) : 0;
		if ( 'ok' === $status ) {
			/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
			return sprintf( _n( '%d document verwerkt', '%d documenten verwerkt', $count, 'bros-webshop-connector-for-octopus' ), $count );
		}
		if ( 'empty' === $status ) {
			return __( 'Geen documenten nodig', 'bros-webshop-connector-for-octopus' );
		}
		return __( 'Controle aanbevolen', 'bros-webshop-connector-for-octopus' );
	}

	private function order_snapshot() {
		$result = array( 'processed_today' => 0, 'waiting' => 0, 'action_needed' => 0, 'last' => array() );
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return $result;
		}

		$orders = wc_get_orders(
			array(
				'limit'   => 50,
				'orderby' => 'date',
				'order'   => 'DESC',
				'return'  => 'objects',
			)
		);
		$today = wp_date( 'Y-m-d' );
		$labels = array(
			'BOOKED' => __( 'Verwerkt in Octopus', 'bros-webshop-connector-for-octopus' ),
			'B2C_PDF_SENT' => __( 'Verwerkt en factuurmail aangeboden', 'bros-webshop-connector-for-octopus' ),
			'PEPPOL_SENT' => __( 'Verwerkt en via Peppol verzonden', 'bros-webshop-connector-for-octopus' ),
			'OCTOPUS_EMAIL_SENT' => __( 'Verwerkt en door Octopus gemaild', 'bros-webshop-connector-for-octopus' ),
			'WAITING_DELIVERY' => __( 'Wacht op afleverstatus', 'bros-webshop-connector-for-octopus' ),
			'RETRY_REQUIRED' => __( 'Wacht op Octopus', 'bros-webshop-connector-for-octopus' ),
			'QUEUED' => __( 'Wacht op verwerking', 'bros-webshop-connector-for-octopus' ),
			'WAITING_CONFIGURATION' => __( 'Wacht op connector/dossier', 'bros-webshop-connector-for-octopus' ),
			'CREATE_PENDING' => __( 'Factuur wordt aangemaakt', 'bros-webshop-connector-for-octopus' ),
			'INVOICE_CREATED' => __( 'Factuur aangemaakt - afronding bezig', 'bros-webshop-connector-for-octopus' ),
			'PDF_READY' => __( 'Factuur klaar', 'bros-webshop-connector-for-octopus' ),
			'AUTH_REQUIRED' => __( 'Octopus opnieuw verbinden', 'bros-webshop-connector-for-octopus' ),
			'ACTION_REQUIRED' => __( 'Aandachtspunten', 'bros-webshop-connector-for-octopus' ),
			'CREDIT_NOTE_REQUIRED' => __( 'Creditnota nodig', 'bros-webshop-connector-for-octopus' ),
		);
		foreach ( $orders as $order ) {
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
				continue;
			}
			$status = strtoupper( (string) $order->get_meta( '_bros_octopus_free_status', true ) );
			if ( '' === $status ) {
				continue;
			}
			if ( empty( $result['last'] ) ) {
				$id = $order->get_id();
				$result['last'] = array(
					'id' => $id,
					'label' => isset( $labels[ $status ] ) ? $labels[ $status ] : $status,
					'url' => method_exists( $order, 'get_edit_order_url' ) ? $order->get_edit_order_url() : admin_url( 'post.php?post=' . absint( $id ) . '&action=edit' ),
				);
			}
			$date = $order->get_date_modified();
			if ( in_array( $status, array( 'BOOKED', 'B2C_PDF_SENT', 'PEPPOL_SENT', 'OCTOPUS_EMAIL_SENT' ), true ) && $date && $today === $date->date_i18n( 'Y-m-d' ) ) {
				$result['processed_today']++;
			}
			if ( in_array( $status, array( 'QUEUED', 'WAITING_CONFIGURATION', 'CREATE_PENDING', 'INVOICE_CREATED', 'RETRY_REQUIRED', 'WAITING_DELIVERY_SEQUENCE', 'WAITING_DELIVERY' ), true ) ) {
				$result['waiting']++;
			}
			if ( in_array( $status, array( 'AUTH_REQUIRED', 'ACTION_REQUIRED', 'CREDIT_NOTE_REQUIRED' ), true ) ) {
				$result['action_needed']++;
			}
		}
		return $result;
	}
}
