<?php
/**
 * Tests for launches: one link for several drafts.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Gate;
use AryanX\Axle\Review\Launches;
use AryanX\Axle\Review\Links;

/**
 * Covers Launches and the gate message for a launch.
 */
final class LaunchesTest extends ReviewTestCase {

	public function test_each_post_gets_its_own_token_derived_from_the_launch_token(): void {
		$token = Links::new_token();

		$one   = Launches::member_token( $token, 12 );
		$other = Launches::member_token( $token, 13 );

		$this->assertSame( $one, Launches::member_token( $token, 12 ) );
		$this->assertNotSame( $one, $other );
		$this->assertNotSame( $one, Launches::member_token( Links::new_token(), 12 ) );
		$this->assertGreaterThanOrEqual( 40, strlen( $one ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]+$/', $one );
		$this->assertStringNotContainsString( $token, $one );
	}

	public function test_the_launch_address_carries_the_token(): void {
		$this->assertSame( 'https://example.com/?axle_review_launch=abc', Launches::url( 'abc' ) );
	}

	public function test_a_launch_opens_until_it_expires_or_is_revoked(): void {
		$now    = (int) strtotime( '2027-01-10 12:00:00 UTC' );
		$launch = array(
			'revoked_at' => '',
			'expires_at' => '2027-01-11 12:00:00',
		);

		$this->assertTrue( Launches::open( $launch, $now ) );
		$this->assertFalse( Launches::open( $launch, $now + 2 * DAY_IN_SECONDS ) );
		$this->assertFalse( Launches::open( array_merge( $launch, array( 'revoked_at' => '2027-01-10 10:00:00' ) ), $now ) );
	}

	public function test_a_row_reads_into_a_launch_with_its_members(): void {
		$launch = Launches::normalize(
			array(
				'id'         => '4',
				'name'       => 'Spring',
				'token_hash' => 'x',
				'members'    => '[{"post":12,"link":3},{"post":15,"link":4},"junk"]',
				'created_by' => '2',
				'created_at' => '2027-01-10 12:00:00',
			)
		);

		$this->assertSame( 4, $launch['id'] );
		$this->assertSame( array( 12, 15 ), array_column( $launch['members'], 'post' ) );
		$this->assertSame( '', $launch['revoked_at'] );
	}

	public function test_the_gate_says_which_launch_and_how_many_are_approved(): void {
		$message = Gate::launch_message(
			array(
				'launch' => array( 'name' => 'Spring' ),
				'ready'  => 2,
				'total'  => 5,
			),
			new \WP_Post( array( 'ID' => 12 ) )
		);

		$this->assertStringContainsString( 'Spring', $message );
		$this->assertStringContainsString( '2', $message );
		$this->assertStringContainsString( '5', $message );
	}

	public function test_a_launch_needs_two_posts(): void {
		$result = ( new Launches( new Links(), $this->approvals() ) )->create( array( 'name' => 'Solo', 'posts' => array( 12 ) ) );

		$this->assertSame( 'axle_review_launch_posts', $result->get_error_code() );
	}

	public function test_a_deleted_draft_does_not_count_toward_a_launch(): void {
		$posts = array(
			array( 'state' => 'approved' ),
			array( 'state' => 'gone' ),
			array( 'state' => 'waiting' ),
		);

		$this->assertSame( 2, Launches::counted( $posts ) );
		$this->assertSame( 0, Launches::counted( array( array( 'state' => 'gone' ) ) ) );
	}

	public function test_the_gate_message_names_the_way_out(): void {
		$message = Gate::launch_message(
			array(
				'launch' => array( 'name' => 'Spring' ),
				'ready'  => 1,
				'total'  => 2,
			),
			new \WP_Post( array( 'ID' => 12 ) )
		);

		$this->assertStringContainsString( 'revoke the launch', $message );
	}
}
