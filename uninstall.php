<?php
/**
 * Runs only when the plugin is DELETED from Plugins (not on deactivate): removes its settings, the saved Shiprocket
 * login token and the queued jobs. Order notes stay, because they are part of each order's history.
 *
 * @package Manojsprinix_Order_Cancel_Sync
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'mnjsx_ocs_settings' );
delete_option( 'mnjsx_ocs_token' );
delete_metadata( 'user', 0, 'mnjsx_ocs_dismiss_notice', '', true ); // "Setup reminder dismissed" flag of every user.

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'mnjsx_ocs_process_order' );
}
wp_unschedule_hook( 'mnjsx_ocs_process_order' );
