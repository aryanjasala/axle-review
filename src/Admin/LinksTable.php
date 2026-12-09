<?php
/**
 * The review links table.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Admin;

use AryanX\Axle\Review\Approvals;
use AryanX\Axle\Review\Events;
use AryanX\Axle\Review\Links;
use AryanX\Axle\Review\Settings;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Every link the user may manage, with bulk revoke.
 */
final class LinksTable extends \WP_List_Table {

	/**
	 * Links.
	 *
	 * @var Links
	 */
	private Links $links;

	/**
	 * Events.
	 *
	 * @var Events
	 */
	private Events $events;

	/**
	 * Filters.
	 *
	 * @var array
	 */
	private array $filters;

	/**
	 * Notes per link.
	 *
	 * @var array<int, int>
	 */
	private array $counts = array();

	/**
	 * Sets up the table.
	 *
	 * @param Links  $links   Links.
	 * @param Events $events  Events.
	 * @param array  $filters post_id, created_by, status, page.
	 */
	public function __construct( Links $links, Events $events, array $filters ) {
		parent::__construct(
			array(
				'singular' => 'link',
				'plural'   => 'links',
				'ajax'     => false,
				'screen'   => 'dashboard_page_axle-review-notes',
			)
		);
		$this->links   = $links;
		$this->events  = $events;
		$this->filters = $filters;
	}

	/**
	 * The columns of the Links list.
	 *
	 * @return array
	 */
	public function get_columns(): array {
		return array(
			'cb'      => '<input type="checkbox">',
			'label'   => __( 'Link', 'axle-review' ),
			'post'    => __( 'Post', 'axle-review' ),
			'creator' => __( 'Created by', 'axle-review' ),
			'access'  => __( 'Access', 'axle-review' ),
			'views'   => __( 'Views', 'axle-review' ),
			'notes'   => __( 'Notes', 'axle-review' ),
			'answer'  => __( 'Answer', 'axle-review' ),
			'expires' => __( 'Expires', 'axle-review' ),
			'status'  => __( 'Status', 'axle-review' ),
		);
	}

	/**
	 * Revoke, for the checked links.
	 *
	 * @return array
	 */
	protected function get_bulk_actions(): array {
		return array( 'revoke' => __( 'Revoke', 'axle-review' ) );
	}

	/**
	 * The filters, next to Bulk actions as on Posts and Comments.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

		echo '<div class="alignleft actions">';
		LinksPage::filter_controls( $this->filters );
		echo '</div>';
	}

	/**
	 * Loads the rows.
	 */
	public function prepare_items(): void {
		$per_page = 20;
		$page     = max( 1, (int) ( $this->filters['page'] ?? 1 ) );
		$found    = $this->links->query(
			array(
				'post_id'    => (int) ( $this->filters['post_id'] ?? 0 ),
				'created_by' => (int) ( $this->filters['created_by'] ?? 0 ),
				'status'     => (string) ( $this->filters['status'] ?? '' ),
				'limit'      => $per_page,
				'offset'     => ( $page - 1 ) * $per_page,
			)
		);

		$this->items  = array_values( array_filter( $found['items'], static fn( $link ) => Settings::can_share( (int) $link['post_id'] ) ) );
		$this->counts = $this->events->note_counts( array_column( $this->items, 'id' ) );

		$this->_column_headers = array( $this->get_columns(), array(), array(), 'label' );
		$this->set_pagination_args(
			array(
				'total_items' => $found['total'],
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Message when there are no links.
	 */
	public function no_items(): void {
		echo esc_html( $this->empty_message() );
	}

	/**
	 * What to say when there are no links.
	 *
	 * @return string
	 */
	public function empty_message(): string {
		return __( 'No review links yet. Links you create for drafts show up here, with who opened them and what each reviewer answered. Create one from the "Share for review" panel in the editor, or with "Share for review" under a draft in the posts list.', 'axle-review' );
	}

	/**
	 * Checkbox.
	 *
	 * @param array $item Link.
	 * @return string
	 */
	protected function column_cb( $item ): string {
		return sprintf(
			'<label class="screen-reader-text" for="axle-rv-link-%1$d">%2$s</label><input type="checkbox" id="axle-rv-link-%1$d" name="links[]" value="%1$d">',
			(int) $item['id'],
			/* translators: %d: link ID. */
			esc_html( sprintf( __( 'Select link %d', 'axle-review' ), (int) $item['id'] ) )
		);
	}

	/**
	 * Label. Row actions come from handle_row_actions(), with core's one
	 * "Show more details" button.
	 *
	 * @param array $item Link.
	 * @return string
	 */
	protected function column_label( $item ): string {
		return '<strong>' . esc_html( $this->label( $item ) ) . '</strong>';
	}

	/**
	 * The label a link shows, or "Link 12" when it has none.
	 *
	 * @param array $item Link.
	 * @return string
	 */
	private function label( array $item ): string {
		return '' === $item['label'] ? sprintf( /* translators: %d: link ID. */ __( 'Link %d', 'axle-review' ), (int) $item['id'] ) : $item['label'];
	}

	/**
	 * Row actions under the label, printed once per row.
	 *
	 * @param array  $item        Link.
	 * @param string $column_name Column.
	 * @param string $primary     Primary column.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		if ( $column_name !== $primary ) {
			return '';
		}

		$label   = $this->label( $item );
		$actions = array(
			'activity' => sprintf( '<a href="%1$s">%2$s</a>', esc_url( LinksPage::url( array( 'activity' => (int) $item['id'] ) ) ), esc_html__( 'Activity', 'axle-review' ) ),
		);
		if ( '' !== $item['decision'] && 'active' === $item['status'] && ( Approvals::CHANGES_REQUESTED === $item['decision'] || '' !== $item['outdated_at'] ) ) {
			$actions['ask'] = sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url(
					wp_nonce_url(
						add_query_arg(
							array(
								'action' => 'axle_review_ask_again',
								'link'   => (int) $item['id'],
							),
							admin_url( 'admin-post.php' )
						),
						'axle_review_ask_again_' . (int) $item['id']
					)
				),
				esc_html__( 'Ask again', 'axle-review' )
			);
		}
		if ( 'revoked' !== $item['status'] ) {
			$actions['revoke'] = sprintf(
				'<a href="%1$s" class="submitdelete" data-axle-rv-confirm="%3$s" data-axle-rv-confirm-label="%4$s">%2$s</a>',
				esc_url(
					wp_nonce_url(
						add_query_arg(
							array(
								'action' => 'axle_review_revoke',
								'link'   => (int) $item['id'],
							),
							admin_url( 'admin-post.php' )
						),
						'axle_review_revoke_' . (int) $item['id']
					)
				),
				esc_html__( 'Revoke', 'axle-review' ),
				/* translators: %s: link label. */
				esc_attr( sprintf( __( 'Revoke "%s"? Anyone who has it can no longer open the draft. This cannot be undone.', 'axle-review' ), $label ) ),
				esc_attr__( 'Revoke link', 'axle-review' )
			);
		}

		return $this->row_actions( $actions );
	}

	/**
	 * The Post column: the post's title, linked to its review links.
	 *
	 * @param array $item Link.
	 * @return string
	 */
	protected function column_post( $item ): string {
		$post = get_post( (int) $item['post_id'] );
		if ( ! $post ) {
			return '';
		}

		return sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( LinksPage::url( array( 'post_id' => (int) $post->ID ) ) ),
			esc_html( '' === get_the_title( $post ) ? __( '(no title)', 'axle-review' ) : get_the_title( $post ) )
		);
	}

	/**
	 * The Created by column: who made the link.
	 *
	 * @param array $item Link.
	 * @return string
	 */
	protected function column_creator( $item ): string {
		$user = get_userdata( (int) $item['created_by'] );
		return esc_html( $user ? $user->display_name : __( 'Deleted user', 'axle-review' ) );
	}

	/**
	 * Locks on the link.
	 *
	 * @param array $item Link.
	 * @return string
	 */
	protected function column_access( $item ): string {
		$parts = array();
		if ( '' !== $item['email'] ) {
			/* translators: %s: email address. */
			$parts[] = sprintf( __( 'Email code to %s', 'axle-review' ), $item['email'] );
		}
		if ( $item['has_password'] ) {
			$parts[] = __( 'Password', 'axle-review' );
		}
		if ( ! $item['allow_notes'] ) {
			$parts[] = __( 'Read only', 'axle-review' );
		}

		return esc_html( $parts ? implode( ', ', $parts ) : __( 'Anyone with the link', 'axle-review' ) );
	}

	/**
	 * Views used of the limit.
	 *
	 * @param array $item Link.
	 * @return string
	 */
	protected function column_views( $item ): string {
		/* translators: 1: views, 2: view limit. */
		return esc_html( $item['max_views'] ? sprintf( __( '%1$d of %2$d', 'axle-review' ), $item['views'], $item['max_views'] ) : (string) $item['views'] );
	}

	/**
	 * Notes left.
	 *
	 * @param array $item Link.
	 * @return string
	 */
	protected function column_notes( $item ): string {
		return (string) ( $this->counts[ (int) $item['id'] ] ?? 0 );
	}

	/**
	 * Expiry.
	 *
	 * @param array $item Link.
	 * @return string
	 */
	protected function column_expires( $item ): string {
		return AxleUi::relative_time( (int) strtotime( (string) $item['expires_at'] . ' UTC' ) );
	}

	/**
	 * What the reviewer answered.
	 *
	 * @param array $item Link.
	 * @return string
	 */
	protected function column_answer( $item ): string {
		if ( '' === $item['decision'] ) {
			return '<span class="axle-muted">' . esc_html__( 'No answer yet', 'axle-review' ) . '</span>';
		}

		$approved = Approvals::APPROVED === $item['decision'];
		$tone     = $approved && '' === $item['outdated_at'] ? 'good' : 'warning';
		$out      = sprintf( '<span class="axle-badge axle-badge--%1$s">%2$s</span>', esc_attr( $tone ), esc_html( Approvals::label( (string) $item['decision'] ) ) );
		if ( '' !== $item['outdated_at'] ) {
			$out .= '<br><span class="axle-muted">' . esc_html( $approved ? __( 'Edited since approval', 'axle-review' ) : __( 'Edited since', 'axle-review' ) ) . '</span>';
		}
		if ( '' !== $item['reviewer_name'] ) {
			$out .= '<br>' . esc_html( (string) $item['reviewer_name'] ) . ', ' . wp_kses( AxleUi::relative_time( (int) strtotime( (string) $item['decided_at'] . ' UTC' ) ), Html::allowed() );
		}

		return $out;
	}

	/**
	 * The Status column: the link's status, and its review-by date while an
	 * answer is due.
	 *
	 * @param array $item Link.
	 * @return string
	 */
	protected function column_status( $item ): string {
		$tones = array(
			'active'  => 'good',
			'used'    => 'neutral',
			'expired' => 'neutral',
			'revoked' => 'neutral',
		);

		$out = sprintf( '<span class="axle-badge axle-badge--%1$s">%2$s</span>', esc_attr( $tones[ $item['status'] ] ?? 'neutral' ), esc_html( LinksPage::status_label( (string) $item['status'] ) ) );

		$by = Links::review_by_label( $item );
		if ( '' !== $by && '' === (string) $item['decision'] && 'revoked' !== $item['status'] ) {
			if ( Links::overdue( $item ) ) {
				$out .= '<br><span class="axle-badge axle-badge--warning">' . esc_html__( 'Overdue', 'axle-review' ) . '</span> ';
				/* translators: %s: a date. */
				$out .= esc_html( sprintf( __( 'review by %s', 'axle-review' ), $by ) );
				if ( '' === (string) $item['last_opened_at'] ) {
					$out .= ', ' . esc_html__( 'never opened', 'axle-review' );
				}
			} else {
				/* translators: %s: a date. */
				$out .= '<br><span class="axle-muted">' . esc_html( sprintf( __( 'Review by %s', 'axle-review' ), $by ) ) . '</span>';
			}
		}

		return $out;
	}
}
