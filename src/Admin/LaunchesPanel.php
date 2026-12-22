<?php
/**
 * The Launches section of Dashboard > Notes > Review links.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Admin;

use AryanX\Axle\Review\Launches;
use AryanX\Axle\Review\Links;
use AryanX\Axle\Review\Service;
use AryanX\Axle\Review\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Make a launch from several drafts, see where each stands, and turn one off.
 */
final class LaunchesPanel implements Service {

	/**
	 * Launches.
	 *
	 * @var Launches
	 */
	private Launches $launches;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Sets up the section.
	 *
	 * @param Launches $launches Launches.
	 * @param Settings $settings Settings.
	 */
	public function __construct( Launches $launches, Settings $settings ) {
		$this->launches = $launches;
		$this->settings = $settings;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'axle_review_links_view_after', array( $this, 'render' ) );
		add_action( 'admin_post_axle_review_create_launch', array( $this, 'handle_create' ) );
		add_action( 'admin_post_axle_review_revoke_launch', array( $this, 'handle_revoke' ) );
	}

	/**
	 * How many recent drafts the Make a launch form lists.
	 *
	 * @return int
	 */
	private static function candidate_limit(): int {
		/**
		 * Filters how many of the most recently edited drafts the Make a launch form lists.
		 *
		 * @param int $limit Default 100, between 10 and 500.
		 */
		return max( 10, min( 500, (int) apply_filters( 'axle_review_launch_draft_limit', 100 ) ) );
	}

	/**
	 * The drafts a launch can hold: the user's own picks among posts they may share.
	 *
	 * @return \WP_Post[]
	 */
	private function candidates(): array {
		$posts = get_posts(
			array(
				'post_type'      => Settings::post_types(),
				'post_status'    => array( 'draft', 'pending', 'future' ),
				'posts_per_page' => self::candidate_limit(),
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);

		return array_values( array_filter( $posts, static fn( $post ) => Settings::can_share( (int) $post->ID ) ) );
	}

	/**
	 * Prints the section.
	 */
	public function render(): void {
		if ( ! current_user_can( Settings::inbox_capability() ) ) {
			return;
		}

		$this->new_launch_notice();
		echo '<section class="axle-card axle-rv-launches" id="axle-rv-launches"><h2 class="axle-card__title">' . esc_html__( 'Launches', 'axle-review' ) . '</h2>';
		echo '<p>' . esc_html__( 'One link for drafts that go out together. The reviewer opens one page, sees every draft and answers on each. While any draft in a launch is unapproved, the publish gate holds back all of them.', 'axle-review' ) . '</p>';

		$rows = array_filter( $this->launches->all( 50 ), fn( $launch ) => $this->may_see( $launch ) );
		if ( $rows ) {
			echo '<div class="axle-scroll"><table class="widefat striped"><thead><tr>';
			foreach ( array( __( 'Launch', 'axle-review' ), __( 'Posts', 'axle-review' ), __( 'Approved', 'axle-review' ), __( 'Expires', 'axle-review' ), __( 'Actions', 'axle-review' ) ) as $head ) {
				echo '<th scope="col">' . esc_html( $head ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $rows as $launch ) {
				$state = $this->launches->state( $launch );
				$open  = Launches::open( $launch );
				echo '<tr><td>' . esc_html( (string) $launch['name'] ) . '</td>';
				echo '<td>' . esc_html( implode( ', ', array_map( static fn( $item ) => '' === $item['title'] ? (string) $item['post'] : $item['title'], $state['posts'] ) ) ) . '</td>';
				echo '<td>' . esc_html( '' !== $launch['revoked_at'] ? __( 'Revoked', 'axle-review' ) : $state['text'] ) . '</td>';
				echo '<td>' . ( $open && '' !== $launch['expires_at'] ? '<time datetime="' . esc_attr( Links::iso( (string) $launch['expires_at'] ) ) . '">' . esc_html( get_date_from_gmt( (string) $launch['expires_at'], get_option( 'date_format' ) ) ) . '</time>' : esc_html__( 'Ended', 'axle-review' ) ) . '</td><td>';
				if ( '' === $launch['revoked_at'] ) {
					printf(
						'<a href="%1$s" class="submitdelete" data-axle-rv-confirm="%3$s" data-axle-rv-confirm-label="%4$s">%2$s</a>',
						esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=axle_review_revoke_launch&launch=' . (int) $launch['id'] ), 'axle_review_revoke_launch_' . (int) $launch['id'] ) ),
						esc_html__( 'Revoke', 'axle-review' ),
						esc_attr__( 'Revoke this launch? Its address and the review link of every draft in it stop working, and a revoked link cannot be turned back on. Make a new launch instead.', 'axle-review' ),
						esc_attr__( 'Revoke launch', 'axle-review' )
					);
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
		}

		$candidates = $this->candidates();
		if ( count( $candidates ) < 2 ) {
			echo '<p>' . esc_html__( 'A launch needs at least two drafts you can share.', 'axle-review' ) . '</p></section>';
			return;
		}

		echo '<h3>' . esc_html__( 'Make a launch', 'axle-review' ) . '</h3>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="axle_review_create_launch">';
		wp_nonce_field( 'axle_review_create_launch' );
		echo '<table class="form-table" role="presentation"><tbody>';
		printf( '<tr><th scope="row"><label for="axle-rv-launch-name">%1$s</label></th><td><input type="text" id="axle-rv-launch-name" name="name" class="regular-text" required></td></tr>', esc_html__( 'Name', 'axle-review' ) );
		echo '<tr><th scope="row">' . esc_html__( 'Drafts', 'axle-review' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Drafts in the launch', 'axle-review' ) . '</legend><div class="axle-rv-drafts">';
		foreach ( $candidates as $post ) {
			printf( '<label><input type="checkbox" name="posts[]" value="%1$d"> %2$s</label>', (int) $post->ID, esc_html( get_the_title( $post ) ) );
		}
		/* translators: %d: how many drafts the list holds at most. */
		$note = sprintf( __( 'The %d drafts edited most recently that you can share.', 'axle-review' ), self::candidate_limit() );
		echo '</div><p class="description">' . esc_html( $note ) . '</p></fieldset></td></tr>';
		echo '<tr><th scope="row"><label for="axle-rv-launch-expires">' . esc_html__( 'Expires after', 'axle-review' ) . '</label></th><td><select id="axle-rv-launch-expires" name="expires">';
		$default = $this->settings->default_expiry();
		foreach ( Settings::expiry_choices() as $seconds => $label ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $seconds, selected( $default, $seconds, false ), esc_html( $label ) );
		}
		echo '</select></td></tr></tbody></table>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Make the launch link', 'axle-review' ) . '</button></p></form></section>';
	}

	/**
	 * Whether the user may see a launch: its maker, or someone who can share every post in it.
	 *
	 * @param array $launch Launch.
	 * @return bool
	 */
	private function may_see( array $launch ): bool {
		if ( get_current_user_id() === (int) $launch['created_by'] ) {
			return true;
		}
		foreach ( $launch['members'] as $member ) {
			if ( ! Settings::can_share( (int) $member['post'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Shows the new launch address once.
	 */
	private function new_launch_notice(): void {
		$key = 'axle_review_new_launch_' . get_current_user_id();
		$new = get_transient( $key );
		if ( ! is_array( $new ) ) {
			return;
		}
		delete_transient( $key );

		if ( ! empty( $new['error'] ) ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( (string) $new['error'] ) );
			return;
		}

		echo '<div class="notice notice-success is-dismissible axle-rv-new-link"><p><strong>' . esc_html__( 'Launch link made. Copy it now: it is not shown again.', 'axle-review' ) . '</strong></p>';
		printf(
			'<p><label for="axle-rv-new-launch-url" class="screen-reader-text">%1$s</label><input type="text" id="axle-rv-new-launch-url" class="large-text code" readonly value="%2$s"> <button type="button" class="button axle-rv-copy" data-target="axle-rv-new-launch-url" data-copied="%4$s">%3$s</button></p></div>',
			esc_html__( 'Launch link', 'axle-review' ),
			esc_attr( (string) $new['url'] ),
			esc_html__( 'Copy', 'axle-review' ),
			esc_attr__( 'Copied', 'axle-review' )
		);
	}

	/**
	 * Makes a launch from the form.
	 */
	public function handle_create(): void {
		check_admin_referer( 'axle_review_create_launch' );
		if ( ! current_user_can( Settings::inbox_capability() ) ) {
			wp_die( esc_html__( 'You cannot do that.', 'axle-review' ), 403 );
		}

		$posts   = isset( $_POST['posts'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['posts'] ) ) : array();
		$created = $this->launches->create(
			array(
				'name'    => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
				'posts'   => $posts,
				'expires' => isset( $_POST['expires'] ) ? absint( $_POST['expires'] ) : $this->settings->default_expiry(),
			)
		);

		set_transient(
			'axle_review_new_launch_' . get_current_user_id(),
			is_wp_error( $created ) ? array( 'error' => $created->get_error_message() ) : array( 'url' => $created['url'] ),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( LinksPage::url() . '#axle-rv-launches' );
		exit;
	}

	/**
	 * Revokes a launch and the link of each of its posts.
	 */
	public function handle_revoke(): void {
		$id = isset( $_GET['launch'] ) ? absint( $_GET['launch'] ) : 0;
		check_admin_referer( 'axle_review_revoke_launch_' . $id );

		$launch = $this->launches->get( $id );
		if ( ! $launch || ! $this->may_see( $launch ) || ! current_user_can( Settings::inbox_capability() ) ) {
			wp_die( esc_html__( 'You cannot do that.', 'axle-review' ), 403 );
		}

		$this->launches->revoke( $id, get_current_user_id() );
		wp_safe_redirect( LinksPage::url() . '#axle-rv-launches' );
		exit;
	}
}
