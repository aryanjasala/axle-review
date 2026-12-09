<?php
/**
 * Request values that change no data.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review;

defined( 'ABSPATH' ) || exit;

/**
 * Reads query arguments that only choose what a screen shows: the view, the
 * filters and the page of a list, which link's activity to show, which notice
 * to print after the plugin's own redirect, and whether a review link's gate
 * shows the code field. They never change data, so they carry no nonce.
 *
 * Every handler that changes data checks its own nonce first, then the
 * capability, and does not use this.
 */
final class Request {

	/**
	 * A query argument as plain text, unslashed and sanitized.
	 *
	 * @param string $key Argument name.
	 * @return string An empty string when it is missing or not a string.
	 */
	public static function text( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state, see the class comment.
		if ( ! isset( $_GET[ $key ] ) || ! is_string( $_GET[ $key ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state, see the class comment.
		return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
	}

	/**
	 * A query argument as a key: lowercase letters, digits, dashes and underscores.
	 *
	 * @param string $key Argument name.
	 * @return string
	 */
	public static function key( string $key ): string {
		return sanitize_key( self::text( $key ) );
	}

	/**
	 * A query argument as a whole number of zero or more.
	 *
	 * @param string $key Argument name.
	 * @return int 0 when it is missing.
	 */
	public static function int( string $key ): int {
		return absint( self::text( $key ) );
	}

	/**
	 * Whether a query argument is present, with any value.
	 *
	 * @param string $key Argument name.
	 * @return bool
	 */
	public static function has( string $key ): bool {
		return '' !== self::text( $key );
	}
}
