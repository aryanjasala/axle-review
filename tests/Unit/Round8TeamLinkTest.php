<?php
/**
 * Only people who can publish past the gate make links that speak for a team.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Fingerprint;
use AryanX\Axle\Review\Links;
use Brain\Monkey\Functions;

/**
 * Round 8 security review.
 */
final class Round8TeamLinkTest extends ReviewTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_option' )->justReturn( array( 'gate_teams' => array( 'Legal' ) ) );
		Functions\when( 'parse_blocks' )->justReturn( array() );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		// User 1 is an editor, user 2 an author.
		Functions\when( 'user_can' )->alias( static fn( $user ) => 1 === (int) $user );
	}

	/**
	 * The teams still missing when the Legal link a user made was approved.
	 *
	 * @param int $creator Who made the link.
	 * @return string[]
	 */
	private function missing_after( int $creator ): array {
		$post                = new \WP_Post(
			array(
				'ID'         => 42,
				'post_title' => 'Spring',
			)
		);
		$this->wpdb->lists[] = array(
			$this->link_row(
				array(
					'created_by'        => (string) $creator,
					'decision'          => 'approved',
					'decision_snapshot' => wp_json_encode( Fingerprint::of( $post ) ),
				)
			),
		);

		return $this->approvals()->gate_count( $post )['missing'];
	}

	public function test_a_team_is_covered_only_by_a_link_an_editor_made(): void {
		$this->assertSame( array( 'Legal' ), $this->missing_after( 2 ) );
		$this->assertSame( array(), $this->missing_after( 1 ) );
	}

	public function test_an_author_cannot_make_a_link_labelled_with_a_team(): void {
		Functions\when( 'get_post' )->justReturn(
			new \WP_Post(
				array(
					'ID'          => 42,
					'post_type'   => 'post',
					'post_status' => 'draft',
				)
			)
		);
		Functions\when( 'get_post_types' )->justReturn( array( 'post' ) );
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'post_type_exists' )->justReturn( true );
		Functions\when( 'get_all_post_type_supports' )->justReturn( array( 'editor' => array( array( 'notes' => true ) ) ) );

		$result = ( new Links() )->create(
			array(
				'post_id'    => 42,
				'label'      => ' legal ',
				'created_by' => 2,
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_review_team_link', $result->get_error_code() );
	}

	public function test_an_approval_through_an_authors_link_still_counts_towards_the_number(): void {
		Functions\when( 'get_option' )->justReturn( array( 'gate_min_approvals' => 1 ) );
		$post                = new \WP_Post( array( 'ID' => 42 ) );
		$this->wpdb->lists[] = array(
			$this->link_row(
				array(
					'created_by'        => '2',
					'decision'          => 'approved',
					'decision_snapshot' => wp_json_encode( Fingerprint::of( $post ) ),
				)
			),
		);

		$count = $this->approvals()->gate_count( $post );

		$this->assertSame( array( 1, true ), array( $count['counted'], $count['met'] ) );
	}

	public function test_an_author_cannot_ask_again_on_an_editors_team_link(): void {
		$this->wpdb->rows[] = $this->link_row( array( 'decision' => 'changes_requested' ) );

		$result = $this->approvals()->ask_again( 7, 2 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_review_reask_not_yours', $result->get_error_code() );
		$this->assertSame( array(), $this->wpdb->updated );
	}
}
