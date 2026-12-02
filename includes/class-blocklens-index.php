<?php
/**
 * Storage for the block usage index (one custom table).
 *
 * @package BlockLens
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the block usage index.
 *
 * Direct database access is intentional: the index lives in its own table so it
 * scales to large sites without bloating post meta. Results are not cached in the
 * object cache because they change on every scan and are only read on one admin page.
 */
class BlockLens_Index {

	/**
	 * Returns the full table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'blocklens_index';
	}

	/**
	 * Creates or updates the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			post_id bigint(20) unsigned NOT NULL,
			block_name varchar(191) NOT NULL,
			block_count int(10) unsigned NOT NULL DEFAULT 0,
			post_type varchar(20) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY post_id (post_id),
			KEY block_name (block_name)
		) {$charset_collate};";

		dbDelta( $sql );
		update_option( 'blocklens_db_version', BLOCKLENS_DB_VERSION, false );
	}

	/**
	 * Removes every row.
	 */
	public static function truncate() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table, name built from $wpdb->prefix.
		$wpdb->query( "TRUNCATE TABLE {$table}" );
	}

	/**
	 * Deletes all rows of one post.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function delete_post( $post_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
		$wpdb->delete( self::table(), array( 'post_id' => (int) $post_id ), array( '%d' ) );
	}

	/**
	 * Replaces the rows of one post.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type.
	 * @param array  $counts    Map block name => count.
	 */
	public static function replace_post( $post_id, $post_type, array $counts ) {
		global $wpdb;
		self::delete_post( $post_id );

		foreach ( $counts as $name => $count ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
			$wpdb->insert(
				self::table(),
				array(
					'post_id'     => (int) $post_id,
					'block_name'  => substr( (string) $name, 0, 191 ),
					'block_count' => (int) $count,
					'post_type'   => substr( (string) $post_type, 0, 20 ),
				),
				array( '%d', '%s', '%d', '%s' )
			);
		}
	}

	/**
	 * Summary per block: total occurrences and number of posts.
	 *
	 * @return array[] Rows with block_name, occurrences, posts.
	 */
	public static function summary() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table, no user input.
		$rows = $wpdb->get_results( "SELECT block_name, SUM(block_count) AS occurrences, COUNT(DISTINCT post_id) AS posts FROM {$table} GROUP BY block_name ORDER BY occurrences DESC", ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Posts that use one block.
	 *
	 * @param string $block_name Block name.
	 * @param int    $limit      Page size.
	 * @param int    $offset     Offset.
	 * @return array[] Rows with post_id, post_type, block_count.
	 */
	public static function posts_for_block( $block_name, $limit = 50, $offset = 0 ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table; values are prepared.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, post_type, block_count FROM {$table} WHERE block_name = %s ORDER BY block_count DESC, post_id DESC LIMIT %d OFFSET %d", $block_name, $limit, $offset ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Number of posts that use one block.
	 *
	 * @param string $block_name Block name.
	 * @return int
	 */
	public static function count_posts_for_block( $block_name ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table; values are prepared.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$table} WHERE block_name = %s", $block_name ) );
	}

	/**
	 * Drops the table (used on uninstall).
	 */
	public static function drop() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own table.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}
}
