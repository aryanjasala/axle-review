<?php
/**
 * One person with two review links counts once towards the required approvals.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Fingerprint;
use AryanX\Axle\Review\Gate;
use Brain\Monkey\Functions;

/**
 * Round 8, issue 295.
 */
final class Round8SamePersonTest extends ReviewTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_option' )->justReturn( array( 'gate_min_approvals' => 2 ) );
		Functions\when( 'parse_blocks' )->justReturn( array() );
		Functions\when( 'get_post_meta' )->justReturn( '' );
	}

	/**
	 * The gate's count for approvals given by these name and email pairs.
	 *
	 * @param array[] $people Name and email per link.
	 * @return array
	 */
	private function count_for( array $people ): array {
		$post = new \WP_Post(
			array(
				'ID'         => 42,
				'post_title' => 'Spring',
			)
		);
		$rows = array();
		foreach ( $people as $index => $person ) {
			$rows[] = $this->link_row(
				array(
					'id'                => (string) ( $index + 1 ),
					'reviewer_name'     => $person[0],
					'email'             => $person[1],
					'decision'          => 'approved',
					'decision_snapshot' => wp_json_encode( Fingerprint::of( $post ) ),
				)
			);
		}
		$this->wpdb->lists[] = $rows;

		return $this->approvals()->gate_count( $post );
	}

	public function test_the_same_email_counts_once(): void {
		$count = $this->count_for( array( array( 'Sam', 'sam@example.com' ), array( 'Samantha', 'Sam@Example.com' ) ) );

		$this->assertSame( array( 1, 1, false ), array( $count['counted'], $count['repeats'], $count['met'] ) );
		$this->assertStringContainsString( 'same person', Gate::approvals_message( $count, new \WP_Post( array( 'ID' => 42 ) ) ) );
	}

	public function test_the_same_name_without_an_email_counts_once(): void {
		$this->assertSame( 1, $this->count_for( array( array( 'Sam Lee', null ), array( ' sam  lee', null ) ) )['counted'] );
		$this->assertSame( 1, $this->count_for( array( array( 'Sam Lee', null ), array( 'Sam Lee', 'sam@example.com' ) ) )['counted'] );
	}

	public function test_different_people_still_count(): void {
		$this->assertTrue( $this->count_for( array( array( 'Sam', null ), array( 'Ria', null ) ) )['met'] );
		$this->assertTrue( $this->count_for( array( array( 'Sam', 'sam@one.example' ), array( 'Sam', 'sam@two.example' ) ) )['met'] );
	}
}
