<?php

namespace Bros\OctopusWooFree\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Redactor {
	private const REDACTED = '[REDACTED]';

	public static function context( array $context ) {
		$redacted = array();

		foreach ( $context as $key => $value ) {
			$key_string = strtolower( (string) $key );

			if ( self::is_sensitive_key( $key_string ) ) {
				$redacted[ $key ] = self::REDACTED;
				continue;
			}

			$redacted[ $key ] = is_array( $value ) ? self::context( $value ) : self::scalar( $value );
		}

		return $redacted;
	}

	private static function is_sensitive_key( $key ) {
		$needles = array( 'password', 'passwd', 'token', 'secret', 'authorization', 'cookie', 'softwarehouse', 'client_secret' );

		foreach ( $needles as $needle ) {
			if ( false !== strpos( $key, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	private static function scalar( $value ) {
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
			return $value;
		}

		$value = (string) $value;
		return strlen( $value ) > 500 ? substr( $value, 0, 500 ) . '…' : $value;
	}
}
