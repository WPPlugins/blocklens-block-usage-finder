<?php
/**
 * Admin screen (Tools → BlockLens), AJAX scan endpoints and CSV export.
 *
 * @package BlockLens
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin UI.
 */
class BlockLens_Admin {

	const PAGE       = 'blocklens';
	const CAPABILITY = 'manage_options';
	const PER_PAGE   = 50;

	/**
	 * Scanner.
	 *
	 * @var BlockLens_Scanner
	 */
	private $scanner;

	/**
	 * Hook suffix of the admin page.
	 *
	 * @var string
	 */
	private $hook = '';

	/**
	 * Constructor.
	 *
	 * @param BlockLens_Scanner $scanner Scanner.
	 */
	public function __construct( BlockLens_Scanner $scanner ) {
		$this->scanner = $scanner;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'wp_ajax_blocklens_start', array( $this, 'ajax_start' ) );
		add_action( 'wp_ajax_blocklens_batch', array( $this, 'ajax_batch' ) );
		add_action( 'admin_post_blocklens_export', array( $this, 'export_csv' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BLOCKLENS_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Adds the page under Tools.
	 */
	public function menu() {
		$this->hook = (string) add_management_page(
			__( 'BlockLens – Block Usage', 'blocklens-block-usage-finder' ),
			__( 'BlockLens', 'blocklens-block-usage-finder' ),
			self::CAPABILITY,
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * Adds an "Open" link to the plugin row.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url = admin_url( 'tools.php?page=' . self::PAGE );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Open', 'blocklens-block-usage-finder' ) . '</a>' );
		return $links;
	}

	/**
	 * Loads assets on our page only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function assets( $hook ) {
		if ( $hook !== $this->hook ) {
			return;
		}
		wp_enqueue_style( 'blocklens-admin', BLOCKLENS_URL . 'assets/admin.css', array(), BLOCKLENS_VERSION );
		wp_enqueue_script( 'blocklens-admin', BLOCKLENS_URL . 'assets/admin.js', array( 'wp-i18n' ), BLOCKLENS_VERSION, true );
		wp_set_script_translations( 'blocklens-admin', 'blocklens-block-usage-finder' );
		wp_localize_script(
			'blocklens-admin',
			'blocklensData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'blocklens_scan' ),
			)
		);
	}

	/**
	 * Verifies nonce and capability for AJAX calls.
	 */
	private function check_ajax() {
		check_ajax_referer( 'blocklens_scan', 'nonce' );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'blocklens-block-usage-finder' ) ), 403 );
		}
	}

	/**
	 * AJAX: start a full scan.
	 */
	public function ajax_start() {
		$this->check_ajax();
		wp_send_json_success( $this->scanner->start() );
	}

	/**
	 * AJAX: scan the next batch.
	 */
	public function ajax_batch() {
		$this->check_ajax();
		wp_send_json_success( $this->scanner->run_batch() );
	}

	/**
	 * Builds summary rows enriched with registry data, filtered and sorted.
	 *
	 * @param array $args Filters: s, ns, missing, orderby.
	 * @return array[]
	 */
	public function rows( array $args ) {
		$registry = WP_Block_Type_Registry::get_instance();
		$rows     = array();

		foreach ( BlockLens_Index::summary() as $row ) {
			$name      = (string) $row['block_name'];
			$parts     = explode( '/', $name, 2 );
			$namespace = count( $parts ) === 2 ? $parts[0] : '';
			$type      = $registry->get_registered( $name );
			$row       = array(
				'name'        => $name,
				'title'       => ( $type && ! empty( $type->title ) ) ? (string) $type->title : '',
				'namespace'   => $namespace,
				'registered'  => (bool) $type,
				'occurrences' => (int) $row['occurrences'],
				'posts'       => (int) $row['posts'],
			);

			if ( '' !== $args['s'] && false === stripos( $row['name'] . ' ' . $row['title'], $args['s'] ) ) {
				continue;
			}
			if ( '' !== $args['ns'] && $row['namespace'] !== $args['ns'] ) {
				continue;
			}
			if ( $args['missing'] && $row['registered'] ) {
				continue;
			}
			$rows[] = $row;
		}

		$orderby = $args['orderby'];
		usort(
			$rows,
			static function ( $a, $b ) use ( $orderby ) {
				if ( 'name' === $orderby ) {
					return strcmp( $a['name'], $b['name'] );
				}
				if ( 'posts' === $orderby ) {
					return $b['posts'] <=> $a['posts'];
				}
				return $b['occurrences'] <=> $a['occurrences'];
			}
		);

		return $rows;
	}

	/**
	 * Reads list filters from the request.
	 *
	 * @return array
	 */
	private function request_args() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters on an admin screen.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'occurrences';
		$args    = array(
			's'       => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'ns'      => isset( $_GET['ns'] ) ? sanitize_key( wp_unslash( $_GET['ns'] ) ) : '',
			'missing' => ! empty( $_GET['missing'] ),
			'orderby' => in_array( $orderby, array( 'name', 'posts', 'occurrences' ), true ) ? $orderby : 'occurrences',
			'block'   => isset( $_GET['block'] ) ? $this->sanitize_block_name( wp_unslash( $_GET['block'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by sanitize_block_name().
			'paged'   => isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1,
		);
		// phpcs:enable
		return $args;
	}

	/**
	 * Sanitizes a block name (namespace/name, lowercase, digits, dashes).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function sanitize_block_name( $value ) {
		$value = strtolower( (string) $value );
		return preg_match( '#^[a-z][a-z0-9_-]*(/[a-z][a-z0-9_-]*)?$#', $value ) ? $value : '';
	}

	/**
	 * Renders the admin page.
	 */
	public function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$args      = $this->request_args();
		$state     = $this->scanner->state();
		$last_scan = (int) get_option( 'blocklens_last_scan', 0 );
		$base_url  = admin_url( 'tools.php?page=' . self::PAGE );
		?>
		<div class="wrap blocklens">
			<h1><?php esc_html_e( 'BlockLens – Block Usage', 'blocklens-block-usage-finder' ); ?></h1>

			<div class="blocklens-scanbox">
				<p>
					<?php
					if ( $last_scan ) {
						/* translators: %s: date and time of the last scan. */
						echo esc_html( sprintf( __( 'Last full scan: %s. The index updates automatically when content is saved.', 'blocklens-block-usage-finder' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_scan ) ) );
					} else {
						esc_html_e( 'No scan yet. Run a scan to see which blocks your site uses and where.', 'blocklens-block-usage-finder' );
					}
					?>
				</p>
				<button type="button" class="button button-primary" id="blocklens-scan" data-resume="<?php echo ! empty( $state['running'] ) ? '1' : '0'; ?>">
					<?php echo ! empty( $state['running'] ) ? esc_html__( 'Resume scan', 'blocklens-block-usage-finder' ) : esc_html__( 'Scan site', 'blocklens-block-usage-finder' ); ?>
				</button>
				<button type="button" class="button" id="blocklens-cancel" hidden><?php esc_html_e( 'Pause', 'blocklens-block-usage-finder' ); ?></button>
				<div class="blocklens-progress" hidden>
					<progress id="blocklens-progress-bar" max="100" value="0"></progress>
					<span id="blocklens-progress-text" aria-live="polite"></span>
				</div>
			</div>

			<?php
			if ( '' !== $args['block'] ) {
				$this->render_block_detail( $args, $base_url );
			} else {
				$this->render_summary( $args, $base_url );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Renders the summary table.
	 *
	 * @param array  $args     Filters.
	 * @param string $base_url Page URL.
	 */
	private function render_summary( array $args, $base_url ) {
		$all_rows   = $this->rows(
			array(
				's'       => '',
				'ns'      => '',
				'missing' => false,
				'orderby' => 'name',
			)
		);
		$namespaces = array_values( array_unique( wp_list_pluck( $all_rows, 'namespace' ) ) );
		sort( $namespaces );
		$rows        = $this->rows( $args );
		$missing_cnt = count( wp_list_filter( $all_rows, array( 'registered' => false ) ) );
		$export_url  = wp_nonce_url( admin_url( 'admin-post.php?action=blocklens_export' ), 'blocklens_export' );
		$sort_link   = static function ( $key, $label ) use ( $args, $base_url ) {
			$url = add_query_arg(
				array_filter(
					array(
						's'       => $args['s'],
						'ns'      => $args['ns'],
						'missing' => $args['missing'] ? '1' : '',
						'orderby' => $key,
					)
				),
				$base_url
			);
			$cls = $args['orderby'] === $key ? ' class="blocklens-sorted"' : '';
			return '<a href="' . esc_url( $url ) . '"' . $cls . '>' . esc_html( $label ) . '</a>';
		};
		?>
		<p class="blocklens-stats">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: number of different blocks, 2: number of blocks that are not registered. */
					__( '%1$d different blocks in use · %2$d not registered on the server', 'blocklens-block-usage-finder' ),
					count( $all_rows ),
					$missing_cnt
				)
			);
			?>
		</p>

		<form method="get" class="blocklens-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
			<label class="screen-reader-text" for="blocklens-s"><?php esc_html_e( 'Search blocks', 'blocklens-block-usage-finder' ); ?></label>
			<input type="search" id="blocklens-s" name="s" value="<?php echo esc_attr( $args['s'] ); ?>" placeholder="<?php esc_attr_e( 'Search blocks…', 'blocklens-block-usage-finder' ); ?>" />
			<label class="screen-reader-text" for="blocklens-ns"><?php esc_html_e( 'Provider', 'blocklens-block-usage-finder' ); ?></label>
			<select id="blocklens-ns" name="ns">
				<option value=""><?php esc_html_e( 'All providers', 'blocklens-block-usage-finder' ); ?></option>
				<?php foreach ( $namespaces as $ns ) : ?>
					<option value="<?php echo esc_attr( $ns ); ?>" <?php selected( $args['ns'], $ns ); ?>><?php echo esc_html( $ns ); ?></option>
				<?php endforeach; ?>
			</select>
			<label><input type="checkbox" name="missing" value="1" <?php checked( $args['missing'] ); ?> /> <?php esc_html_e( 'Only blocks not registered', 'blocklens-block-usage-finder' ); ?></label>
			<input type="hidden" name="orderby" value="<?php echo esc_attr( $args['orderby'] ); ?>" />
			<?php submit_button( __( 'Filter', 'blocklens-block-usage-finder' ), 'secondary', '', false ); ?>
			<a class="button" href="<?php echo esc_url( $export_url ); ?>"><?php esc_html_e( 'Export CSV', 'blocklens-block-usage-finder' ); ?></a>
		</form>

		<table class="widefat striped blocklens-table">
			<thead>
				<tr>
					<th scope="col"><?php echo $sort_link( 'name', __( 'Block', 'blocklens-block-usage-finder' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in closure. ?></th>
					<th scope="col"><?php esc_html_e( 'Provider', 'blocklens-block-usage-finder' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'blocklens-block-usage-finder' ); ?></th>
					<th scope="col" class="num"><?php echo $sort_link( 'occurrences', __( 'Uses', 'blocklens-block-usage-finder' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in closure. ?></th>
					<th scope="col" class="num"><?php echo $sort_link( 'posts', __( 'Items', 'blocklens-block-usage-finder' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in closure. ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'No blocks found. Run a scan or change the filters.', 'blocklens-block-usage-finder' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td>
							<a href="<?php echo esc_url( add_query_arg( 'block', $row['name'], $base_url ) ); ?>"><strong><?php echo esc_html( '' !== $row['title'] ? $row['title'] : $row['name'] ); ?></strong></a>
							<br /><code><?php echo esc_html( $row['name'] ); ?></code>
						</td>
						<td><?php echo esc_html( 'core' === $row['namespace'] ? __( 'WordPress core', 'blocklens-block-usage-finder' ) : $row['namespace'] ); ?></td>
						<td>
							<?php if ( $row['registered'] ) : ?>
								<span class="blocklens-ok"><?php esc_html_e( 'Registered', 'blocklens-block-usage-finder' ); ?></span>
							<?php else : ?>
								<span class="blocklens-missing" title="<?php esc_attr_e( 'Not registered on the server. Usually the plugin or theme that provides it is inactive or removed. Some blocks are registered only in the editor (JavaScript) and also appear here.', 'blocklens-block-usage-finder' ); ?>"><?php esc_html_e( 'Not registered', 'blocklens-block-usage-finder' ); ?></span>
							<?php endif; ?>
						</td>
						<td class="num"><?php echo esc_html( number_format_i18n( $row['occurrences'] ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $row['posts'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Renders where one block is used.
	 *
	 * @param array  $args     Filters.
	 * @param string $base_url Page URL.
	 */
	private function render_block_detail( array $args, $base_url ) {
		$block  = $args['block'];
		$total  = BlockLens_Index::count_posts_for_block( $block );
		$pages  = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$paged  = min( $args['paged'], $pages );
		$items  = BlockLens_Index::posts_for_block( $block, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );
		$export = wp_nonce_url( add_query_arg( 'block', $block, admin_url( 'admin-post.php?action=blocklens_export' ) ), 'blocklens_export' );
		?>
		<p><a href="<?php echo esc_url( $base_url ); ?>">&larr; <?php esc_html_e( 'All blocks', 'blocklens-block-usage-finder' ); ?></a></p>
		<h2>
			<?php
			/* translators: %s: block name. */
			echo esc_html( sprintf( __( 'Where %s is used', 'blocklens-block-usage-finder' ), $block ) );
			?>
		</h2>
		<p>
			<?php
			/* translators: %d: number of items. */
			echo esc_html( sprintf( _n( '%d item', '%d items', $total, 'blocklens-block-usage-finder' ), $total ) );
			?>
			· <a class="button button-small" href="<?php echo esc_url( $export ); ?>"><?php esc_html_e( 'Export CSV', 'blocklens-block-usage-finder' ); ?></a>
		</p>
		<table class="widefat striped blocklens-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Title', 'blocklens-block-usage-finder' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Type', 'blocklens-block-usage-finder' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'blocklens-block-usage-finder' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Uses', 'blocklens-block-usage-finder' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'blocklens-block-usage-finder' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $items ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'This block was not found in the index.', 'blocklens-block-usage-finder' ); ?></td></tr>
				<?php endif; ?>
				<?php
				foreach ( $items as $item ) :
					$post = get_post( (int) $item['post_id'] );
					if ( ! $post ) {
						continue;
					}
					$type_obj = get_post_type_object( $post->post_type );
					$status   = get_post_status_object( $post->post_status );
					$title    = '' !== $post->post_title ? $post->post_title : __( '(no title)', 'blocklens-block-usage-finder' );
					?>
					<tr>
						<td><?php echo esc_html( $title ); ?> <span class="blocklens-id">#<?php echo esc_html( (string) $post->ID ); ?></span></td>
						<td><?php echo esc_html( $type_obj ? $type_obj->labels->singular_name : $post->post_type ); ?></td>
						<td><?php echo esc_html( $status ? $status->label : $post->post_status ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( (int) $item['block_count'] ) ); ?></td>
						<td>
							<?php
							$edit = current_user_can( 'edit_post', $post->ID ) ? get_edit_post_link( $post->ID ) : '';
							if ( $edit ) {
								echo '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'blocklens-block-usage-finder' ) . '</a>';
							}
							$view = ( $type_obj && $type_obj->public && 'publish' === $post->post_status ) ? get_permalink( $post ) : '';
							if ( $view ) {
								echo ( $edit ? ' · ' : '' ) . '<a href="' . esc_url( $view ) . '">' . esc_html__( 'View', 'blocklens-block-usage-finder' ) . '</a>';
							}
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg(
							array(
								'block' => $block,
								'paged' => '%#%',
							),
							$base_url
						),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			);
			echo '</div></div>';
		}
	}

	/**
	 * Streams a CSV export (summary, or posts for one block).
	 */
	public function export_csv() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'blocklens-block-usage-finder' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'blocklens_export' );

		$block = isset( $_GET['block'] ) ? $this->sanitize_block_name( wp_unslash( $_GET['block'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by sanitize_block_name().
		$file  = '' !== $block ? 'blocklens-' . str_replace( '/', '-', $block ) . '.csv' : 'blocklens-summary.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $file . '"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming to output.

		if ( '' !== $block ) {
			fputcsv( $out, array( 'post_id', 'title', 'post_type', 'status', 'uses', 'edit_url' ) );
			$offset = 0;
			do {
				$items      = BlockLens_Index::posts_for_block( $block, 500, $offset );
				$item_count = count( $items );
				foreach ( $items as $item ) {
					$post = get_post( (int) $item['post_id'] );
					if ( ! $post ) {
						continue;
					}
					fputcsv( $out, array( $post->ID, $this->csv_safe( $post->post_title ), $post->post_type, $post->post_status, (int) $item['block_count'], get_edit_post_link( $post->ID, 'raw' ) ) );
				}
				$offset += 500;
			} while ( 500 === $item_count );
		} else {
			fputcsv( $out, array( 'block', 'title', 'provider', 'registered', 'uses', 'items' ) );
			$rows = $this->rows(
				array(
					's'       => '',
					'ns'      => '',
					'missing' => false,
					'orderby' => 'occurrences',
				)
			);
			foreach ( $rows as $row ) {
				fputcsv( $out, array( $row['name'], $this->csv_safe( $row['title'] ), $row['namespace'], $row['registered'] ? 'yes' : 'no', $row['occurrences'], $row['posts'] ) );
			}
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming to output.
		exit;
	}

	/**
	 * Prevents spreadsheet formula injection in exported text.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private function csv_safe( $value ) {
		$value = (string) $value;
		$first = substr( ltrim( $value, ' ' ), 0, 1 );
		if ( '' !== $first && in_array( $first, array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$value = "'" . $value;
		}
		return $value;
	}
}
