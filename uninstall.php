<?php
/**
 * Remove settings and leftover temporary tables. Exports and backups in
 * wp-content/uploads/relay-migrate-data are kept on purpose: they may be the
 * only copy of a database.
 *
 * @package RelayMigrate
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

delete_option( 'relay_migrate_settings' );

foreach ( array( '_rlytmp_', '_rlyold_' ) as $prefix ) {
	$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
	foreach ( $tables as $table ) {
		$wpdb->query( 'DROP TABLE IF EXISTS `' . str_replace( '`', '``', $table ) . '`' ); // phpcs:ignore
	}
}
