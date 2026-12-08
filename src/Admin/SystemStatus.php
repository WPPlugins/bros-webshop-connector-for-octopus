<?php

namespace Bros\OctopusWooFree\Admin;

use Bros\OctopusWooFree\Woo\Compatibility;
use Bros\OctopusWooFree\Domain\Documents\PdfStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SystemStatus {
	public static function all() {
		global $wp_version;

		$hpos              = Compatibility::hpos_status();
		$wp_ok             = version_compare( (string) $wp_version, '6.5', '>=' );
		$woo_ok            = Compatibility::is_woocommerce_active();
		$php_ok            = version_compare( PHP_VERSION, '7.4', '>=' );
		$https_ok          = is_ssl();
		$action_scheduler  = self::action_scheduler_available();
		$wp_http_available = function_exists( 'wp_remote_request' );
		$pdf_security      = ( new PdfStorage() )->security_status();
		$pdf_security_ok   = ! empty( $pdf_security['ok'] );

		return array(
			self::check(
				__( 'Pluginversie', 'bros-webshop-connector-for-octopus' ),
				BROS_OCTOPUS_FREE_VERSION,
				'ok',
				__( 'Geschikt', 'bros-webshop-connector-for-octopus' )
			),
			self::check(
				__( 'WordPress', 'bros-webshop-connector-for-octopus' ),
				(string) $wp_version,
				$wp_ok ? 'ok' : 'error',
				$wp_ok ? __( 'Geschikt', 'bros-webshop-connector-for-octopus' ) : __( 'Te oud', 'bros-webshop-connector-for-octopus' ),
				__( 'De geïnstalleerde WordPress-versie is te oud voor deze connector.', 'bros-webshop-connector-for-octopus' ),
				__( 'WordPress 6.5 of nieuwer.', 'bros-webshop-connector-for-octopus' ),
				__( 'Maak eerst een back-up en werk WordPress bij. Voer daarna de systeemcontrole opnieuw uit.', 'bros-webshop-connector-for-octopus' ),
				__( 'Naar WordPress-updates', 'bros-webshop-connector-for-octopus' ),
				admin_url( 'update-core.php' )
			),
			self::check(
				__( 'WooCommerce', 'bros-webshop-connector-for-octopus' ),
				defined( 'WC_VERSION' ) ? WC_VERSION : __( 'Niet actief', 'bros-webshop-connector-for-octopus' ),
				$woo_ok ? 'ok' : 'error',
				$woo_ok ? __( 'Geschikt', 'bros-webshop-connector-for-octopus' ) : __( 'Vereist', 'bros-webshop-connector-for-octopus' ),
				__( 'WooCommerce is niet actief, waardoor bestellingen niet kunnen worden verwerkt.', 'bros-webshop-connector-for-octopus' ),
				__( 'Een actieve WooCommerce-installatie.', 'bros-webshop-connector-for-octopus' ),
				__( 'Installeer of activeer WooCommerce en controleer daarna opnieuw.', 'bros-webshop-connector-for-octopus' ),
				__( 'Naar plugins', 'bros-webshop-connector-for-octopus' ),
				admin_url( 'plugins.php' )
			),
			self::check(
				__( 'PHP', 'bros-webshop-connector-for-octopus' ),
				PHP_VERSION,
				$php_ok ? 'ok' : 'error',
				$php_ok ? __( 'Geschikt', 'bros-webshop-connector-for-octopus' ) : __( 'Te oud', 'bros-webshop-connector-for-octopus' ),
				__( 'De PHP-versie is te oud om de connector betrouwbaar te draaien.', 'bros-webshop-connector-for-octopus' ),
				__( 'PHP 7.4 of nieuwer.', 'bros-webshop-connector-for-octopus' ),
				__( 'Wijzig de PHP-versie via je hostingomgeving en voer daarna de controle opnieuw uit.', 'bros-webshop-connector-for-octopus' )
			),
			self::check(
				__( 'HTTPS', 'bros-webshop-connector-for-octopus' ),
				$https_ok ? __( 'Actief', 'bros-webshop-connector-for-octopus' ) : __( 'Niet actief', 'bros-webshop-connector-for-octopus' ),
				$https_ok ? 'ok' : 'warning',
				$https_ok ? __( 'Veilig', 'bros-webshop-connector-for-octopus' ) : __( 'Vereist voor Octopus', 'bros-webshop-connector-for-octopus' ),
				__( 'De webshop gebruikt niet overal HTTPS.', 'bros-webshop-connector-for-octopus' ),
				__( 'Een beveiligde HTTPS-verbinding.', 'bros-webshop-connector-for-octopus' ),
				__( 'Activeer een geldig SSL-certificaat bij je hostingprovider. Zonder HTTPS kan de Octopus-verbinding niet worden gemaakt.', 'bros-webshop-connector-for-octopus' )
			),
			self::check(
				__( 'HPOS', 'bros-webshop-connector-for-octopus' ),
				self::hpos_label( $hpos ),
				in_array( $hpos, array( 'enabled', 'disabled' ), true ) ? 'ok' : 'warning',
				in_array( $hpos, array( 'enabled', 'disabled' ), true ) ? __( 'Compatibel', 'bros-webshop-connector-for-octopus' ) : __( 'Controleren', 'bros-webshop-connector-for-octopus' ),
				__( 'De HPOS-status kon niet eenduidig worden bepaald.', 'bros-webshop-connector-for-octopus' ),
				__( 'Een herkenbare WooCommerce HPOS-status.', 'bros-webshop-connector-for-octopus' ),
				__( 'Controleer WooCommerce → Instellingen → Geavanceerd → Functies. De connector werkt zowel met HPOS aan als uit.', 'bros-webshop-connector-for-octopus' )
			),
			self::check(
				__( 'Achtergrondtaken', 'bros-webshop-connector-for-octopus' ),
				$action_scheduler ? __( 'Action Scheduler beschikbaar', 'bros-webshop-connector-for-octopus' ) : __( 'Action Scheduler niet gevonden', 'bros-webshop-connector-for-octopus' ),
				$action_scheduler ? 'ok' : 'error',
				$action_scheduler ? __( 'Geschikt', 'bros-webshop-connector-for-octopus' ) : __( 'Vereist', 'bros-webshop-connector-for-octopus' ),
				__( 'WooCommerce-achtergrondtaken zijn niet beschikbaar.', 'bros-webshop-connector-for-octopus' ),
				__( 'Action Scheduler moet beschikbaar zijn.', 'bros-webshop-connector-for-octopus' ),
				__( 'Controleer of WooCommerce volledig actief is en of geen plugin de Action Scheduler blokkeert.', 'bros-webshop-connector-for-octopus' ),
				__( 'Naar WooCommerce-status', 'bros-webshop-connector-for-octopus' ),
				admin_url( 'admin.php?page=wc-status' )
			),
			self::check(
				__( 'Beveiligde PDF-opslag', 'bros-webshop-connector-for-octopus' ),
				$pdf_security_ok ? __( 'Private opslag actief', 'bros-webshop-connector-for-octopus' ) : __( 'Geen veilige private opslag', 'bros-webshop-connector-for-octopus' ),
				$pdf_security_ok ? 'ok' : 'error',
				$pdf_security_ok ? __( 'Veilig', 'bros-webshop-connector-for-octopus' ) : __( 'Vereist', 'bros-webshop-connector-for-octopus' ),
				$pdf_security_ok ? '' : __( 'Factuur-PDF’s mogen niet rechtstreeks in een publiek bereikbare WordPress-map worden opgeslagen.', 'bros-webshop-connector-for-octopus' ),
				__( 'Een schrijfbare WordPress-uploadmap en PHP met OpenSSL of Sodium voor de versleuteling.', 'bros-webshop-connector-for-octopus' ),
				__( 'Controleer of de uploadmap van WordPress schrijfbaar is en vraag je hosting om de PHP-extensie OpenSSL of Sodium te activeren.', 'bros-webshop-connector-for-octopus' )
			),
			self::check(
				__( 'Externe verbindingen', 'bros-webshop-connector-for-octopus' ),
				$wp_http_available ? __( 'WordPress HTTP API beschikbaar', 'bros-webshop-connector-for-octopus' ) : __( 'WordPress HTTP API niet beschikbaar', 'bros-webshop-connector-for-octopus' ),
				$wp_http_available ? 'ok' : 'error',
				$wp_http_available ? __( 'Geschikt', 'bros-webshop-connector-for-octopus' ) : __( 'Vereist', 'bros-webshop-connector-for-octopus' ),
				__( 'WordPress kan geen externe HTTP-aanvragen uitvoeren.', 'bros-webshop-connector-for-octopus' ),
				__( 'De WordPress HTTP API moet beschikbaar zijn om Octopus te bereiken.', 'bros-webshop-connector-for-octopus' ),
				__( 'Controleer Site Health en eventuele firewall- of beveiligingsregels die externe verbindingen blokkeren.', 'bros-webshop-connector-for-octopus' ),
				__( 'Naar Site Health', 'bros-webshop-connector-for-octopus' ),
				admin_url( 'site-health.php' )
			),
		);
	}

	public static function requirements_pass() {
		foreach ( self::all() as $check ) {
			if ( 'error' === $check['status'] ) {
				return false;
			}
		}

		return true;
	}

	private static function check( $label, $value, $status, $result, $problem = '', $required = '', $solution = '', $action_label = '', $action_url = '' ) {
		return array(
			'label'        => $label,
			'value'        => $value,
			'status'       => $status,
			'result'       => $result,
			'problem'      => $problem,
			'required'     => $required,
			'solution'     => $solution,
			'action_label' => $action_label,
			'action_url'   => $action_url,
		);
	}

	private static function action_scheduler_available() {
		return function_exists( 'as_enqueue_async_action' ) || class_exists( 'ActionScheduler' );
	}

	private static function hpos_label( $status ) {
		switch ( $status ) {
			case 'enabled':
				return __( 'Actief - connector is compatibel', 'bros-webshop-connector-for-octopus' );
			case 'disabled':
				return __( 'Niet actief - connector is compatibel', 'bros-webshop-connector-for-octopus' );
			case 'unavailable':
				return __( 'Niet beschikbaar', 'bros-webshop-connector-for-octopus' );
			default:
				return __( 'Status onbekend', 'bros-webshop-connector-for-octopus' );
		}
	}
}
