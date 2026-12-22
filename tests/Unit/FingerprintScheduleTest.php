<?php
/**
 * Scheduling an approved draft is not an edit.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Fingerprint;

use Brain\Monkey\Functions;

/**
 * Round 7, issue 290.
 */
final class FingerprintScheduleTest extends ReviewTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'parse_blocks' )->justReturn( $this->paragraphs( array( 'One', 'Two' ) ) );
		Functions\when( 'get_post_meta' )->justReturn( '' );
	}

	private function post( array $fields = array() ): \WP_Post {
		return new \WP_Post( array_merge( array( 'ID' => 42, 'post_title' => 'Spring menu', 'post_excerpt' => 'A short one', 'post_content' => 'x' ), $fields ) );
	}

	public function test_scheduling_an_approved_draft_keeps_the_approval_fresh(): void {
		$draft     = Fingerprint::of( $this->post( array( 'post_status' => 'draft' ) ) );
		$scheduled = Fingerprint::of( $this->post( array( 'post_status' => 'future', 'post_date_gmt' => '2027-01-05 09:00:00' ) ) );

		$this->assertTrue( Fingerprint::same( $draft, $scheduled ) );
		$this->assertSame( array(), Fingerprint::compare( $draft, $scheduled )['meta'] );
	}

	public function test_scheduling_with_another_edit_is_still_an_edit(): void {
		$draft     = Fingerprint::of( $this->post( array( 'post_status' => 'draft', 'post_title' => 'One' ) ) );
		$scheduled = Fingerprint::of( $this->post( array( 'post_status' => 'future', 'post_date_gmt' => '2027-01-05 09:00:00', 'post_title' => 'Two' ) ) );

		$this->assertFalse( Fingerprint::same( $draft, $scheduled ) );
	}

	public function test_moving_a_scheduled_date_is_an_edit(): void {
		$first = Fingerprint::of( $this->post( array( 'post_status' => 'future', 'post_date_gmt' => '2027-01-05 09:00:00' ) ) );
		$moved = Fingerprint::of( $this->post( array( 'post_status' => 'future', 'post_date_gmt' => '2027-01-06 09:00:00' ) ) );

		$this->assertFalse( Fingerprint::same( $first, $moved ) );
	}
}
