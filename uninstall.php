<?php
/**
 * Removes all plugin data on uninstall (every site on multisite).
 *
 * @package BlockLens
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Removes the table and options of the current site.
 */
function blocklens_uninstall_site() {
	global $wpdb;
	$table = $wpdb->prefix . 'blocklens_index';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	delete_option( 'blocklens_db_version' );
	delete_option( 'blocklens_scan_state' );
	delete_option( 'blocklens_last_scan' );
	delete_transient( 'blocklens_batch_lock' );
}

if ( is_multisite() ) {
	$blocklens_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $blocklens_sites as $blocklens_site_id ) {
		switch_to_blog( (int) $blocklens_site_id );
		blocklens_uninstall_site();
		restore_current_blog();
	}
} else {
	blocklens_uninstall_site();
}
