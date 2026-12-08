<?php

namespace Bros\OctopusWooFree\Persistence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lightweight, cross-request lock for the buffered invoice writer.
 *
 * add_option() gives us an atomic winner for a FIRST acquisition because
 * option_name is unique. The payload contains an expiry so a PHP crash
 * cannot block a journal forever.
 *
 * v1.0.4 round 4: the STALE takeover used to be delete_option() followed
 * by add_option() - two separate round-trips. Two workers reading the same
 * stale row could both pass the staleness check, and the second worker's
 * delete_option()+add_option() would then silently overwrite the FIRST
 * worker's freshly acquired lock (delete_option() removes by NAME, not by
 * value, so it does not know or care that the row already changed).
 * Release had the same shape: get_option() -> compare token -> plain
 * delete_option(), which could delete a lock a different worker had
 * legitimately taken over in the meantime. Both are replaced here with the
 * same compare-and-swap / compare-and-delete pattern already proven and
 * independently reviewed as safe for the delivery-retry lock in
 * PaidOrderProcessor: a single atomic SQL UPDATE/DELETE keyed on the exact
 * value just read, so the database - not PHP timing - decides who wins.
 */
final class JournalLock {
	const PREFIX = 'bros_oct_free_jlock_';
	const TTL    = 600;

	public function acquire( $dossier_id, $bookyear_id, $journal_key ) {
		$name  = $this->option_name( $dossier_id, $bookyear_id, $journal_key );
		$token = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'bros-', true );
		$data  = array(
			'token'   => $token,
			'expires' => time() + self::TTL,
		);

		if ( add_option( $name, $data, '', false ) ) {
			return $token;
		}

		// The row already exists. Only a genuinely EXPIRED lock may ever be
		// taken over, and only through compare_and_swap_option() - never
		// delete_option()-then-add_option(), which lets a second worker
		// running the same stale check overwrite the FIRST worker's freshly
		// acquired lock.
		$current = get_option( $name, array() );
		if ( ! is_array( $current ) || empty( $current['expires'] ) || (int) $current['expires'] >= time() ) {
			return '';
		}

		if ( $this->compare_and_swap_option( $name, $current, $data ) ) {
			return $token;
		}

		return '';
	}

	/**
	 * Ownership-safe release. A plain delete_option() removes a row by NAME
	 * only, so it could still delete a DIFFERENT worker's lock if that
	 * worker's takeover happened between the read below and the delete
	 * (this worker's own TTL expiring while it was still - if slowly -
	 * working). A conditional delete keyed on the exact value just read
	 * closes that race the same way compare_and_swap_option() closes it for
	 * takeover: it only ever removes the row this worker itself still
	 * recognises as its own.
	 */
	public function release( $dossier_id, $bookyear_id, $journal_key, $token ) {
		$name    = $this->option_name( $dossier_id, $bookyear_id, $journal_key );
		$current = get_option( $name, array() );

		if ( ! is_array( $current ) || ! isset( $current['token'] ) || ! hash_equals( (string) $current['token'], (string) $token ) ) {
			return;
		}

		$this->compare_and_delete_option( $name, $current );
	}

	private function option_name( $dossier_id, $bookyear_id, $journal_key ) {
		$fingerprint = absint( $dossier_id ) . '|' . absint( $bookyear_id ) . '|' . strtoupper( sanitize_text_field( (string) $journal_key ) );
		return self::PREFIX . md5( $fingerprint );
	}

	/**
	 * Atomic "replace this option's value only if it still exactly matches
	 * $expected_value" - a real compare-and-swap against wp_options. See
	 * PaidOrderProcessor::compare_and_swap_option() for the full rationale
	 * (WordPress exposes no built-in "replace an EXISTING option only if
	 * unchanged" primitive; this performs the compare and the write as ONE
	 * SQL statement so the database decides who wins). Kept as a local,
	 * private copy rather than a shared utility: this method and the
	 * delivery-retry lock's already-reviewed copy are both small, final,
	 * self-contained, and touching the already-approved
	 * PaidOrderProcessor to extract a shared helper would re-open reviewed
	 * code for no functional benefit this close to release.
	 */
	private function compare_and_swap_option( $name, array $expected_value, $new_value ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! function_exists( 'maybe_serialize' ) ) {
			return false;
		}

		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder, WordPress.DB.PreparedSQL.NotPrepared -- table name interpolation is the documented $wpdb->prepare() usage; all values are passed as %s placeholders.
				maybe_serialize( $new_value ),
				$name,
				maybe_serialize( $expected_value )
			)
		);

		if ( 1 !== (int) $affected ) {
			return false;
		}

		// A raw $wpdb write bypasses the object-cache bookkeeping that
		// update_option()/delete_option() normally do themselves.
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $name, 'options' );
		}

		return true;
	}

	/**
	 * Same compare-and-swap principle applied to deletion: only removes the
	 * row if it still exactly matches $expected_value at the moment of the
	 * DELETE.
	 */
	private function compare_and_delete_option( $name, array $expected_value ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! function_exists( 'maybe_serialize' ) ) {
			return false;
		}

		$affected = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder, WordPress.DB.PreparedSQL.NotPrepared -- table name interpolation is the documented $wpdb->prepare() usage; all values are passed as %s placeholders.
				$name,
				maybe_serialize( $expected_value )
			)
		);

		if ( 1 !== (int) $affected ) {
			return false;
		}

		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $name, 'options' );
		}

		return true;
	}
}
