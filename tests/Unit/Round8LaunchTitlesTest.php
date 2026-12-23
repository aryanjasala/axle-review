<?php
/**
 * The launch page keeps to itself the titles of posts it no longer shares.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Launches;
use AryanX\Axle\Review\Links;
use Brain\Monkey\Functions;

/**
 * Round 8 security review.
 */
final class Round8LaunchTitlesTest extends ReviewTestCase {

	/**
	 * The one member post.
	 *
	 * @var \WP_Post
	 */
	private \WP_Post $member;

	protected function setUp(): void {
		parent::setUp();
		$this->member = new \WP_Post(
			array(
				'ID'          => 9,
				'post_title'  => 'News',
				'post_status' => 'draft',
			)
		);
		Functions\when( 'get_post' )->alias( fn() => $this->member );
		Functions\when( 'get_the_title' )->alias( static fn( $post ) => (string) $post->post_title );
		Functions\when( 'get_post_meta' )->justReturn( '' );
	}

	/**
	 * The launch's only item, for a member link with these columns.
	 *
	 * @param array  $link  Link columns.
	 * @param string $token Launch token, empty for the admin screen.
	 * @return array
	 */
	private function item( array $link, string $token = '' ): array {
		$this->wpdb->rows[] = $this->link_row(
			array_merge(
				array(
					'id'      => '7',
					'post_id' => '9',
				),
				$link
			)
		);
		$launch             = array(
			'id'      => 1,
			'members' => array(
				array(
					'post' => 9,
					'link' => 7,
				),
			),
		);

		return ( new Launches( new Links(), $this->approvals() ) )->state( $launch, $token )['posts'][0];
	}

	public function test_a_post_made_private_has_no_title_on_the_launch_page(): void {
		$this->member->post_status = 'private';

		$item = $this->item( array(), Links::new_token() );

		$this->assertSame( array( '', true ), array( $item['title'], $item['hidden'] ) );
	}

	public function test_a_revoked_member_link_hides_the_title(): void {
		$this->assertSame( '', $this->item( array( 'revoked_at' => '2026-12-01 10:00:00' ), Links::new_token() )['title'] );
	}

	public function test_shared_and_published_posts_keep_their_title(): void {
		$this->assertSame( 'News', $this->item( array(), Links::new_token() )['title'] );

		$this->member->post_status = 'publish';
		$this->assertSame( 'News', $this->item( array( 'revoked_at' => '2026-12-01 10:00:00' ), Links::new_token() )['title'] );
	}

	public function test_the_admin_screen_still_names_every_post(): void {
		$this->member->post_status = 'private';

		$this->assertSame( 'News', $this->item( array() )['title'] );
	}
}
