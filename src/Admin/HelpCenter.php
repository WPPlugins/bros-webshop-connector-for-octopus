<?php

namespace Bros\OctopusWooFree\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Central, expandable help surface. Keeps task screens short. */
final class HelpCenter {
	public function render() {
		if ( ! current_user_can( WizardController::CAPABILITY ) ) {
			wp_die( esc_html__( 'Je hebt onvoldoende rechten om deze pagina te bekijken.', 'bros-webshop-connector-for-octopus' ) );
		}
		$topic = isset( $_GET['topic'] ) ? sanitize_key( wp_unslash( $_GET['topic'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only context selector.
		?>
		<div class="wrap bros-octopus-free-admin">
			<div class="bros-octopus-free-shell">
				<header class="bros-octopus-free-header bros-octopus-free-header--compact">
					<div>
						<p class="bros-octopus-free-kicker"><?php echo esc_html__( 'Door B.R.O.S. Systeemdenker', 'bros-webshop-connector-for-octopus' ); ?></p>
						<h1><?php echo esc_html__( 'Help', 'bros-webshop-connector-for-octopus' ); ?></h1>
						<p class="bros-octopus-free-subtitle"><?php echo esc_html__( 'Contextuele hulp uit het officiële handboek, afgestemd op het scherm waarop je werkt.', 'bros-webshop-connector-for-octopus' ); ?></p>
					</div>
					<?php $help_topic = '' !== $topic ? $topic : 'help'; include BROS_OCTOPUS_FREE_DIR . 'admin/views/help-menu.php'; ?>
				</header>

				<nav class="bros-octopus-free-product-nav" aria-label="<?php echo esc_attr__( 'Connectornavigatie', 'bros-webshop-connector-for-octopus' ); ?>">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-connector' ) ); ?>"><?php echo esc_html__( 'Start', 'bros-webshop-connector-for-octopus' ); ?></a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-settings' ) ); ?>"><?php echo esc_html__( 'Instellingen', 'bros-webshop-connector-for-octopus' ); ?></a>
					<a class="is-current" href="<?php echo esc_url( admin_url( 'admin.php?page=bros-octopus-free-help' ) ); ?>"><?php echo esc_html__( 'Help', 'bros-webshop-connector-for-octopus' ); ?></a>
				</nav>

				<?php if ( '' !== $topic && 'help' !== $topic ) : ?>
				<section class="bros-octopus-free-card bros-octopus-free-help-context">
					<h2><?php echo esc_html__( 'Help voor dit scherm', 'bros-webshop-connector-for-octopus' ); ?></h2>
					<?php $this->render_context_topic( $topic ); ?>
				</section>
				<?php endif; ?>

				<section id="werking" class="bros-octopus-free-card bros-octopus-free-help-section">
					<h2><?php echo esc_html__( 'Hoe werkt de connector?', 'bros-webshop-connector-for-octopus' ); ?></h2>
					<div class="bros-octopus-free-process-flow bros-octopus-free-process-flow--compact">
						<strong><?php echo esc_html__( 'WooCommerce-bestelling', 'bros-webshop-connector-for-octopus' ); ?></strong><span>→</span><strong><?php echo esc_html__( 'Connector controleert', 'bros-webshop-connector-for-octopus' ); ?></strong><span>→</span><strong><?php echo esc_html__( 'Verkoopfactuur in Octopus', 'bros-webshop-connector-for-octopus' ); ?></strong>
					</div>
					<p><?php echo esc_html__( 'Na betaling maakt de connector de verkoopfactuur in Octopus, leest die terug voor een centcontrole en bewaart de officiële pdf veilig op je server. Doorboeken gebeurt daarna automatisch in batches, meestal ongeveer een uur nadat de eerste factuur in de wachtrij kwam. Pas na een bevestigde doorboeking wordt de factuur verzonden.', 'bros-webshop-connector-for-octopus' ); ?></p>
					<p class="bros-octopus-free-help-manual-ref"><?php echo esc_html__( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ); ?></p>
				</section>

				<section id="faq" class="bros-octopus-free-card bros-octopus-free-help-section">
					<h2><?php echo esc_html__( 'FAQ', 'bros-webshop-connector-for-octopus' ); ?></h2>
					<?php foreach ( $this->faq() as $item ) : ?>
						<details class="bros-octopus-free-help-faq"><summary><?php echo esc_html( $item[0] ); ?></summary><p><?php echo esc_html( $item[1] ); ?></p></details>
					<?php endforeach; ?>
				</section>

				<section id="problemen" class="bros-octopus-free-card bros-octopus-free-help-section">
					<h2><?php echo esc_html__( 'Problemen oplossen', 'bros-webshop-connector-for-octopus' ); ?></h2>
					<ul class="bros-octopus-free-help-list">
						<li><strong><?php echo esc_html__( 'Wacht op verwerking', 'bros-webshop-connector-for-octopus' ); ?></strong> - <?php echo esc_html__( 'De bestelling is betaald en staat klaar. Normaal hoef je niets te doen.', 'bros-webshop-connector-for-octopus' ); ?></li>
						<li><strong><?php echo esc_html__( 'Factuur klaar - wacht op batch', 'bros-webshop-connector-for-octopus' ); ?></strong> - <?php echo esc_html__( 'De factuur of creditnota staat al in Octopus en wacht op de automatische doorboeking. Dit is normaal.', 'bros-webshop-connector-for-octopus' ); ?></li>
						<li><strong><?php echo esc_html__( 'Doorgeboekt', 'bros-webshop-connector-for-octopus' ); ?></strong> - <?php echo esc_html__( 'Octopus heeft voor precies dit document bevestigd dat het doorboeken gelukt is.', 'bros-webshop-connector-for-octopus' ); ?></li>
						<li><strong><?php echo esc_html__( 'Handmatig uitgevoerd - niet technisch geverifieerd', 'bros-webshop-connector-for-octopus' ); ?></strong> - <?php echo esc_html__( 'Uitvoeren (F12) werd handmatig gebruikt en de connector vond het document terug, maar Octopus gaf geen harde bevestiging van de doorboeking. Controleer het document in Octopus.', 'bros-webshop-connector-for-octopus' ); ?></li>
						<li><strong><?php echo esc_html__( 'Actie nodig', 'bros-webshop-connector-for-octopus' ); ?></strong> - <?php echo esc_html__( 'De connector kon niet veilig verder en stopte in plaats van te gokken. Open de bestelling en lees de uitleg en supportcode in het statusvak.', 'bros-webshop-connector-for-octopus' ); ?></li>
					</ul>
					<p class="bros-octopus-free-help-manual-ref"><?php echo esc_html__( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ); ?></p>
				</section>

				<section id="privacy" class="bros-octopus-free-card bros-octopus-free-help-section">
					<h2><?php echo esc_html__( 'Privacy & beveiliging', 'bros-webshop-connector-for-octopus' ); ?></h2>
					<ul class="bros-octopus-free-checklist">
						<li><?php echo esc_html__( 'Facturen, klantgegevens en bedragen gaan rechtstreeks van je webshop naar Octopus en niet via de centrale B.R.O.S.-server.', 'bros-webshop-connector-for-octopus' ); ?></li>
						<li><?php echo esc_html__( 'De centrale B.R.O.S.-server wordt alleen gebruikt voor de beveiligde Octopus-koppeling. Technische toegangstokens passeren daarbij kortstondig en versleuteld.', 'bros-webshop-connector-for-octopus' ); ?></li>
						<li><?php echo esc_html__( 'Je Octopus-wachtwoord komt nooit bij B.R.O.S. terecht. Je logt rechtstreeks in op de officiële Octopus-inlogpagina.', 'bros-webshop-connector-for-octopus' ); ?></li>
							<li><?php echo esc_html__( 'Octopus-factuur-pdf’s worden buiten de publieke WordPress-map opgeslagen of beveiligd bewaard en zijn alleen via gecontroleerde toegang te openen.', 'bros-webshop-connector-for-octopus' ); ?></li>
					</ul>
					<p class="bros-octopus-free-help-manual-ref"><?php echo esc_html__( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ); ?></p>
				</section>

				<section id="versie" class="bros-octopus-free-card bros-octopus-free-help-section">
					<h2><?php echo esc_html__( 'Versie & updates', 'bros-webshop-connector-for-octopus' ); ?></h2>
					<p><strong><?php echo esc_html( 'v' . BROS_OCTOPUS_FREE_VERSION ); ?></strong> · <code><?php echo esc_html( BROS_OCTOPUS_FREE_BUILD_ID ); ?></code></p>
					<ul>
						<li><?php echo esc_html__( 'Updates verschijnen in het gewone WordPress-updatescherm, zoals bij andere plugins uit de WordPress-pluginbibliotheek.', 'bros-webshop-connector-for-octopus' ); ?></li>
						<li><?php echo esc_html__( 'Bij een gewone update blijven je Octopus-koppeling, administratie, boekjaar, dagboeken, boekhoudinstellingen, wachtrij en ordergegevens bewaard.', 'bros-webshop-connector-for-octopus' ); ?></li>
						<li><?php echo esc_html__( 'Als de interne opslag tussen versies wijzigt, zet de connector bestaande gegevens automatisch om voordat de nieuwe versie ze gebruikt.', 'bros-webshop-connector-for-octopus' ); ?></li>
						<li><?php echo esc_html__( 'Maak vóór een update een back-up. De connector heeft geen ingebouwde knop om met één klik naar een oudere versie terug te keren.', 'bros-webshop-connector-for-octopus' ); ?></li>
					</ul>
					<p class="bros-octopus-free-help-manual-ref"><?php echo esc_html__( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ); ?></p>
				</section>

				<section id="support" class="bros-octopus-free-card bros-octopus-free-help-section">
					<h2><?php echo esc_html__( 'Support', 'bros-webshop-connector-for-octopus' ); ?></h2>
					<p><?php echo esc_html__( 'Vermeld bij een supportvraag het WooCommerce-bestelnummer, de supportcode uit het statusvak en je connectorversie. Stuur nooit je Octopus-wachtwoord of volledige klantgegevens mee. B.R.O.S.-support helpt met de technische werking; fiscale en boekhoudkundige keuzes horen bij je boekhouder of accountant.', 'bros-webshop-connector-for-octopus' ); ?></p>
					<a class="button button-secondary" href="mailto:support@bros-systeemdenker.be?subject=<?php echo rawurlencode( 'Support B.R.O.S. Webshop Connector for Octopus' ); ?>"><?php echo esc_html__( 'Stel een vraag', 'bros-webshop-connector-for-octopus' ); ?></a>
					<p class="bros-octopus-free-help-manual-ref"><?php echo esc_html__( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ); ?></p>
				</section>

				<section id="over" class="bros-octopus-free-card bros-octopus-free-help-section">
					<h2><?php echo esc_html__( 'Over B.R.O.S. Systeemdenker', 'bros-webshop-connector-for-octopus' ); ?></h2>
					<p><?php echo esc_html__( 'B.R.O.S. Systeemdenker ontwikkelt praktische oplossingen voor een gestructureerde digitale administratie. De B.R.O.S. Webshop Connector for Octopus volgt hetzelfde principe: eerst structuur en controle, daarna automatiseren.', 'bros-webshop-connector-for-octopus' ); ?></p>
					<a class="button button-secondary" href="https://bros-systeemdenker.be/" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Ontdek de B.R.O.S.-methode', 'bros-webshop-connector-for-octopus' ); ?></a>
				</section>
			</div>
		</div>
		<?php
	}

	private function render_context_topic( $topic ) {
		$generic_reference = __( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' );
		$topics = array(
			'welcome' => array(
				'title' => __( 'Welkom', 'bros-webshop-connector-for-octopus' ),
				'intro' => __( 'Start hier de installatie. De connector begeleidt je daarna stap voor stap naar de Octopus-verbinding en de boekhoudinstellingen.', 'bros-webshop-connector-for-octopus' ),
				'reference' => __( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ),
			),
			'octopus_connect' => array(
				'title' => __( 'Octopus-verbinding', 'bros-webshop-connector-for-octopus' ),
				'intro' => __( 'Klik op Verbinden met Octopus en log in op de officiële Octopus-inlogpagina. Je Octopus-wachtwoord loopt niet via de plugin of via B.R.O.S.', 'bros-webshop-connector-for-octopus' ),
				'bullets' => array(
					__( 'Kies daarna de Octopus-administratie waarin de webshopfacturen moeten komen.', 'bros-webshop-connector-for-octopus' ),
					__( 'De administratiekeuze wordt pas bewaard wanneer je op Opslaan en verder klikt.', 'bros-webshop-connector-for-octopus' ),
					__( 'Een wijziging van administratie past geen bestaande facturen of boekingen aan.', 'bros-webshop-connector-for-octopus' ),
				),
				'reference' => __( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ),
			),
			'system_check' => array(
				'title' => __( 'Systeemcontrole', 'bros-webshop-connector-for-octopus' ),
				'intro' => __( 'De connector controleert hier onder meer WordPress, WooCommerce, PHP, HTTPS, WooCommerce-achtergrondtaken en veilige opslag van factuur-pdf’s.', 'bros-webshop-connector-for-octopus' ),
				'bullets' => array(
					__( 'Alles groen? Dan kun je verder zonder iets te wijzigen.', 'bros-webshop-connector-for-octopus' ),
					__( 'Geel of rood? Open Technische details tonen. Gebruik die informatie voor je hostingprovider of B.R.O.S.-support.', 'bros-webshop-connector-for-octopus' ),
				),
				'reference' => __( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ),
			),
			'accounting_setup' => array(
				'title' => __( 'Boekjaar & dagboeken', 'bros-webshop-connector-for-octopus' ),
				'intro' => __( 'Kies een bestaand open boekjaar en de bestaande Octopus-verkoopdagboeken voor verkoopfacturen en creditnota’s. De connector leest deze gegevens uit Octopus en maakt zelf geen boekjaar of dagboek aan.', 'bros-webshop-connector-for-octopus' ),
				'bullets' => array(
					__( 'Controleer voor elk gebruikt dagboek één keer dat Decimalen eenheidsprijs op 0,0001 staat.', 'bros-webshop-connector-for-octopus' ),
					__( 'Bevestig dat je begrijpt dat gebundeld doorboeken ook andere nog openstaande documenten uit hetzelfde dagboek kan meenemen.', 'bros-webshop-connector-for-octopus' ),
					__( 'Een apart verkoopdagboek voor de webshop is aanbevolen als je ongewenste vermenging met andere verkoopfacturen wilt vermijden.', 'bros-webshop-connector-for-octopus' ),
				),
				'reference' => __( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ),
			),
			'invoice_preflight' => array(
				'title' => __( 'Afronding', 'bros-webshop-connector-for-octopus' ),
				'intro' => __( 'Dit scherm vat de gekozen administratie, het boekjaar, de dagboeken, de Octopus-verbinding en de btw-routes samen. Los een zichtbaar aandachtspunt op voordat je activeert.', 'bros-webshop-connector-for-octopus' ),
				'bullets' => array(
					__( 'Nieuwe facturen worden automatisch via Octopus verzonden (Peppol wanneer mogelijk) zodra de installatie is afgerond.', 'bros-webshop-connector-for-octopus' ),
					__( 'Pas na Afronden en activeren verwerkt de connector echte bestellingen.', 'bros-webshop-connector-for-octopus' ),
					__( 'Maak daarna eerst één gecontroleerde testbestelling en kijk de echte factuur in Octopus na.', 'bros-webshop-connector-for-octopus' ),
				),
				'reference' => __( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ),
			),
			'settings' => array(
				'title' => __( 'Instellingen', 'bros-webshop-connector-for-octopus' ),
				'intro' => __( 'Via Instellingen kun je de wizardstappen later opnieuw openen en een bestaande configuratie controleren of aanpassen. Je opgeslagen configuratie blijft behouden totdat je bewust een keuze wijzigt en opslaat.', 'bros-webshop-connector-for-octopus' ),
				'bullets' => array(
					__( 'Een wijziging aan de gekoppelde administratie of instellingen herschrijft geen bestaande Octopus-facturen.', 'bros-webshop-connector-for-octopus' ),
					__( 'Controleer fiscale keuzes altijd met je boekhouder of accountant.', 'bros-webshop-connector-for-octopus' ),
				),
				'reference' => __( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ),
			),
			'overview' => array(
				'title' => __( 'Startoverzicht', 'bros-webshop-connector-for-octopus' ),
				'intro' => __( 'Het Startoverzicht toont de toestand van de verbinding en configuratie, een snelkoppeling naar instellingen, en na de installatie de toegang tot je WooCommerce-bestellingen en verwerking.', 'bros-webshop-connector-for-octopus' ),
				'reference' => __( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ),
			),
			'processing' => array(
				'title' => __( 'Verwerkingsoverzicht', 'bros-webshop-connector-for-octopus' ),
				'intro' => __( 'Dit overzicht toont recente WooCommerce-bestellingen en hun Octopus-status. Je kunt filteren en zoeken op onder meer bestelling, klant, Octopus-document en supportcode.', 'bros-webshop-connector-for-octopus' ),
				'bullets' => array(
					__( 'Dit scherm is alleen-lezen: het opent geen Octopus-verbinding en start geen verwerking.', 'bros-webshop-connector-for-octopus' ),
					__( 'Factuur klaar - wacht op batch is normaal. De wachtrij wordt automatisch verwerkt, meestal ongeveer een uur nadat de eerste factuur in de wachtrij kwam.', 'bros-webshop-connector-for-octopus' ),
					__( 'Er is geen knop om een gewone batch handmatig te starten. Alleen een concrete foutstatus kan een gerichte herstelactie tonen op de bestelling zelf.', 'bros-webshop-connector-for-octopus' ),
				),
				'reference' => __( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ),
			),
			'product_mappings' => array(
				'title' => __( 'Productkoppelingen', 'bros-webshop-connector-for-octopus' ),
				'intro' => __( 'Productkoppelingen zijn optioneel. Je facturen blijven correct zonder artikelkoppeling; alleen het veld Artikel in Octopus blijft dan leeg.', 'bros-webshop-connector-for-octopus' ),
				'bullets' => array(
					__( 'Maak het artikel eerst in Octopus aan met een uniek Extern Product Nr.', 'bros-webshop-connector-for-octopus' ),
					__( 'Haal daarna de artikellijst op en koppel het WooCommerce-product aan het bestaande Octopus-artikel.', 'bros-webshop-connector-for-octopus' ),
					__( 'B.R.O.S. leest Octopus-artikelen uit, maar maakt of wijzigt ze niet.', 'bros-webshop-connector-for-octopus' ),
				),
				'reference' => __( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ),
			),
			'order_status' => array(
				'title' => __( 'Bestelling & factuurstatus', 'bros-webshop-connector-for-octopus' ),
				'intro' => __( 'Het B.R.O.S. Webshop Connector statusvak bij de WooCommerce-bestelling toont de actuele verwerking, het Octopus-document, klantclassificatie, btw-route, centcontrole en factuurverzending. Het vak ververst zichzelf ongeveer elke 20 seconden.', 'bros-webshop-connector-for-octopus' ),
				'bullets' => array(
					__( 'Factuur klaar - wacht op batch is een normale tussenstatus en vraagt geen handmatige actie.', 'bros-webshop-connector-for-octopus' ),
					__( 'Doorgeboekt is groen en betekent dat Octopus de doorboeking van precies dit document heeft bevestigd.', 'bros-webshop-connector-for-octopus' ),
					__( 'Handmatig uitgevoerd - niet technisch geverifieerd is oranje en is niet hetzelfde als Doorgeboekt. Controleer het document dan in Octopus.', 'bros-webshop-connector-for-octopus' ),
					__( 'Bij een terugbetaling toont hetzelfde statusvak ook de creditnotastatus.', 'bros-webshop-connector-for-octopus' ),
				),
				'reference' => __( 'Meer uitleg: raadpleeg de volledige handleiding (PDF).', 'bros-webshop-connector-for-octopus' ),
			),
		);

		$item = isset( $topics[ $topic ] ) ? $topics[ $topic ] : array(
			'title' => __( 'Connectorhulp', 'bros-webshop-connector-for-octopus' ),
			'intro' => __( 'Gebruik de volledige handleiding (PDF) of de FAQ hieronder.', 'bros-webshop-connector-for-octopus' ),
		);
		$reference = isset( $item['reference'] ) ? $item['reference'] : $generic_reference;
		echo '<h3>' . esc_html( $item['title'] ) . '</h3><p>' . esc_html( $item['intro'] ) . '</p>';
		if ( ! empty( $item['bullets'] ) && is_array( $item['bullets'] ) ) {
			echo '<ul class="bros-octopus-free-help-list">';
			foreach ( $item['bullets'] as $bullet ) {
				echo '<li>' . esc_html( $bullet ) . '</li>';
			}
			echo '</ul>';
		}
		echo '<p class="bros-octopus-free-help-manual-ref">' . esc_html( $reference ) . '</p>';
	}

	private function faq() {
		return array(
			array( __( 'Wanneer wordt een bestelling naar Octopus gestuurd?', 'bros-webshop-connector-for-octopus' ), __( 'Zodra WooCommerce de bestelling als betaald ziet, plant de connector de verwerking in. Een bestelling die nog op betaling wacht, wordt niet verwerkt.', 'bros-webshop-connector-for-octopus' ) ),
			array( __( 'Moet ik een wachtende batch zelf starten?', 'bros-webshop-connector-for-octopus' ), __( 'Nee. De wachtrij wordt automatisch verwerkt, meestal ongeveer een uur nadat de eerste factuur in de wachtrij kwam. Er is geen knop om een gewone batch handmatig te starten.', 'bros-webshop-connector-for-octopus' ) ),
			array( __( 'Kan dezelfde bestelling twee keer worden geboekt?', 'bros-webshop-connector-for-octopus' ), __( 'De connector bewaart de koppeling met het Octopus-document en gebruikt lokale reserveringen, controles en read-back om onbedoelde dubbele verwerking te voorkomen. Bij onzekerheid stopt hij liever dan blind opnieuw te schrijven.', 'bros-webshop-connector-for-octopus' ) ),
			array( __( 'Wat betekent de oranje status Handmatig uitgevoerd - niet technisch geverifieerd?', 'bros-webshop-connector-for-octopus' ), __( 'Een beheerder heeft Uitvoeren (F12) in Octopus gebruikt en de connector vond het document terug, maar Octopus gaf geen harde bevestiging dat het definitief is doorgeboekt. Controleer documentnummer, klant, bedragen, btw en boekingsstatus in Octopus.', 'bros-webshop-connector-for-octopus' ) ),
			array( __( 'Welke btw-situaties verwerkt de connector?', 'bros-webshop-connector-for-octopus' ), __( 'Belgische verkopen met 21% btw. Een bestelling met een ander tarief, gemengde tarieven of een niet-Belgisch adres krijgt Actie nodig; de connector schrijft dan niets naar Octopus en wijzigt de bestelling niet.', 'bros-webshop-connector-for-octopus' ) ),
			array( __( 'Kunnen verkoopfacturen en creditnota’s naar verschillende dagboeken?', 'bros-webshop-connector-for-octopus' ), __( 'Ja. Je kunt hetzelfde verkoopdagboek gebruiken of voor creditnota’s een ander bestaand geschikt Octopus-verkoopdagboek kiezen.', 'bros-webshop-connector-for-octopus' ) ),
			array( __( 'Waarom moet ik 0,0001 in Octopus controleren?', 'bros-webshop-connector-for-octopus' ), __( 'De connector kan deze dagboekinstelling niet betrouwbaar via de Octopus-API uitlezen. Controleer daarom één keer per gebruikt dagboek dat Decimalen eenheidsprijs op 0,0001 staat, zodat Octopus en WooCommerce tot op de cent gelijk rekenen.', 'bros-webshop-connector-for-octopus' ) ),
			array( __( 'Wat betekent gebundeld doorboeken?', 'bros-webshop-connector-for-octopus' ), __( 'De connector groepeert documenten per verkoopdagboek en boekt ze samen door. Octopus kan daarbij ook andere nog openstaande documenten uit hetzelfde dagboek meenemen. Daarom is een apart webshopdagboek aanbevolen.', 'bros-webshop-connector-for-octopus' ) ),
			array( __( 'Wat gebeurt er bij een terugbetaling?', 'bros-webshop-connector-for-octopus' ), __( 'De connector maakt van een WooCommerce-terugbetaling een creditnota in Octopus. De creditnota regelt de boekhouding, niet de geldstroom. Bij een gedeeltelijke terugbetaling moet je in WooCommerce per product aangeven wat je terugbetaalt.', 'bros-webshop-connector-for-octopus' ) ),
			array( __( 'Verlies ik mijn instellingen bij een update?', 'bros-webshop-connector-for-octopus' ), __( 'Nee. Een gewone update vervangt de pluginbestanden en bewaart de configuratie. Maak vóór een update wel een back-up, want de connector heeft geen ingebouwde terug-naar-vorige-versieknop.', 'bros-webshop-connector-for-octopus' ) ),
			array( __( 'Wat moet ik zelf nog doen in Octopus?', 'bros-webshop-connector-for-octopus' ), __( 'Controleer je eerste testfactuur en volg daarna je normale boekhoudworkflow in Octopus. Bij fiscale of boekhoudkundige twijfel beslist je boekhouder of accountant.', 'bros-webshop-connector-for-octopus' ) ),
		);
	}
}
