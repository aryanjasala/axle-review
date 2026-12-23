<?php
/**
 * Launch screens read the outdated mark; only the gate fingerprints the post.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Fingerprint;
use AryanX\Axle\Review\Launches;
use AryanX\Axle\Review\Links;
use Brain\Monkey\Functions;

/**
 * Round 8, issue 293 (B8).
 */
final class Round8LaunchViewCostTest extends ReviewTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_post' )->justReturn(
			new \WP_Post(
				array(
					'ID'          => 9,
					'post_title'  => 'News',
					'post_status' => 'draft',
				)
			)
		);
		Functions\when( 'get_the_title' )->justReturn( 'News' );
		Functions\when( 'get_post_meta' )->justReturn( '' );
	}

	/**
	 * The launch's only item, for an approval of an older text that no save has marked.
	 *
	 * @param bool $fresh Whether the gate is asking.
	 * @return array
	 */
	private function item( bool $fresh ): array {
		$this->wpdb->rows[] = $this->link_row(
			array(
				'id'                => '7',
				'post_id'           => '9',
				'decision'          => 'approved',
				'decision_snapshot' => wp_json_encode( array( 'hash' => 'older' ) ),
				'outdated_at'       => null,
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

		return ( new Launches( new Links(), $this->approvals() ) )->state( $launch, '', $fresh )['posts'][0];
	}

	public function test_a_screen_does_not_fingerprint_the_post(): void {
		Functions\expect( 'parse_blocks' )->never();

		$this->assertSame( 'approved', $this->item( false )['state'] );
	}

	public function test_the_gate_compares_the_post_as_it_is_now(): void {
		Functions\when( 'parse_blocks' )->justReturn( array() );

		$this->assertSame( 'edited', $this->item( true )['state'] );
	}

	public function test_the_gate_judges_the_text_the_save_brings(): void {
		Functions\when( 'parse_blocks' )->justReturn( array() );
		$stored              = get_post( 9 );
		$edited              = clone $stored;
		$edited->post_title  = 'Not what was approved';
		$row                 = $this->link_row(
			array(
				'id'                => '7',
				'post_id'           => '9',
				'decision'          => 'approved',
				'decision_snapshot' => wp_json_encode( Fingerprint::of( $stored ) ),
			)
		);
		$this->wpdb->rows    = array( $row, $row );
		$launch              = array(
			'id'      => 1,
			'members' => array(
				array(
					'post' => 9,
					'link' => 7,
				),
			),
		);
		$launches            = new Launches( new Links(), $this->approvals() );

		$this->assertTrue( $launches->state( $launch, '', true, $stored )['approved'] );
		$this->assertFalse( $launches->state( $launch, '', true, $edited )['approved'] );
	}
}
