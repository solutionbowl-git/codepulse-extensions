<?php
/**
 * Plugin Name:       Code Pulse
 * Plugin URI:        https://code-pulse.ai
 * Description:       Send this site's theme and plugin source to Code Pulse for analysis. No Git credentials — just a key from your Code Pulse portal.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Code Pulse
 * Author URI:        https://code-pulse.ai
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       codepulse
 * Domain Path:       /languages
 *
 * @package CodePulse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CODEPULSE_VERSION', '1.0.0' );
define( 'CODEPULSE_PLUGIN_FILE', __FILE__ );
define( 'CODEPULSE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CODEPULSE_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

require_once CODEPULSE_PLUGIN_DIR . 'includes/class-codepulse-redactor.php';
require_once CODEPULSE_PLUGIN_DIR . 'includes/class-codepulse-collector.php';
require_once CODEPULSE_PLUGIN_DIR . 'includes/class-codepulse-client.php';
require_once CODEPULSE_PLUGIN_DIR . 'includes/class-codepulse-admin.php';

// Everything this plugin does is an administrator action on an admin screen; there is no
// front-end behaviour and nothing to load for a visitor.
if ( is_admin() ) {
	CodePulse_Admin::init();
}

/**
 * A "Code Pulse" link on the Plugins screen, going straight to the settings.
 *
 * @param array $links Existing action links.
 * @return array
 */
function codepulse_plugin_action_links( $links ) {
	if ( current_user_can( 'manage_options' ) ) {
		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'tools.php?page=codepulse' ) ),
				esc_html__( 'Settings', 'codepulse' )
			)
		);
	}
	return $links;
}
add_filter( 'plugin_action_links_' . CODEPULSE_PLUGIN_BASENAME, 'codepulse_plugin_action_links' );

/**
 * Deactivation: keep the key (the admin may be deactivating temporarily) but drop the cached
 * state. Uninstalling removes everything — see uninstall.php.
 */
function codepulse_deactivate() {
	delete_option( 'codepulse_activation' );
}
register_deactivation_hook( __FILE__, 'codepulse_deactivate' );
