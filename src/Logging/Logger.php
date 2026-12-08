<?php

namespace Bros\OctopusWooFree\Logging;

use Bros\OctopusWooFree\Support\Redactor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Logger {
	public function info( $message, array $context = array() ) {
		$this->write( 'info', $message, $context );
	}

	public function warning( $message, array $context = array() ) {
		$this->write( 'warning', $message, $context );
	}

	public function error( $message, array $context = array() ) {
		$this->write( 'error', $message, $context );
	}

	private function write( $level, $message, array $context ) {
		global $wpdb;

		$table = $wpdb->prefix . 'bros_octopus_free_log';
		$safe  = Redactor::context( $context );

		$wpdb->insert(
			$table,
			array(
				'level'      => sanitize_key( $level ),
				'message'    => sanitize_text_field( $message ),
				'context'    => wp_json_encode( $safe ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s' )
		);
	}
}
