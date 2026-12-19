<?php
/**
 * The Notes inbox table.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Admin;

use AryanX\Axle\Review\Anchor;
use AryanX\Axle\Review\Approvals;
use AryanX\Axle\Review\Notes;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * One row per note, with reply, resolve and reopen.
 */
final class NotesTable extends \WP_List_Table {

	/**
	 * Notes.
	 *
	 * @var Notes
	 */
	private Notes $notes;

	/**
	 * Filters from the request.
	 *
	 * @var array
	 */
	private array $filters;

	/**
	 * Block paths per post, so each post is parsed once.
	 *
	 * @var array<int, array>
	 */
	private array $blocks = array();

	/**
	 * Sets up the table.
	 *
	 * @param Notes $notes   Notes.
	 * @param array $filters Filters (see Notes::query()) plus view.
	 */
	public function __construct( Notes $notes, array $filters ) {
		parent::__construct(
			array(
				'singular' => 'note',
				'plural'   => 'notes',
				'ajax'     => false,
				'screen'   => 'dashboard_page_axle-review-notes',
			)
		);
		$this->notes   = $notes;
		$this->filters = $filters;
	}

	/**
	 * The columns of the Notes list.
	 *
	 * @return array
	 */
	public function get_columns(): array {
		return array(
			'cb'      => '<input type="checkbox">',
			'note'    => __( 'Note', 'axle-review' ),
			'author'  => __( 'Author', 'axle-review' ),
			'post'    => __( 'Post', 'axle-review' ),
			'block'   => __( 'Block', 'axle-review' ),
			'age'     => __( 'Age', 'axle-review' ),
			'replies' => __( 'Replies', 'axle-review' ),
			'status'  => __( 'Status', 'axle-review' ),
		);
	}

	/**
	 * Resolve and Reopen, for the checked notes.
	 *
	 * @return array
	 */
	protected function get_bulk_actions(): array {
		return array(
			'resolve' => __( 'Resolve', 'axle-review' ),
			'reopen'  => __( 'Reopen', 'axle-review' ),
		);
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
		Inbox::filter_controls( $this->filters );
		echo '</div>';
	}

	/**
	 * Loads the rows.
	 */
	public function prepare_items(): void {
		$per_page = Inbox::per_page();
		$args     = $this->filters;
		$found    = $this->notes->query( array_merge( $args, array( 'per_page' => $per_page ) ) );

		$this->items = array_values(
			array_filter(
				$found['items'],
				static fn( $note ) => current_user_can( 'edit_post', (int) $note->comment_post_ID )
			)
		);

		$this->_column_headers = array( $this->get_columns(), array(), array(), 'note' );
		$this->set_pagination_args(
			array(
				'total_items' => $found['total'],
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Message when there are no notes.
	 */
	public function no_items(): void {
		echo esc_html( $this->empty_message() );
	}

	/**
	 * What to say when there are no notes in this view.
	 *
	 * @return string
	 */
	public function empty_message(): string {
		if ( 'unresolved' === ( $this->filters['view'] ?? '' ) ) {
			return __( 'No open notes. Notes from your team and from reviewers show up here as they come in. Everything is resolved for now.', 'axle-review' );
		}

		return __( 'No notes match these filters. Notes from your team and from reviewers show up here.', 'axle-review' );
	}

	/**
	 * Checkbox column.
	 *
	 * @param \WP_Comment $item Note.
	 * @return string
	 */
	protected function column_cb( $item ): string {
		return sprintf(
			'<label class="screen-reader-text" for="axle-rv-note-%1$d">%2$s</label><input type="checkbox" id="axle-rv-note-%1$d" name="notes[]" value="%1$d">',
			(int) $item->comment_ID,
			/* translators: %d: note ID. */
			esc_html( sprintf( __( 'Select note %d', 'axle-review' ), (int) $item->comment_ID ) )
		);
	}

	/**
	 * The note text, row actions and the inline reply.
	 *
	 * @param \WP_Comment $item Note.
	 * @return string
	 */
	protected function column_note( $item ): string {
		$id      = (int) $item->comment_ID;
		$text    = wp_trim_words( html_entity_decode( wp_strip_all_tags( (string) $item->comment_content ), ENT_QUOTES, 'UTF-8' ), 40 );
		$resolve = '1' !== (string) $item->comment_approved && 0 === (int) $item->comment_parent;
		$reopen  = '1' === (string) $item->comment_approved && 0 === (int) $item->comment_parent;
		// Keys become class names, so none is one of core's.
		$actions = array(
			'open_in_editor' => sprintf( '<a href="%1$s">%2$s</a>', esc_url( Inbox::editor_url( $item ) ), esc_html__( 'Open in editor', 'axle-review' ) ),
		);
		if ( $resolve ) {
			$actions['resolve'] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( Inbox::action_url( 'resolve', $id ) ), esc_html__( 'Resolve', 'axle-review' ) );
		}
		if ( $reopen ) {
			$actions['reopen'] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( Inbox::action_url( 'reopen', $id ) ), esc_html__( 'Reopen', 'axle-review' ) );
		}

		$thread = (int) $item->comment_parent ? (int) $item->comment_parent : $id;
		$reply  = sprintf(
			'<details class="axle-rv-reply"><summary>%1$s</summary><label for="axle-rv-reply-text-%2$d" class="screen-reader-text">%3$s</label><textarea id="axle-rv-reply-text-%2$d" name="text" rows="3" form="axle-rv-reply-form-%2$d" required></textarea><button type="submit" class="button button-small" form="axle-rv-reply-form-%2$d">%4$s</button></details>',
			esc_html__( 'Reply', 'axle-review' ),
			$thread,
			esc_html__( 'Your reply', 'axle-review' ),
			esc_html__( 'Send reply', 'axle-review' )
		);
		Inbox::queue_reply_form( $thread );

		$badge = '';
		if ( Notes::is_decision( $item ) ) {
			$approved = Approvals::APPROVED === (string) get_comment_meta( $id, '_axr_decision', true );
			$badge    = sprintf( '<span class="axle-badge axle-badge--%1$s">%2$s</span> ', esc_attr( $approved ? 'good' : 'warning' ), esc_html( Approvals::label( $approved ? Approvals::APPROVED : Approvals::CHANGES_REQUESTED ) ) );
		}

		return '<p class="axle-rv-note-text">' . $badge . esc_html( $text ) . '</p>' . $this->row_actions( $actions ) . $reply;
	}

	/**
	 * The note column prints its row actions itself, so the inline reply can
	 * follow them; core's own toggle would be a second one.
	 *
	 * @param \WP_Comment $item        Note.
	 * @param string      $column_name Column.
	 * @param string      $primary     Primary column.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		return '';
	}

	/**
	 * Author: user name, or "Guest: name".
	 *
	 * @param \WP_Comment $item Note.
	 * @return string
	 */
	protected function column_author( $item ): string {
		if ( Notes::is_guest( $item ) ) {
			/* translators: %s: reviewer name. */
			return esc_html( sprintf( __( 'Guest: %s', 'axle-review' ), $item->comment_author ) );
		}

		return esc_html( (string) $item->comment_author );
	}

	/**
	 * Post title with the editor link.
	 *
	 * @param \WP_Comment $item Note.
	 * @return string
	 */
	protected function column_post( $item ): string {
		$post = get_post( (int) $item->comment_post_ID );
		if ( ! $post ) {
			return '';
		}

		$title  = get_the_title( $post );
		$title  = '' === $title ? __( '(no title)', 'axle-review' ) : $title;
		$type   = get_post_type_object( $post->post_type );
		$status = get_post_status_object( $post->post_status );

		return sprintf(
			'<a href="%1$s">%2$s</a><br><span class="axle-muted">%3$s, %4$s</span>',
			esc_url( Inbox::editor_url( $item ) ),
			esc_html( $title ),
			esc_html( $type ? (string) $type->labels->singular_name : $post->post_type ),
			esc_html( $status ? (string) $status->label : $post->post_status )
		);
	}

	/**
	 * Block type the note is on.
	 *
	 * @param \WP_Comment $item Note.
	 * @return string
	 */
	protected function column_block( $item ): string {
		$post_id = (int) $item->comment_post_ID;
		if ( ! isset( $this->blocks[ $post_id ] ) ) {
			$post                     = get_post( $post_id );
			$this->blocks[ $post_id ] = $post ? parse_blocks( (string) $post->post_content ) : array();
		}

		$thread = (int) $item->comment_parent ? (int) $item->comment_parent : (int) $item->comment_ID;
		$path   = Anchor::find_note( $this->blocks[ $post_id ], $thread );
		if ( null === $path ) {
			return '<span class="axle-muted">' . esc_html__( 'Not on a block', 'axle-review' ) . '</span>';
		}

		$block = Anchor::at( $this->blocks[ $post_id ], $path );
		$name  = $block ? (string) $block['blockName'] : '';
		$type  = \WP_Block_Type_Registry::get_instance()->get_registered( $name );

		return esc_html( $type && $type->title ? $type->title : $name );
	}

	/**
	 * How long ago.
	 *
	 * @param \WP_Comment $item Note.
	 * @return string
	 */
	protected function column_age( $item ): string {
		return AxleUi::relative_time( (int) strtotime( (string) $item->comment_date_gmt . ' UTC' ) );
	}

	/**
	 * Reply count.
	 *
	 * @param \WP_Comment $item Note.
	 * @return string
	 */
	protected function column_replies( $item ): string {
		return (int) $item->comment_parent ? '' : (string) $this->notes->reply_count( (int) $item->comment_ID );
	}

	/**
	 * The Status column: Open or Resolved.
	 *
	 * @param \WP_Comment $item Note.
	 * @return string
	 */
	protected function column_status( $item ): string {
		$resolved = '1' === (string) $item->comment_approved;
		return sprintf(
			'<span class="axle-badge axle-badge--%1$s">%2$s</span>',
			$resolved ? 'good' : 'warning',
			$resolved ? esc_html__( 'Resolved', 'axle-review' ) : esc_html__( 'Open', 'axle-review' )
		);
	}
}
