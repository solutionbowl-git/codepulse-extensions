<?php
/**
 * Just enough WordPress to test the parts that have nothing to do with WordPress.
 *
 * The collector and the redactor are pure: give them a directory, get back the files and the
 * reasons. These stubs let that run under plain PHP, with no WordPress and no network.
 *
 * @package CodePulse
 */

define( 'ABSPATH', __DIR__ . '/fake-wp/' );
define( 'CODEPULSE_VERSION', '0.1.0-test' );
define( 'CODEPULSE_PLUGIN_BASENAME', 'code-pulse/code-pulse.php' );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		protected $code;
		protected $message;
		protected $data;

		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code() {
			return $this->code; }

		public function get_error_message() {
			return $this->message; }

		public function get_error_data() {
			return $this->data; }
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function __( $text, $domain = 'default' ) { // phpcs:ignore
	return $text;
}

function number_format_i18n( $number, $decimals = 0 ) {
	return number_format( (float) $number, (int) $decimals );
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions
}

function untrailingslashit( $string ) {
	return rtrim( (string) $string, '/\\' );
}

require_once __DIR__ . '/../code-pulse/includes/class-codepulse-redactor.php';
require_once __DIR__ . '/../code-pulse/includes/class-codepulse-collector.php';
// The client is loaded for its URL checks; nothing here makes a network call.
require_once __DIR__ . '/../code-pulse/includes/class-codepulse-client.php';

// ------------------------------------------------------------------ test harness

class CP_Tests {
	public static $passed = 0;
	public static $failed = 0;
	public static $current = '';

	public static function test( $name, $fn ) {
		self::$current = $name;
		try {
			$fn();
			self::$passed++;
			echo "  ok   $name\n";
		} catch ( Throwable $e ) {
			self::$failed++;
			echo "  FAIL $name\n       " . $e->getMessage() . "\n";
		}
	}

	public static function assert_true( $value, $message = '' ) {
		if ( true !== (bool) $value ) {
			throw new Exception( $message ? $message : 'expected true, got ' . var_export( $value, true ) );
		}
	}

	public static function assert_false( $value, $message = '' ) {
		if ( false !== (bool) $value ) {
			throw new Exception( $message ? $message : 'expected false, got ' . var_export( $value, true ) );
		}
	}

	public static function assert_same( $expected, $actual, $message = '' ) {
		if ( $expected !== $actual ) {
			throw new Exception(
				( $message ? $message . ': ' : '' ) .
				'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true )
			);
		}
	}

	public static function assert_contains( $needle, $haystack, $message = '' ) {
		if ( false === strpos( $haystack, $needle ) ) {
			throw new Exception( ( $message ? $message . ': ' : '' ) . "expected to find '$needle' in: $haystack" );
		}
	}

	public static function assert_not_contains( $needle, $haystack, $message = '' ) {
		if ( false !== strpos( $haystack, $needle ) ) {
			throw new Exception( ( $message ? $message . ': ' : '' ) . "did not expect to find '$needle' in: $haystack" );
		}
	}
}

/**
 * Build a throwaway project on disk. $tree maps relative paths to contents.
 *
 * @param array $tree Files.
 * @return string Absolute root path.
 */
function cp_fixture( $tree ) {
	$root = sys_get_temp_dir() . '/codepulse-wp-' . bin2hex( random_bytes( 6 ) );
	mkdir( $root, 0700, true );
	foreach ( $tree as $rel => $content ) {
		$abs = $root . '/' . $rel;
		$dir = dirname( $abs );
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0700, true );
		}
		file_put_contents( $abs, $content );
	}
	register_shutdown_function( 'cp_rmtree', $root );
	return $root;
}

function cp_rmtree( $path ) {
	if ( ! file_exists( $path ) ) {
		return;
	}
	if ( is_link( $path ) || is_file( $path ) ) {
		@unlink( $path );
		return;
	}
	foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $entry ) {
		cp_rmtree( $path . '/' . $entry );
	}
	@rmdir( $path );
}

/** Collect one fixture root and return the uploaded paths, sorted. */
function cp_paths( $result ) {
	$paths = array();
	foreach ( $result['files'] as $f ) {
		$paths[] = $f['path'];
	}
	sort( $paths );
	return $paths;
}

/** The reason a given uploaded path was skipped, if it was. */
function cp_reason( $result, $path ) {
	foreach ( $result['skipped'] as $s ) {
		if ( $s['path'] === $path || $s['path'] === $path . '/' ) {
			return $s['reason'];
		}
	}
	return null;
}
