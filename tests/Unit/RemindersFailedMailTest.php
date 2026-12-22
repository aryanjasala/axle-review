<?php
/**
 * A reminder that cannot be sent keeps the reviewer's link and tries again.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Events;
use AryanX\Axle\Review\Links;
use AryanX\Axle\Review\Reminders;
use Brain\Monkey\Functions;

/**
 * Round 7, issue 291.
 */
final class RemindersFailedMailTest extends ReviewTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_mail' )->justReturn( false );
		Functions\when( 'get_post' )->justReturn( new \WP_Post( array( 'ID' => 42, 'post_title' => 'Spring menu' ) ) );
		Functions\when( 'get_the_title' )->justReturn( 'Spring menu' );
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'get_userdata' )->justReturn( new \WP_User( array( 'ID' => 1, 'display_name' => 'Maria Chen' ) ) );
		Functions\when( 'get_option' )->justReturn( 'j F Y' );
		Functions\when( 'wp_date' )->alias( static fn( $format, $time ) => gmdate( (string) $format, (int) $time ) );
	}

	public function test_a_failed_email_keeps_the_old_link_and_frees_the_reminder(): void {
		$row                = $this->link_row( array( 'email' => 'legal@example.com', 'decision' => '', 'review_by' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ) );
		$this->wpdb->rows[] = $row;

		$this->assertFalse( ( new Reminders( new Links(), new Events() ) )->remind( Links::normalize( $row ) ) );

		$this->assertSame( array(), $this->wpdb->updated, 'The token is not rotated.' );
		$this->assertStringContainsString( 'SET reminded_at = NULL', implode( "\n", $this->wpdb->queries ) );
		$this->assertArrayNotHasKey( 'wp_axle_review_events', $this->wpdb->inserted );
	}
}
