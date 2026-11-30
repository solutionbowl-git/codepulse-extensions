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

// Per-user transients: the admin notice queue and the Preview file list. Both expire on
// their own, but an uninstall should not wait for that.
$codepulse_users = get_users(
	array(
		'fields' => 'ID',
		'number' => 0,
	)
);
foreach ( $codepulse_users as $codepulse_user_id ) {
	delete_transient( 'codepulse_notice_' . $codepulse_user_id );
	delete_transient( 'codepulse_preview_' . $codepulse_user_id );
}
