<?php
/**
 * Scans content for blocks, in batches, and keeps the index up to date.
 *
 * @package BlockLens
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Block scanner.
 */
class BlockLens_Scanner {

	const STATE_OPTION = 'blocklens_scan_state';
	const LOCK         = 'blocklens_batch_lock';

	/**
	 * Per-request cache of scanned post types.
	 *
	 * @var string[]|null
	 */
	private $types_cache = null;

	/**
	 * Per-request cache of scanned statuses.
	 *
	 * @var string[]|null
	 */
	private $statuses_cache = null;

	/**
	 * Registers hooks that keep the index current after the first scan.
	 */
	public function register_hooks() {
		add_action( 'save_post', array( $this, 'on_save_post' ), 20, 2 );
		add_action( 'deleted_post', array( $this, 'on_deleted_post' ) );
	}

	/**
	 * Post types that are scanned.
	 *
	 * @return string[]
	 */
	public function post_types() {
		if ( null !== $this->types_cache ) {
			return $this->types_cache;
		}
		$types = get_post_types( array( 'show_ui' => true ), 'names' );
		$types = array_merge( array_values( $types ), array( 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation' ) );
		$types = array_diff( $types, array( 'attachment' ) );

		/**
		 * Filters the post types BlockLens scans.
		 *
		 * @param string[] $types Post type names.
		 */
		$types = apply_filters( 'blocklens_post_types', array_values( array_unique( $types ) ) );

		$this->types_cache = array_values( array_filter( array_map( 'sanitize_key', (array) $types ) ) );
		return $this->types_cache;
	}

	/**
	 * Post statuses that are scanned.
	 *
	 * @return string[]
	 */
	public function post_statuses() {
		if ( null !== $this->statuses_cache ) {
			return $this->statuses_cache;
		}
		/**
		 * Filters the post statuses BlockLens scans.
		 *
		 * @param string[] $statuses Status names.
		 */
		$statuses = apply_filters( 'blocklens_post_statuses', array( 'publish', 'draft', 'pending', 'private', 'future' ) );

		$this->statuses_cache = array_values( array_filter( array_map( 'sanitize_key', (array) $statuses ) ) );
		return $this->statuses_cache;
	}

	/**
	 * Batch size.
	 *
	 * @return int
	 */
	public function batch_size() {
		/**
		 * Filters how many posts are scanned per request.
		 *
		 * @param int $size Batch size.
		 */
		$size = (int) apply_filters( 'blocklens_batch_size', 100 );
		return max( 10, min( 1000, $size ) );
	}

	/**
	 * Counts blocks in a block list, including inner blocks.
	 *
	 * @param array $blocks Parsed blocks.
	 * @param array $counts Running counts (block name => count).
	 * @return array
	 */
	public static function count_blocks( array $blocks, array $counts = array() ) {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( ! empty( $block['blockName'] ) && is_string( $block['blockName'] ) ) {
				$name            = $block['blockName'];
				$counts[ $name ] = isset( $counts[ $name ] ) ? $counts[ $name ] + 1 : 1;
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$counts = self::count_blocks( $block['innerBlocks'], $counts );
			}
		}
		return $counts;
	}

	/**
	 * Indexes one post.
	 *
	 * @param WP_Post $post Post.
	 */
	public function index_post( $post ) {
		if ( ! $post instanceof WP_Post ) {
			return;
		}
		if ( ! in_array( $post->post_type, $this->post_types(), true ) || ! in_array( $post->post_status, $this->post_statuses(), true ) ) {
			BlockLens_Index::delete_post( $post->ID );
			return;
		}
		if ( false === strpos( (string) $post->post_content, '<!-- wp:' ) ) {
			BlockLens_Index::delete_post( $post->ID );
			return;
		}
		$counts = self::count_blocks( parse_blocks( $post->post_content ) );
		BlockLens_Index::replace_post( $post->ID, $post->post_type, $counts );
	}

	/**
	 * Updates the index when a post is saved (only after a first full scan).
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public function on_save_post( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$state = $this->state();
		if ( ! get_option( 'blocklens_last_scan' ) && empty( $state['running'] ) ) {
			return;
		}
		$this->index_post( $post );
	}

	/**
	 * Removes a deleted post from the index.
	 *
	 * @param int $post_id Post ID.
	 */
	public function on_deleted_post( $post_id ) {
		BlockLens_Index::delete_post( $post_id );
	}

	/**
	 * Starts a new full scan.
	 *
	 * @return array State.
	 */
	public function start() {
		delete_transient( self::LOCK );
		BlockLens_Index::truncate();
		$state = array(
			'last_id' => 0,
			'total'   => $this->count_candidates(),
			'done'    => 0,
			'running' => true,
		);
		update_option( self::STATE_OPTION, $state, false );
		return $state;
	}

	/**
	 * Current scan state.
	 *
	 * @return array
	 */
	public function state() {
		$state = get_option( self::STATE_OPTION );
		if ( ! is_array( $state ) ) {
			$state = array(
				'last_id' => 0,
				'total'   => 0,
				'done'    => 0,
				'running' => false,
			);
		}
		return $state;
	}

	/**
	 * Builds the shared WHERE clause for candidate posts.
	 *
	 * @return string Prepared SQL fragment.
	 */
	private function where_sql() {
		global $wpdb;
		$types    = $this->post_types();
		$statuses = $this->post_statuses();
		if ( empty( $types ) || empty( $statuses ) ) {
			return '1=0';
		}
		$type_ph   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$status_ph = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$like      = '%' . $wpdb->esc_like( '<!-- wp:' ) . '%';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are generated above.
		return $wpdb->prepare( "post_type IN ({$type_ph}) AND post_status IN ({$status_ph}) AND post_content LIKE %s", array_merge( $types, $statuses, array( $like ) ) );
	}

	/**
	 * Counts posts that contain blocks.
	 *
	 * @return int
	 */
	public function count_candidates() {
		global $wpdb;
		$where = $this->where_sql();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is prepared.
		return (int) $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE {$where}" );
	}

	/**
	 * Scans the next batch.
	 *
	 * @return array State after the batch.
	 */
	public function run_batch() {
		global $wpdb;
		$state = $this->state();
		if ( empty( $state['running'] ) ) {
			return $state;
		}
		if ( get_transient( self::LOCK ) ) {
			return $state;
		}
		set_transient( self::LOCK, 1, 60 );

		$where = $this->where_sql();
		$size  = $this->batch_size();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is prepared; ID and limit are prepared.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE {$where} AND ID > %d ORDER BY ID ASC LIMIT %d", (int) $state['last_id'], $size ) );

		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( $post ) {
				$this->index_post( $post );
			}
			$state['last_id'] = (int) $id;
			++$state['done'];
		}

		if ( count( $ids ) < $size ) {
			$state['running'] = false;
			$state['done']    = max( $state['done'], $state['total'] );
			update_option( 'blocklens_last_scan', time(), false );

			/**
			 * Fires after a full scan has finished.
			 *
			 * @param array $state Final scan state.
			 */
			do_action( 'blocklens_after_scan', $state );
		}

		update_option( self::STATE_OPTION, $state, false );
		delete_transient( self::LOCK );
		return $state;
	}
}
