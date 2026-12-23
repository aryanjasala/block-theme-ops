<?php
/**
 * WP_CLI double for the command tests: keeps what would reach stdout and stops on error() and halt().
 *
 * @package AryanX\Axle\BlockThemeOps
 */

// phpcs:disable

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\Utils\format_items' ) ) {
		function format_items( $format, $items, $fields ) {
			\WP_CLI::$out[] = 'json' === $format ? json_encode( $items ) : $format . ' table';
		}
	}
}

namespace {
	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			public static $out = array();

			public static function line( $text = '' ) {
				self::$out[] = $text;
			}

			public static function log( $text ) {
				self::$out[] = $text;
			}

			public static function success( $text ) {
				self::$out[] = 'Success: ' . $text;
			}

			public static function warning( $text ) {}

			public static function confirm( $text, $assoc_args = array() ) {}

			public static function error( $text ) {
				throw new \RuntimeException( $text );
			}

			public static function halt( $code ) {
				throw new \RuntimeException( 'halt ' . $code );
			}
		}
	}
}
