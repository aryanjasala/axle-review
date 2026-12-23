<?php
/**
 * Stand-ins for WP-CLI: log, line, success and the list go to standard output,
 * warnings do not, and error() stops the command.
 *
 * @package AryanX\Axle\Review
 */

namespace {
	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			public static function log( $message ) {
				echo $message . "\n";
			}
			public static function line( $message = '' ) {
				echo $message . "\n";
			}
			public static function success( $message ) {
				echo 'Success: ' . $message . "\n";
			}
			public static function warning( $message ) {
			}
			public static function error( $message ) {
				throw new \RuntimeException( $message );
			}
		}
	}
}

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\Utils\format_items' ) ) {
		function format_items( $format, $items, $fields ) {
			echo json_encode( $items ) . "\n";
		}
	}
}
