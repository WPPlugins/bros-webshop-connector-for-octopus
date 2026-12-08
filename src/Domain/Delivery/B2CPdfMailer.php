<?php

namespace Bros\OctopusWooFree\Domain\Delivery;

use Bros\OctopusWooFree\Config\Settings;
use Bros\OctopusWooFree\Domain\Documents\PdfStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends the Octopus-generated PDF as a separate invoice e-mail.
 *
 * Important: wp_mail() returning true means WordPress handed the message to its
 * configured mail transport. It is not proof that the recipient ultimately
 * received the message.
 */
final class B2CPdfMailer {
	/** @var Settings */
	private $settings;

	/** @var PdfStorage */
	private $storage;

	public function __construct( Settings $settings, PdfStorage $storage ) {
		$this->settings = $settings;
		$this->storage  = $storage;
	}

	public function send( $order, $attachment_path, $display_filename, $journal_key, $document_nr ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_billing_email' ) ) {
			return array( 'ok' => false, 'message' => __( 'De WooCommerce-order kon niet voor factuurmail worden gelezen.', 'bros-webshop-connector-for-octopus' ) );
		}

		$recipient = sanitize_email( (string) $order->get_billing_email() );
		if ( '' === $recipient || ! is_email( $recipient ) ) {
			return array( 'ok' => false, 'message' => __( 'De klant heeft geen geldig facturatie-e-mailadres.', 'bros-webshop-connector-for-octopus' ) );
		}

		$attachment_path = (string) $attachment_path;
		if ( '' === $attachment_path || ! is_readable( $attachment_path ) ) {
			return array( 'ok' => false, 'message' => __( 'De officiële Octopus-PDF is lokaal niet leesbaar en wordt daarom niet gemaild.', 'bros-webshop-connector-for-octopus' ) );
		}

		$invoice_label = strtoupper( sanitize_text_field( (string) $journal_key ) ) . '/' . absint( $document_nr );
		$display_filename = sanitize_file_name( (string) $display_filename );
		if ( '' === $display_filename ) {
			$display_filename = 'Factuur_' . sanitize_file_name( str_replace( '/', '-', $invoice_label ) ) . '.pdf';
		}
		if ( '.pdf' !== strtolower( substr( $display_filename, -4 ) ) ) {
			$display_filename .= '.pdf';
		}

		/*
		 * De beveiligde opslag gebruikt bewust een willekeurige fysieke bestandsnaam.
		 * Die interne prefix mag nooit als klantnaam van de e-mailbijlage zichtbaar
		 * worden. Lees daarom via PdfStorage (ook voor encrypted fallback), maak een
		 * kortlevende tempkopie in de beveiligde uploadmap van de plugin met de schone B.R.O.S.-bestandsnaam en wis die
		 * direct nadat wp_mail() de bijlage heeft overgenomen.
		 */
		$pdf_binary = $this->storage->read( $attachment_path );
		if ( '' === $pdf_binary ) {
			return array( 'ok' => false, 'message' => __( 'De officiële Octopus-PDF kon niet veilig voor de factuurmail worden gelezen.', 'bros-webshop-connector-for-octopus' ) );
		}

		$temp_dir = $this->storage->create_temporary_directory();
		if ( '' === $temp_dir ) {
			return array( 'ok' => false, 'message' => __( 'De tijdelijke beveiligde factuurmailbijlage kon niet worden voorbereid.', 'bros-webshop-connector-for-octopus' ) );
		}
		$mail_attachment = trailingslashit( $temp_dir ) . $display_filename;
		$written = @file_put_contents( $mail_attachment, $pdf_binary, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Short-lived attachment in the plugin's own protected uploads folder; removed right after wp_mail().
		if ( false === $written || (int) $written !== strlen( $pdf_binary ) ) {
			$this->storage->remove_temporary_directory( $temp_dir );
			return array( 'ok' => false, 'message' => __( 'De tijdelijke factuurmailbijlage kon niet volledig worden geschreven.', 'bros-webshop-connector-for-octopus' ) );
		}
		@chmod( $mail_attachment, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce private attachment permissions; WP_Filesystem cannot guarantee 0600 here.
		$party_name    = $this->settings->document_party_name();
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$subject       = sprintf( __( 'Factuur %1$s - %2$s', 'bros-webshop-connector-for-octopus' ), $invoice_label, $party_name );
		$first_name    = sanitize_text_field( (string) $order->get_billing_first_name() );
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$salutation    = '' !== $first_name ? sprintf( __( 'Beste %s,', 'bros-webshop-connector-for-octopus' ), $first_name ) : __( 'Beste klant,', 'bros-webshop-connector-for-octopus' );
		$body          = '<p>' . esc_html( $salutation ) . '</p>';
		/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
		$body         .= '<p>' . esc_html( sprintf( __( 'In bijlage vind je factuur %1$s voor je bestelling bij %2$s.', 'bros-webshop-connector-for-octopus' ), $invoice_label, $party_name ) ) . '</p>';
		$body         .= '<p>' . esc_html__( 'De bijlage is rechtstreeks gegenereerd vanuit de officiële Octopus-verkoopfactuur en krijgt een gestructureerde bestandsnaam wanneer die optie actief is.', 'bros-webshop-connector-for-octopus' ) . '</p>';
		$body         .= '<p>' . esc_html__( 'Met vriendelijke groet,', 'bros-webshop-connector-for-octopus' ) . '<br>' . esc_html( $party_name ) . '</p>';

		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			'X-BROS-Octopus-Order: ' . absint( $order->get_id() ),
		);

		$reply_to = sanitize_email( (string) get_option( 'admin_email' ) );
		if ( '' !== $reply_to && is_email( $reply_to ) ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		try {
			$sent = wp_mail( $recipient, $subject, $body, $headers, array( $mail_attachment ) );
		} finally {
			$this->storage->remove_temporary_directory( $temp_dir );
		}

		return array(
			'ok'        => (bool) $sent,
			'recipient' => $recipient,
			'filename'  => $display_filename,
			'message'   => $sent
				? __( 'WordPress heeft de e-mailopdracht met de Octopus-PDF geaccepteerd.', 'bros-webshop-connector-for-octopus' )
				: __( 'WordPress kon de e-mailopdracht met de Octopus-PDF niet accepteren.', 'bros-webshop-connector-for-octopus' ),
		);
	}
}
