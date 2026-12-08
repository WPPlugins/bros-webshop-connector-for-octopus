<?php

namespace Bros\OctopusWooFree\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SupportCode {
	const DEPENDENCY_WOOCOMMERCE_MISSING = 'BROS-WOO-001';
	const WIZARD_NONCE_FAILED             = 'BROS-WOO-002';
	const WIZARD_CAPABILITY_FAILED        = 'BROS-WOO-003';
	const PERSISTENCE_MIGRATION_FAILED    = 'BROS-OCT-SYS-001';
	const AUTH_MISSING_FIELDS             = 'BROS-OCT-AUTH-001';
	const AUTH_CONNECTION_FAILED          = 'BROS-OCT-AUTH-002';
	const AUTH_REJECTED                   = 'BROS-OCT-AUTH-003';
	const AUTH_TOKEN_STORAGE_FAILED       = 'BROS-OCT-AUTH-004';
	const DOSSIER_LIST_FAILED             = 'BROS-OCT-AUTH-005';
	const AUTH_SESSION_EXPIRED            = 'BROS-OCT-AUTH-006';
	const DOSSIER_SELECTION_INVALID       = 'BROS-OCT-AUTH-007';
	const DOSSIER_CONNECT_FAILED          = 'BROS-OCT-AUTH-008';
	const DOSSIER_TOKEN_STORAGE_FAILED    = 'BROS-OCT-AUTH-009';
	const BOOKYEARS_READ_FAILED           = 'BROS-OCT-AUTH-010';
	const BOOKYEAR_SELECTION_INVALID       = 'BROS-OCT-CFG-001';
	const JOURNALS_READ_FAILED             = 'BROS-OCT-CFG-002';
	const JOURNAL_SELECTION_INVALID        = 'BROS-OCT-CFG-003';
	const DOSSIER_SESSION_EXPIRED          = 'BROS-OCT-CFG-004';
	const MAPPING_SESSION_EXPIRED          = 'BROS-OCT-MAP-001';
	const ACCOUNTS_READ_FAILED             = 'BROS-OCT-MAP-002';
	const VAT_CODES_READ_FAILED            = 'BROS-OCT-MAP-003';
	const MAPPING_SELECTION_INVALID        = 'BROS-OCT-MAP-004';
	const JOURNAL_DETAIL_READ_FAILED        = 'BROS-OCT-CFG-005';
	const JOURNAL_NUMBER_UNAVAILABLE        = 'BROS-OCT-CFG-006';
	const JOURNAL_CONFIRMATION_REQUIRED      = 'BROS-OCT-CFG-007';
	const TEST_RUNTIME_BLOCKED              = 'BROS-WOO-101';
	const ORDER_NOT_PAID                   = 'BROS-WOO-102';
	const ORDER_PROCESSING_LOCKED          = 'BROS-WOO-103';
	const ORDER_REFUND_REQUIRES_CREDIT     = 'BROS-WOO-104';
	// Phase 2A fiscal stripping (Free = Belgium-only, 21%-VAT-only).
	const FREE_INTERNATIONAL_NOT_SUPPORTED = 'BROS-WOO-105';
	const FREE_MIXED_VAT_NOT_SUPPORTED     = 'BROS-OCT-VAT-203';
	const FREE_VAT_RATE_NOT_SUPPORTED      = 'BROS-OCT-VAT-204';
	const RUNTIME_AUTH_REQUIRED             = 'BROS-OCT-AUTH-201';
	const RELATION_LOOKUP_FAILED            = 'BROS-OCT-REL-201';
	const RELATION_AMBIGUOUS                = 'BROS-OCT-REL-202';
	const RELATION_CREATE_FAILED            = 'BROS-OCT-REL-203';
	const RELATION_CREATE_UNCERTAIN         = 'BROS-OCT-REL-204';
	const RELATION_LOOKUP_RETRY             = 'BROS-OCT-REL-205';
	const RELATION_API_ERROR                = 'BROS-OCT-REL-206';
	const RELATION_IDENTITY_MISMATCH        = 'BROS-OCT-REL-207';
	const ORDER_MAPPING_UNSUPPORTED         = 'BROS-OCT-MAP-201';
	const NL_TAX_POLICY_REQUIRED            = 'BROS-OCT-NL-201';
	const JOURNAL_RUNTIME_LOCKED            = 'BROS-OCT-INV-201';
	const JOURNAL_RUNTIME_READ_FAILED       = 'BROS-OCT-INV-202';
	const INVOICE_PRECHECK_UNCERTAIN        = 'BROS-OCT-INV-203';
	const INVOICE_CREATE_FAILED             = 'BROS-OCT-INV-204';
	const INVOICE_CREATE_UNCERTAIN          = 'BROS-OCT-INV-205';
	const INVOICE_VERIFY_UNCERTAIN          = 'BROS-OCT-INV-206';
	const PDF_GENERATE_FAILED               = 'BROS-OCT-INV-207';
	const PDF_STORE_FAILED                  = 'BROS-OCT-INV-208';
	const BOOKTHROUGH_FAILED                = 'BROS-OCT-INV-209';
	const BOOKTHROUGH_UNCERTAIN             = 'BROS-OCT-INV-210';
	const BOOKTHROUGH_RIGHT_MISSING         = 'BROS-OCT-INV-211';
	const INVOICE_AMOUNT_MISMATCH           = 'BROS-OCT-INV-214';
	const BOOKTHROUGH_BATCH_LIMIT           = 'BROS-OCT-INV-215';
	const BOOKTHROUGH_BATCH_BLOCKED         = 'BROS-OCT-INV-216';
	const BOOKTHROUGH_POINTER_MISMATCH      = 'BROS-OCT-INV-217';
	const DMS_ATTACHMENT_FAILED             = 'BROS-OCT-INV-212';
	const DMS_ATTACHMENT_UNCERTAIN          = 'BROS-OCT-INV-213';
	const B2C_EMAIL_INVALID                 = 'BROS-OCT-SEND-201';
	const B2C_EMAIL_FAILED                  = 'BROS-OCT-SEND-202';
	const B2C_EMAIL_UNCERTAIN               = 'BROS-OCT-SEND-203';
	const DELIVERY_SEQUENCE_BLOCKED         = 'BROS-OCT-SEND-204';
	const B2C_DELIVERY_BLOCKED               = 'BROS-OCT-SEND-205';
	const DELIVERY_RETRY_SCHEDULING_FAILED  = 'BROS-OCT-SEND-206';
	const DELIVERY_RETRY_EXHAUSTED          = 'BROS-OCT-SEND-207';
	const VAT_VALIDATION_REQUIRED           = 'BROS-OCT-VAT-201';
	const VAT_REGIME_ACTION_REQUIRED        = 'BROS-OCT-VAT-202';
	const OSS_MAPPING_REQUIRED              = 'BROS-OCT-OSS-201';
	const REFUND_NOT_CONFIRMED              = 'BROS-OCT-REFUND-201';
	const OAUTH_CONFIG_REQUIRED             = 'BROS-OCT-OAUTH-201';
	const OAUTH_STATE_INVALID               = 'BROS-OCT-OAUTH-202';
	const OAUTH_AUTHORIZATION_FAILED        = 'BROS-OCT-OAUTH-203';
	const OAUTH_TOKEN_EXCHANGE_FAILED       = 'BROS-OCT-OAUTH-204';
	const OAUTH_TOKEN_STORAGE_FAILED        = 'BROS-OCT-OAUTH-205';
	const PEPPOL_TEST_ENVIRONMENT_REQUIRED  = 'BROS-OCT-PEPPOL-201';
	const PEPPOL_SEND_FAILED                 = 'BROS-OCT-PEPPOL-202';
	const PEPPOL_SEND_UNCERTAIN              = 'BROS-OCT-PEPPOL-203';
	const PEPPOL_DELIVERY_FAILED             = 'BROS-OCT-PEPPOL-204';
	const PEPPOL_DELIVERY_UNCERTAIN          = 'BROS-OCT-PEPPOL-205';
	const PEPPOL_FROM_EMAIL_INVALID          = 'BROS-OCT-PEPPOL-206';
	const MODULE_BLOCKED                    = 'BROS-OCT-MOD-201';

	public static function descriptions() {
		return array(
			self::DEPENDENCY_WOOCOMMERCE_MISSING => __( 'WooCommerce is niet actief.', 'bros-webshop-connector-for-octopus' ),
			self::WIZARD_NONCE_FAILED             => __( 'De beveiligingscontrole van de wizard is mislukt.', 'bros-webshop-connector-for-octopus' ),
			self::WIZARD_CAPABILITY_FAILED        => __( 'Je hebt onvoldoende rechten voor deze actie.', 'bros-webshop-connector-for-octopus' ),
			self::PERSISTENCE_MIGRATION_FAILED    => __( 'De lokale pluginopslag kon niet worden bijgewerkt.', 'bros-webshop-connector-for-octopus' ),
			self::AUTH_MISSING_FIELDS             => __( 'Vul Software House ID, accountnaam en wachtwoord in.', 'bros-webshop-connector-for-octopus' ),
			self::AUTH_CONNECTION_FAILED          => __( 'WordPress kon Octopus niet bereiken.', 'bros-webshop-connector-for-octopus' ),
			self::AUTH_REJECTED                   => __( 'Octopus heeft de authenticatie geweigerd.', 'bros-webshop-connector-for-octopus' ),
			self::AUTH_TOKEN_STORAGE_FAILED       => __( 'De tijdelijke beveiligde authenticatiesessie kon niet worden bewaard.', 'bros-webshop-connector-for-octopus' ),
			self::DOSSIER_LIST_FAILED             => __( 'De Octopus-dossierlijst kon niet worden opgehaald.', 'bros-webshop-connector-for-octopus' ),
			self::AUTH_SESSION_EXPIRED            => __( 'De tijdelijke Octopus-sessie is verlopen. Verbind opnieuw.', 'bros-webshop-connector-for-octopus' ),
			self::DOSSIER_SELECTION_INVALID       => __( 'Het gekozen dossier staat niet in de door Octopus teruggegeven lijst.', 'bros-webshop-connector-for-octopus' ),
			self::DOSSIER_CONNECT_FAILED          => __( 'Octopus kon het gekozen dossier niet openen.', 'bros-webshop-connector-for-octopus' ),
			self::DOSSIER_TOKEN_STORAGE_FAILED    => __( 'De tijdelijke beveiligde dossiersessie kon niet worden bewaard.', 'bros-webshop-connector-for-octopus' ),
			self::BOOKYEARS_READ_FAILED           => __( 'De administratie is geopend, maar de boekjaren konden niet veilig worden gecontroleerd.', 'bros-webshop-connector-for-octopus' ),
			self::BOOKYEAR_SELECTION_INVALID       => __( 'Het gekozen boekjaar staat niet in de door Octopus teruggegeven lijst.', 'bros-webshop-connector-for-octopus' ),
			self::JOURNALS_READ_FAILED             => __( 'De verkoopdagboeken konden niet veilig uit Octopus worden opgehaald.', 'bros-webshop-connector-for-octopus' ),
			self::JOURNAL_SELECTION_INVALID        => __( 'Het gekozen verkoopdagboek is niet geschikt of staat niet in de Octopus-lijst.', 'bros-webshop-connector-for-octopus' ),
			self::DOSSIER_SESSION_EXPIRED          => __( 'De veilige Octopus-verbinding kon niet automatisch worden vernieuwd. Je instellingen blijven bewaard.', 'bros-webshop-connector-for-octopus' ),
			self::MAPPING_SESSION_EXPIRED          => __( 'De veilige Octopus-verbinding kon niet automatisch worden vernieuwd tijdens de boekhoudinstellingen. Je instellingen blijven bewaard.', 'bros-webshop-connector-for-octopus' ),
			self::ACCOUNTS_READ_FAILED             => __( 'De Octopus-rekeningen konden niet veilig worden opgehaald.', 'bros-webshop-connector-for-octopus' ),
			self::VAT_CODES_READ_FAILED            => __( 'De Octopus-btw-codes konden niet veilig worden opgehaald.', 'bros-webshop-connector-for-octopus' ),
			self::MAPPING_SELECTION_INVALID        => __( 'De gekozen boekhoudkundige mapping is onvolledig of ongeldig.', 'bros-webshop-connector-for-octopus' ),
			self::JOURNAL_DETAIL_READ_FAILED        => __( 'Het gekozen verkoopdagboek kon niet volledig worden gecontroleerd.', 'bros-webshop-connector-for-octopus' ),
			self::JOURNAL_NUMBER_UNAVAILABLE        => __( 'Octopus gaf geen bruikbaar volgend documentnummer terug voor het gekozen verkoopdagboek.', 'bros-webshop-connector-for-octopus' ),
			self::JOURNAL_CONFIRMATION_REQUIRED      => __( 'De boekjaar- en dagboekkeuze is opgeslagen, maar één of meer eenmalige Octopus-controles moeten nog worden bevestigd.', 'bros-webshop-connector-for-octopus' ),
			self::TEST_RUNTIME_BLOCKED              => __( 'De gecontroleerde orderverwerking is niet actief of de gekozen administratie is niet expliciet voor verwerking geactiveerd.', 'bros-webshop-connector-for-octopus' ),
			self::ORDER_NOT_PAID                   => __( 'De WooCommerce-order is nog niet betaald.', 'bros-webshop-connector-for-octopus' ),
			self::ORDER_PROCESSING_LOCKED          => __( 'Deze order wordt al verwerkt.', 'bros-webshop-connector-for-octopus' ),
			self::ORDER_REFUND_REQUIRES_CREDIT     => __( 'Deze WooCommerce-refund kan niet veilig automatisch als Octopus-creditnota worden verdeeld of aan de oorspronkelijke factuur worden gekoppeld. Menselijke controle is nodig.', 'bros-webshop-connector-for-octopus' ),
			/* translators: The percent sign denotes the literal Belgian 21% VAT rate. */
			self::FREE_INTERNATIONAL_NOT_SUPPORTED => __( 'Niet-Belgische bestellingen vallen buiten de ondersteunde Belgische 21%-btw-route. Er is niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ),
			/* translators: The percent sign denotes the literal Belgian 21% VAT rate. */
			self::FREE_MIXED_VAT_NOT_SUPPORTED     => __( 'Gemengde btw-tarieven vallen buiten de ondersteunde Belgische 21%-btw-route. Er is niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ),
			/* translators: The percent sign denotes the literal Belgian 21% VAT rate. */
			self::FREE_VAT_RATE_NOT_SUPPORTED      => __( 'Dit btw-tarief valt buiten de ondersteunde Belgische 21%-btw-route. Er is niets naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ),
			self::RUNTIME_AUTH_REQUIRED             => __( 'De Octopus-verbinding kon niet automatisch worden vernieuwd. Verbind opnieuw; je opgeslagen instellingen blijven bewaard.', 'bros-webshop-connector-for-octopus' ),
			self::RELATION_LOOKUP_FAILED            => __( 'De Octopus-klant kon niet veilig worden opgezocht.', 'bros-webshop-connector-for-octopus' ),
			self::RELATION_AMBIGUOUS                => __( 'Meerdere mogelijke Octopus-relaties werden gevonden; automatische verwerking is gestopt.', 'bros-webshop-connector-for-octopus' ),
			self::RELATION_CREATE_FAILED            => __( 'Octopus heeft het aanmaken van de klant geweigerd.', 'bros-webshop-connector-for-octopus' ),
			self::RELATION_CREATE_UNCERTAIN         => __( 'Het is onzeker of Octopus de klant heeft aangemaakt. Er wordt niet blind opnieuw geschreven.', 'bros-webshop-connector-for-octopus' ),
			self::RELATION_LOOKUP_RETRY             => __( 'De Octopus-relatie kon door een tijdelijke technische fout (netwerk of Octopus-serverfout) niet worden opgezocht. De request zelf is geldig; probeer opnieuw.', 'bros-webshop-connector-for-octopus' ),
			self::RELATION_API_ERROR                => __( 'Octopus gaf een onverwachte API- of parameterfout terug bij het opzoeken van de relatie. Dit is geen authenticatieprobleem.', 'bros-webshop-connector-for-octopus' ),
			self::RELATION_IDENTITY_MISMATCH        => __( 'De gekoppelde Octopus-relatie komt niet meer overeen met de actuele facturatiegegevens van deze WooCommerce-order.', 'bros-webshop-connector-for-octopus' ),
			self::ORDER_MAPPING_UNSUPPORTED         => __( 'De order bevat een btw- of regelcombinatie waarvoor geen bevestigde mapping bestaat.', 'bros-webshop-connector-for-octopus' ),
			self::NL_TAX_POLICY_REQUIRED            => __( 'De Nederlandse btw-route kan niet veilig automatisch worden geboekt. Controleer B2B/B2C, WooCommerce-btw en de Octopus VCMD-instelling.', 'bros-webshop-connector-for-octopus' ),
			self::JOURNAL_RUNTIME_LOCKED            => __( 'Een andere factuurverwerking gebruikt momenteel hetzelfde verkoopdagboek.', 'bros-webshop-connector-for-octopus' ),
			self::JOURNAL_RUNTIME_READ_FAILED       => __( 'Het actuele volgende factuurnummer kon niet veilig uit Octopus worden gelezen.', 'bros-webshop-connector-for-octopus' ),
			self::INVOICE_PRECHECK_UNCERTAIN        => __( 'De controle of het factuurnummer al bestaat gaf geen zekere uitkomst. Er wordt niets aangemaakt.', 'bros-webshop-connector-for-octopus' ),
			self::INVOICE_CREATE_FAILED             => __( 'Octopus heeft de factuurcreatie geweigerd.', 'bros-webshop-connector-for-octopus' ),
			self::INVOICE_CREATE_UNCERTAIN          => __( 'De verbinding viel weg tijdens factuurcreatie. Het is onzeker of Octopus de factuur heeft aangemaakt; er wordt niet blind opnieuw geschreven.', 'bros-webshop-connector-for-octopus' ),
			self::INVOICE_VERIFY_UNCERTAIN          => __( 'Octopus accepteerde de factuurcreatie, maar de verplichte nacontrole kon niet betrouwbaar worden uitgevoerd.', 'bros-webshop-connector-for-octopus' ),
			self::PDF_GENERATE_FAILED               => __( 'De factuur bestaat in Octopus, maar de veilige PDF-generatie mislukte.', 'bros-webshop-connector-for-octopus' ),
			self::PDF_STORE_FAILED                  => __( 'De Octopus-PDF werd ontvangen, maar kon niet lokaal worden opgeslagen.', 'bros-webshop-connector-for-octopus' ),
			self::BOOKTHROUGH_FAILED                => __( 'Octopus heeft het doorboeken van de verkoopfactuur niet bevestigd.', 'bros-webshop-connector-for-octopus' ),
			self::BOOKTHROUGH_UNCERTAIN             => __( 'De doorboek-call werd verwerkt, maar de status van deze specifieke factuur kon niet eenduidig worden bevestigd.', 'bros-webshop-connector-for-octopus' ),
			self::BOOKTHROUGH_RIGHT_MISSING         => __( 'Het Octopus-account heeft geen systeemrecht om verkoopfacturen door te boeken.', 'bros-webshop-connector-for-octopus' ),
			self::INVOICE_AMOUNT_MISMATCH           => __( 'Het teruggelezen Octopus-document wijkt financieel af van het WooCommerce-bedrag en wordt niet doorgeboekt.', 'bros-webshop-connector-for-octopus' ),
			self::BOOKTHROUGH_BATCH_LIMIT           => __( 'De interne veiligheidslimiet voor Octopus-doorboekcalls is vandaag bereikt.', 'bros-webshop-connector-for-octopus' ),
			self::BOOKTHROUGH_BATCH_BLOCKED         => __( 'De gebundelde doorboeking is geblokkeerd omdat een wachtend document niet veilig kan worden doorgeboekt.', 'bros-webshop-connector-for-octopus' ),
			self::BOOKTHROUGH_POINTER_MISMATCH      => __( 'Octopus geeft aan dat dit document al doorgeboekt is, maar de read-only identiteitscontrole kon dat niet volledig bevestigen. Er is geen nieuwe doorboek-call uitgevoerd en niets is lokaal als doorgeboekt gemarkeerd.', 'bros-webshop-connector-for-octopus' ),
			self::DMS_ATTACHMENT_FAILED             => __( 'De verkoopfactuur is doorgeboekt, maar Octopus heeft de PDF niet aan de boeking gekoppeld.', 'bros-webshop-connector-for-octopus' ),
			self::DMS_ATTACHMENT_UNCERTAIN          => __( 'Het is onzeker of Octopus de PDF aan de boeking heeft gekoppeld. De connector voegt niet blind opnieuw dezelfde bijlage toe.', 'bros-webshop-connector-for-octopus' ),
			self::B2C_EMAIL_INVALID                 => __( 'De factuur kan niet per e-mail worden verzonden omdat het facturatie-e-mailadres ongeldig is.', 'bros-webshop-connector-for-octopus' ),
			self::B2C_EMAIL_FAILED                  => __( 'WordPress kon de e-mailopdracht met de officiële Octopus-PDF niet accepteren.', 'bros-webshop-connector-for-octopus' ),
			self::B2C_EMAIL_UNCERTAIN               => __( 'Een eerdere e-mailpoging bleef in een onzekere status. Er wordt niet blind opnieuw verzonden.', 'bros-webshop-connector-for-octopus' ),
			self::DELIVERY_SEQUENCE_BLOCKED         => __( 'Een eerdere B.R.O.S.-factuur wacht nog op verzending; deze factuur wordt niet ingehaald.', 'bros-webshop-connector-for-octopus' ),
			self::B2C_DELIVERY_BLOCKED              => __( 'PDF-factuuraflevering per e-mail is nog niet veilig vrijgegeven voor deze order.', 'bros-webshop-connector-for-octopus' ),
			self::DELIVERY_RETRY_SCHEDULING_FAILED  => __( 'De automatische vervolgcontrole op de blokkerende eerdere factuur kon niet worden ingepland. Controleer de Action Scheduler-wachtrij.', 'bros-webshop-connector-for-octopus' ),
			self::DELIVERY_RETRY_EXHAUSTED          => __( 'De automatische controle op de blokkerende eerdere factuur is gestopt na het maximale aantal wachtrondes. Handel de blokkerende factuur handmatig af.', 'bros-webshop-connector-for-octopus' ),
			self::VAT_VALIDATION_REQUIRED           => __( 'Het btw-nummer kon niet online (VIES) worden bevestigd. De connector gokt geen btw-verlegging en schrijft niets.', 'bros-webshop-connector-for-octopus' ),
			self::VAT_REGIME_ACTION_REQUIRED        => __( 'De WooCommerce-btw op deze EU-B2C-order komt niet overeen met de gekozen EU-particulier-instelling. Bij Belgische regeling hoort de live checkout vóór betaling de Belgische btw-locatie te gebruiken; bij OSS blijft het land van de klant leidend. B.R.O.S. bepaalt de €10.000-drempel niet.', 'bros-webshop-connector-for-octopus' ),
			self::OSS_MAPPING_REQUIRED              => __( 'Historische EU-B2C-landmappingmelding uit een oudere build. Open Boekhoudinstellingen en bevestig de actuele WooCommerce-naar-Octopus-mapping.', 'bros-webshop-connector-for-octopus' ),
			self::REFUND_NOT_CONFIRMED              => __( 'De automatische creditnotaroute is in de huidige runtime niet vrijgegeven. De WooCommerce-refund blijft geregistreerd; er wordt niets blind naar Octopus geschreven.', 'bros-webshop-connector-for-octopus' ),
			self::OAUTH_CONFIG_REQUIRED             => __( 'OAuth kan nog niet starten omdat de lokale Octopus-OAuth-configuratie onvolledig is.', 'bros-webshop-connector-for-octopus' ),
			self::OAUTH_STATE_INVALID               => __( 'De veilige OAuth-controle is ongeldig of verlopen. Start de verbinding opnieuw.', 'bros-webshop-connector-for-octopus' ),
			self::OAUTH_AUTHORIZATION_FAILED        => __( 'De OAuth-toestemming bij Octopus werd niet voltooid.', 'bros-webshop-connector-for-octopus' ),
			self::OAUTH_TOKEN_EXCHANGE_FAILED       => __( 'De OAuth-autorisatiecode kon niet veilig in tokens worden omgezet.', 'bros-webshop-connector-for-octopus' ),
			self::OAUTH_TOKEN_STORAGE_FAILED        => __( 'De OAuth-tokens konden niet versleuteld worden opgeslagen.', 'bros-webshop-connector-for-octopus' ),
			self::PEPPOL_TEST_ENVIRONMENT_REQUIRED  => __( 'Octopus-verzending (Peppol-first) is niet actief totdat de beheerder deze expliciet in de connectorinstellingen vrijgeeft.', 'bros-webshop-connector-for-octopus' ),
			self::PEPPOL_SEND_FAILED                 => __( 'Octopus heeft de factuurverzending niet bevestigd. Er wordt niet blind opnieuw verzonden.', 'bros-webshop-connector-for-octopus' ),
			self::PEPPOL_SEND_UNCERTAIN              => __( 'Het is onzeker of Octopus de verzendopdracht heeft ontvangen. De connector controleert eerst de leveringsstatus en verzendt niet blind opnieuw.', 'bros-webshop-connector-for-octopus' ),
			self::PEPPOL_DELIVERY_FAILED             => __( 'Octopus meldt dat de Peppol-verzending is mislukt. Menselijke controle is nodig voordat opnieuw wordt verzonden.', 'bros-webshop-connector-for-octopus' ),
			self::PEPPOL_DELIVERY_UNCERTAIN          => __( 'De definitieve leveringsstatus kon nog niet worden bevestigd. De connector blijft veilig controleren zonder opnieuw te verzenden.', 'bros-webshop-connector-for-octopus' ),
			self::PEPPOL_FROM_EMAIL_INVALID          => __( 'Voor de Octopus-verzendopdracht ontbreekt een geldig afzender-e-mailadres.', 'bros-webshop-connector-for-octopus' ),
			self::MODULE_BLOCKED                    => __( 'Deze functie is nog niet beschikbaar.', 'bros-webshop-connector-for-octopus' ),
		);
	}
}
