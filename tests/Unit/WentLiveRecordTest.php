<?php
/**
 * The went-live snapshot is kept for reviewed posts only.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\WentLive;
use Brain\Monkey\Functions;

/**
 * Round 7, issue 293 (B7).
 */
final class WentLiveRecordTest extends ReviewTestCase {

	/**
	 * Meta writes: key.
	 *
	 * @var string[]
	 */
	private array $written = array();

	protected function setUp(): void {
		parent::setUp();
		$this->written = array();
		Functions\when( 'get_post_types' )->justReturn( array( 'post' ) );
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'post_type_exists' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'parse_blocks' )->justReturn( array() );
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key ) {
				$this->written[] = $key;
				return true;
			}
		);
	}

	public function test_a_post_that_never_had_a_link_is_not_snapshotted(): void {
		$this->wpdb->vars[] = null;
		( new WentLive() )->on_status( 'publish', 'draft', new \WP_Post( array( 'ID' => 9, 'post_type' => 'post', 'post_title' => 'News' ) ) );

		$this->assertSame( array(), $this->written );
	}

	public function test_a_post_with_a_link_is_snapshotted(): void {
		$this->wpdb->vars[] = '4';
		( new WentLive() )->on_status( 'publish', 'draft', new \WP_Post( array( 'ID' => 9, 'post_type' => 'post', 'post_title' => 'News' ) ) );

		$this->assertSame( array( WentLive::META_LIVE ), $this->written );
	}
}
