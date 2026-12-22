<?php
/**
 * The publish gate waits for one approval from every required team.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Approvals;
use AryanX\Axle\Review\Fingerprint;
use AryanX\Axle\Review\Gate;
use AryanX\Axle\Review\Settings;
use Brain\Monkey\Functions;

/**
 * Round 7, issue 295.
 */
final class TeamApprovalsTest extends ReviewTestCase {

	/**
	 * The plugin settings option.
	 *
	 * @var array
	 */
	private array $option = array();

	protected function setUp(): void {
		parent::setUp();
		$this->option = array();
		Functions\when( 'get_option' )->alias( fn() => $this->option );
		Functions\when( 'parse_blocks' )->justReturn( array() );
		Functions\when( 'get_post_meta' )->justReturn( '' );
	}

	/**
	 * A link row approved by someone, on the current text of the post.
	 *
	 * @param string $label Label.
	 * @param array  $post  Post fields.
	 * @return array
	 */
	private function approved( string $label, \WP_Post $post ): array {
		return $this->link_row(
			array(
				'label'             => $label,
				'decision'          => 'approved',
				'decision_snapshot' => wp_json_encode( Fingerprint::of( $post ) ),
			)
		);
	}

	public function test_teams_are_cleaned_from_text_and_lists(): void {
		$this->assertSame( array( 'Legal', 'Client' ), Settings::clean_teams( "Legal\r\n  Client \nlegal\n\n" ) );
		$this->assertCount( 10, Settings::clean_teams( range( 1, 30 ) ) );
		$this->assertSame( 40, strlen( Settings::clean_teams( array( str_repeat( 'a', 90 ) ) )[0] ) );
		$this->assertSame( array(), Settings::clean_teams( null ) );
	}

	public function test_the_gate_names_the_teams_that_have_not_approved(): void {
		$this->option = array( 'gate_teams' => array( 'Legal', 'Client' ) );
		$post         = new \WP_Post( array( 'ID' => 42, 'post_title' => 'Spring' ) );
		$this->wpdb->lists[] = array( $this->approved( 'legal', $post ), $this->approved( 'Marketing', $post ), $this->approved( 'Marketing', $post ) );

		$count = $this->approvals()->gate_count( $post );

		$this->assertFalse( $count['met'] );
		$this->assertSame( array( 'Client' ), $count['missing'] );
		$this->assertStringContainsString( 'Client', Gate::approvals_message( $count, $post ) );
		$this->assertStringNotContainsString( 'Legal', Gate::approvals_message( $count, $post ) );
	}

	public function test_one_fresh_approval_from_each_team_is_enough_whatever_the_count(): void {
		$this->option        = array( 'gate_teams' => array( 'Legal', 'Client' ) );
		$post                = new \WP_Post( array( 'ID' => 42, 'post_title' => 'Spring' ) );
		$this->wpdb->lists[] = array( $this->approved( 'Legal', $post ), $this->approved( ' client ', $post ) );

		$count = $this->approvals()->gate_count( $post );

		$this->assertTrue( $count['met'] );
		$this->assertSame( array(), $count['missing'] );
	}

	public function test_an_approval_of_an_older_version_does_not_cover_its_team(): void {
		$this->option        = array( 'gate_teams' => array( 'Legal' ), 'gate_fresh_only' => true );
		$old                 = new \WP_Post( array( 'ID' => 42, 'post_title' => 'Spring' ) );
		$now                 = new \WP_Post( array( 'ID' => 42, 'post_title' => 'Spring 2' ) );
		$this->wpdb->lists[] = array( $this->approved( 'Legal', $old ) );

		$count = $this->approvals()->gate_count( $now );

		$this->assertSame( array( 'Legal' ), $count['missing'] );
		$this->assertFalse( $count['met'] );
	}

	public function test_no_teams_changes_nothing(): void {
		$post                = new \WP_Post( array( 'ID' => 42 ) );
		$this->wpdb->lists[] = array();

		$count = $this->approvals()->gate_count( $post );

		$this->assertSame( array(), $count['missing'] );
		$this->assertTrue( $count['met'] );
	}
}
