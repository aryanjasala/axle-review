<?php
/**
 * A revoked link's approval no longer counts in a launch.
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
final class Round8LaunchRevokedTest extends ReviewTestCase {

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
		Functions\when( 'parse_blocks' )->justReturn( array() );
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

	public function test_a_revoked_approval_of_a_draft_is_waiting_again(): void {
		$item = $this->item(
			array(
				'decision'   => 'approved',
				'revoked_at' => '2026-12-01 10:00:00',
			)
		);

		$this->assertSame( 'waiting', $item['state'] );
	}

	public function test_a_published_post_stays_approved_though_publishing_revoked_its_link(): void {
		$this->member->post_status = 'publish';

		$item = $this->item(
			array(
				'decision'   => 'approved',
				'revoked_at' => '2026-12-01 10:00:00',
			)
		);

		$this->assertSame( 'approved', $item['state'] );
	}
}
