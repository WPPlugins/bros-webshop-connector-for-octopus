<?php

namespace Bros\OctopusWooFree\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class InstallationState {
	const OPTION_NAME = 'bros_octopus_free_installation_state';

	public static function defaults() {
		return array(
			'current_step'    => 'welcome',
			'completed_steps' => array(),
			'meta'            => array(),
			'updated_at'      => null,
		);
	}

	public static function seed() {
		if ( false === get_option( self::OPTION_NAME, false ) ) {
			add_option( self::OPTION_NAME, self::defaults(), '', false );
		}
	}

	public function get() {
		$value = get_option( self::OPTION_NAME, self::defaults() );
		$value = is_array( $value ) ? wp_parse_args( $value, self::defaults() ) : self::defaults();

		if ( ! is_array( $value['completed_steps'] ) ) {
			$value['completed_steps'] = array();
		}

		if ( ! is_array( $value['meta'] ) ) {
			$value['meta'] = array();
		}

		return $value;
	}

	public function current_step() {
		$state = $this->get();
		return sanitize_key( $state['current_step'] );
	}

	public function mark_completed( $step ) {
		$state     = $this->get();
		$step      = sanitize_key( $step );
		$completed = is_array( $state['completed_steps'] ) ? $state['completed_steps'] : array();

		if ( ! in_array( $step, $completed, true ) ) {
			$completed[] = $step;
		}

		$state['completed_steps'] = array_values( array_unique( array_map( 'sanitize_key', $completed ) ) );
		$state['updated_at']      = current_time( 'mysql', true );
		update_option( self::OPTION_NAME, $state, false );
	}

	public function set_current_step( $step ) {
		$state                 = $this->get();
		$state['current_step'] = sanitize_key( $step );
		$state['updated_at']   = current_time( 'mysql', true );
		update_option( self::OPTION_NAME, $state, false );
	}

	public function set_meta( $key, $value ) {
		$state = $this->get();
		$key   = sanitize_key( $key );

		$state['meta'][ $key ] = $value;
		$state['updated_at']   = current_time( 'mysql', true );
		update_option( self::OPTION_NAME, $state, false );
	}

	public function reset_for_flow( $flow_version ) {
		$state = self::defaults();
		$state['meta']['flow_version'] = sanitize_text_field( $flow_version );
		$state['updated_at'] = current_time( 'mysql', true );
		update_option( self::OPTION_NAME, $state, false );
	}

	public function progress_percent( array $all_steps ) {
		$state      = $this->get();
		$completed  = array_intersect( $all_steps, (array) $state['completed_steps'] );
		$total      = max( 1, count( $all_steps ) );
		$percentage = (int) floor( ( count( $completed ) / $total ) * 100 );

		return min( 100, max( 0, $percentage ) );
	}
}
