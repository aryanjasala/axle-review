<?php
/**
 * The launch hub and the launch lookup for one post.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Launches;
use AryanX\Axle\Review\Links;
use Brain\Monkey\Functions;

/**
 * Round 7, issue 293 (B8).
 */
final class LaunchesHubTest extends ReviewTestCase {

	/**
	 * Posts by ID.
	 *
	 * @var array<int, \WP_Post>
	 */
	private array $posts = array();

	protected function setUp(): void {
		parent::setUp();
		$this->posts = array();
		Functions\when( 'get_post' )->alias( fn( $id ) => $this->posts[ (int) $id ] ?? null );
		Functions\when( 'get_the_title' )->alias( static fn( $post ) => (string) $post->post_title );
	}

	private function launch( int $post ): array {
		return array(
			'id'      => 1,
			'members' => array( array( 'post' => $post, 'link' => 7 ) ),
		);
	}

	public function test_a_trashed_post_is_not_shown_as_live(): void {
		$this->posts[9]     = new \WP_Post( array( 'ID' => 9, 'post_title' => 'News', 'post_status' => 'trash' ) );
		$this->wpdb->rows[] = $this->link_row( array( 'id' => 7, 'post_id' => 9 ) );

		$item = ( new Launches( new Links(), $this->approvals() ) )->state( $this->launch( 9 ) )['posts'][0];

		$this->assertSame( 'gone', $item['state'] );
		$this->assertFalse( $item['live'] );
	}

	public function test_a_member_link_that_the_launch_address_no_longer_opens_is_not_offered(): void {
		$this->posts[9] = new \WP_Post( array( 'ID' => 9, 'post_title' => 'News', 'post_status' => 'draft' ) );
		$token          = Links::new_token();
		$row            = $this->link_row( array( 'id' => 7, 'post_id' => 9, 'token_hash' => Links::hash( Launches::member_token( $token, 9 ) ) ) );

		$this->wpdb->rows[] = $row;
		$open               = ( new Launches( new Links(), $this->approvals() ) )->state( $this->launch( 9 ), $token )['posts'][0]['open'];
		$this->assertTrue( $open );

		// "Ask again" gave the link a token of its own.
		$this->wpdb->rows[] = array_merge( $row, array( 'token_hash' => Links::hash( Links::new_token() ) ) );
		$open               = ( new Launches( new Links(), $this->approvals() ) )->state( $this->launch( 9 ), $token )['posts'][0]['open'];
		$this->assertFalse( $open );
	}

	public function test_the_lookup_for_a_post_asks_for_the_launches_that_name_it(): void {
		$this->wpdb->lists[] = array();
		( new Launches( new Links(), $this->approvals() ) )->for_post( 9 );

		$query = (string) $this->wpdb->queries[0];
		$this->assertStringContainsString( 'members LIKE', $query );
		$this->assertStringContainsString( '"post":9,', $query );
	}
}
