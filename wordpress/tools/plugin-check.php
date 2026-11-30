<?php
/**
 * Run the official Plugin Check against this plugin, without WP-CLI.
 *
 * wordpress.org asks every submitter to confirm the plugin passes Plugin Check. This drives
 * the same Checker that the WP-CLI command uses, so it can be run from an ordinary PHP
 * binary on a throwaway WordPress:
 *
 *     CODEPULSE_WP=/path/to/wordpress php tools/plugin-check.php
 *
 * That WordPress needs `plugin-check` and `codepulse` in wp-content/plugins, both active,
 * and nothing else active that registers WP-CLI commands (Akismet does).
 *
 * Anything reported should be fixed before submitting, with one known exception:
 * WordPressVIPMinimum's PostNotIn_exclude sniff fires on any array that has an 'exclude'
 * key, and this plugin never calls get_posts(). Those two warnings are false positives.
 *
 * @package CodePulse
 */

$codepulse_wp = getenv( 'CODEPULSE_WP' );
$wp_load      = $codepulse_wp ? rtrim( $codepulse_wp, '/' ) . '/wp-load.php' : '';
if ( ! $wp_load || ! is_readable( $wp_load ) ) {
	fwrite( STDERR, "Set CODEPULSE_WP to a WordPress install with plugin-check and codepulse active.\n" );
	exit( 1 );
}

// CLI_Runner reads its arguments from $_SERVER['argv'] and only engages when WP_CLI is
// defined, so both are arranged before WordPress loads.
$_SERVER['argv']           = array( 'wp', 'plugin', 'check', 'codepulse' );
$_SERVER['argc']           = 4;
$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
define( 'WP_CLI', true );

/**
 * Plugin Check's cli.php registers a WP_CLI command the moment WP_CLI is defined. Only the
 * Checker is wanted here, so these stand in for it and do nothing.
 */
class WP_CLI {
	public static function add_command( $name, $callable, $args = array() ) {}
	public static function add_hook( $hook, $callable = null ) {}
	public static function error( $message ) {
		throw new RuntimeException( (string) $message );
	}
	public static function warning( $message ) {}
	public static function log( $message ) {}
	public static function line( $message = '' ) {}
	public static function success( $message ) {}
	public static function colorize( $s ) {
		return $s;
	}
}

require_once $wp_load;

// Some checks build "edit this file" links, which live in the admin includes.
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/misc.php';

$runner = new WordPress\Plugin_Check\Checker\CLI_Runner();
$runner->set_plugin( 'code-pulse/code-pulse.php' );
$runner->set_categories( array( 'general', 'plugin_repo', 'security', 'performance', 'accessibility' ) );

$result = $runner->run();

$rows = array();
foreach ( array(
	'ERROR'   => $result->get_errors(),
	'WARNING' => $result->get_warnings(),
) as $kind => $set ) {
	foreach ( $set as $file => $lines ) {
		foreach ( $lines as $line => $columns ) {
			foreach ( $columns as $column => $items ) {
				foreach ( $items as $item ) {
					$rows[] = sprintf(
						'%-7s %s:%s  [%s] %s',
						$kind,
						$file,
						$line,
						isset( $item['code'] ) ? $item['code'] : '?',
						isset( $item['message'] ) ? html_entity_decode( wp_strip_all_tags( $item['message'] ) ) : ''
					);
				}
			}
		}
	}
}

printf( "errors: %d, warnings: %d\n\n", $result->get_error_count(), $result->get_warning_count() );
echo $rows ? implode( "\n", $rows ) . "\n" : "nothing to report\n";

exit( $result->get_error_count() > 0 ? 1 : 0 );
