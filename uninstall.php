<?php
/**
 * Removes everything the plugin stored, including the certificate.
 *
 * @package EETSalesRegistration
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
delete_option( 'eetsr_settings' );
delete_option( 'eetsr_certificate' );
delete_option( 'eetsr_db_version' );
delete_option( 'eetsr_last_test' );
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'eetsr_sales' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'eetsr_retry', array(), 'eetsr' );
	as_unschedule_all_actions( 'eetsr_health', array(), 'eetsr' );
}
