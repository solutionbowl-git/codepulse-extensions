<?php
/**
 * Uninstall: remove every trace, the saved key first.
 *
 * Deleting the key here does not revoke it — revoke it in your Code Pulse portal too.
 *
 * @package CodePulse
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$codepulse_options = array(
	'codepulse_key',
	'codepulse_base_url',
	'codepulse_project',
	'codepulse_scope',
	'codepulse_exclude',
	'codepulse_last_scan',
	'codepulse_activation',
);

foreach ( $codepulse_options as $codepulse_option ) {
	delete_option( $codepulse_option );
	if ( is_multisite() ) {
		delete_site_option( $codepulse_option );
	}
}
