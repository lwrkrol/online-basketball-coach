<?php
/**
 * Removes all tables and options of Online Basketball Coach. Uploaded files stay in uploads/obc-private/.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
require_once __DIR__ . '/includes/Infrastructure/Migrations/Migrator.php';
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
foreach ( \OBC\Infrastructure\Migrations\Migrator::tables() as $t ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}obc_{$t}" ); // phpcs:ignore
}
foreach ( [ 'obc_db_version', 'obc_app_page_id', 'obc_allow_signup', 'obc_anthropic_key', 'obc_anthropic_model' ] as $o ) {
	delete_option( $o );
}
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key = 'obc_current_club'" ); // phpcs:ignore
get_role( 'administrator' )?->remove_cap( 'obc_platform_admin' );
