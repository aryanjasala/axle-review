<?php
/**
 * The launches table.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Admin;

use AryanX\Axle\Review\Launches;
use AryanX\Axle\Review\Links;
use AryanX\Axle\Review\Request;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The launches the user may see, a page at a time. It shares its screen with
 * the links table, so it pages with its own query variable and only the rows
 * on the page have their state worked out.
 */
final class LaunchesTable extends \WP_List_Table {

	public const PAGE_VAR = 'launch_paged';

	/**
	 * Launches.
	 *
	 * @var Launches
	 */
	private Launches $launches;

	/**
	 * Every launch the user may see, newest first.
	 *
	 * @var array[]
	 */
	private array $rows;

	/**
	 * The state of each launch on the page, by launch ID.
	 *
	 * @var array<int, array>
	 */
	private array $states = array();

	/**
	 * Sets up the table.
	 *
	 * @param Launches $launches Launches.
	 * @param array[]  $rows     Launches the user may see.
	 */
	public function __construct( Launches $launches, array $rows ) {
		parent::__construct(
			array(
				'singular' => 'launch',
				'plural'   => 'launches',
				'ajax'     => false,
				'screen'   => 'dashboard_page_axle-review-launches',
			)
		);
		$this->launches = $launches;
		$this->rows     = $rows;
	}

	/**
	 * How many launches one page shows.
	 *
	 * @return int
	 */
	public static function per_page(): int {
		/**
		 * Filters how many launches one page of the launches table shows.
		 *
		 * @param int $per_page Default 20, between 1 and 200.
		 */
		return max( 1, min( 200, (int) apply_filters( 'axle_review_launches_per_page', 20 ) ) );
	}

	/**
	 * The columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'name'     => __( 'Launch', 'axle-review' ),
			'posts'    => __( 'Posts', 'axle-review' ),
			'approved' => __( 'Approved', 'axle-review' ),
			'expires'  => __( 'Expires', 'axle-review' ),
			'actions'  => __( 'Actions', 'axle-review' ),
		);
	}

	/**
	 * Takes the rows of the current page.
	 */
	public function prepare_items(): void {
		$per_page = self::per_page();
		$pages    = max( 1, (int) ceil( count( $this->rows ) / $per_page ) );
		$page     = max( 1, min( $pages, Request::int( self::PAGE_VAR ) ) );

		$this->_column_headers = array( $this->get_columns(), array(), array(), 'name' );
		$this->items           = array_slice( $this->rows, ( $page - 1 ) * $per_page, $per_page );
		$this->set_pagination_args(
			array(
				'total_items' => count( $this->rows ),
				'per_page'    => $per_page,
				'total_pages' => $pages,
			)
		);
	}

	/**
	 * Page links under the table, on the launches' own query variable.
	 *
	 * @param string $which top or bottom.
	 */
	protected function display_tablenav( $which ): void {
		$pages = (int) $this->get_pagination_arg( 'total_pages' );
		if ( 'bottom' !== $which || $pages < 2 ) {
			return;
		}

		$links = paginate_links(
			array(
				'base'         => add_query_arg( self::PAGE_VAR, '%#%', LinksPage::url() ),
				'format'       => '',
				'current'      => max( 1, min( $pages, Request::int( self::PAGE_VAR ) ) ),
				'total'        => $pages,
				'add_fragment' => '#axle-rv-launches',
			)
		);
		echo '<div class="tablenav bottom"><div class="tablenav-pages">' . wp_kses_post( (string) $links ) . '</div></div>';
	}

	/**
	 * The state of one launch, worked out once.
	 *
	 * @param array $launch Launch.
	 * @return array
	 */
	private function state( array $launch ): array {
		$id = (int) $launch['id'];
		if ( ! isset( $this->states[ $id ] ) ) {
			$this->states[ $id ] = $this->launches->state( $launch );
		}

		return $this->states[ $id ];
	}

	/**
	 * One cell.
	 *
	 * @param array  $item        Launch.
	 * @param string $column_name Column.
	 */
	protected function column_default( $item, $column_name ): void {
		if ( 'name' === $column_name ) {
			echo esc_html( (string) $item['name'] );
		} elseif ( 'posts' === $column_name ) {
			echo esc_html( implode( ', ', array_map( static fn( $post ) => '' === $post['title'] ? (string) $post['post'] : $post['title'], $this->state( $item )['posts'] ) ) );
		} elseif ( 'approved' === $column_name ) {
			echo esc_html( '' !== $item['revoked_at'] ? __( 'Revoked', 'axle-review' ) : $this->state( $item )['text'] );
		} elseif ( 'expires' === $column_name ) {
			if ( Launches::open( $item ) && '' !== $item['expires_at'] ) {
				echo '<time datetime="' . esc_attr( Links::iso( (string) $item['expires_at'] ) ) . '">' . esc_html( get_date_from_gmt( (string) $item['expires_at'], get_option( 'date_format' ) ) ) . '</time>';
			} else {
				echo esc_html__( 'Ended', 'axle-review' );
			}
		} elseif ( 'actions' === $column_name && '' === $item['revoked_at'] ) {
			printf(
				'<a href="%1$s" class="submitdelete" data-axle-rv-confirm="%3$s" data-axle-rv-confirm-label="%4$s">%2$s</a>',
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=axle_review_revoke_launch&launch=' . (int) $item['id'] ), 'axle_review_revoke_launch_' . (int) $item['id'] ) ),
				esc_html__( 'Revoke', 'axle-review' ),
				esc_attr__( 'Revoke this launch? Its address and the review link of every draft in it stop working, and a revoked link cannot be turned back on. Make a new launch instead.', 'axle-review' ),
				esc_attr__( 'Revoke launch', 'axle-review' )
			);
		}
	}
}
