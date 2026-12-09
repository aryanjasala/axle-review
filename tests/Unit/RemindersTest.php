<?php
/**
 * Tests for the one reminder of a link with a review-by date.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Events;
use AryanX\Axle\Review\Links;
use AryanX\Axle\Review\Reminders;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Covers Reminders.
 */
final class RemindersTest extends ReviewTestCase {

	/**
	 * Emails sent: to, subject, message.
	 *
	 * @var array[]
	 */
	private array $mail = array();

	protected function setUp(): void {
		parent::setUp();
		$this->mail = array();
		Functions\when( 'wp_mail' )->alias(
			function ( $to, $subject, $message ) {
				$this->mail[] = compact( 'to', 'subject', 'message' );
				return true;
			}
		);
		Functions\when( 'get_post' )->justReturn( new \WP_Post( array( 'ID' => 42, 'post_title' => 'Spring menu' ) ) );
		Functions\when( 'get_the_title' )->justReturn( 'Spring menu' );
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'get_userdata' )->justReturn( new \WP_User( array( 'ID' => 1, 'display_name' => 'Maria Chen' ) ) );
		Functions\when( 'get_option' )->justReturn( 'j F Y' );
		Functions\when( 'wp_date' )->alias( static fn( $format, $time ) => gmdate( (string) $format, (int) $time ) );
		Functions\when( 'wp_privacy_anonymize_ip' )->returnArg();
	}

	/**
	 * A link with a review-by date that is due.
	 *
	 * @param array $fields Fields to change.
	 * @return array
	 */
	private function due( array $fields = array() ): array {
		return $this->link_row(
			array_merge(
				array(
					'email'     => 'legal@example.com',
					'decision'  => '',
					'review_by' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
				),
				$fields
			)
		);
	}

	public function test_a_due_link_gets_one_reminder_with_a_new_link(): void {
		Actions\expectDone( 'axle_review_reminder_sent' )->once();
		$this->wpdb->lists[] = array( $this->due() );
		$this->wpdb->rows[]  = $this->due();

		$this->assertSame( 1, ( new Reminders( new Links(), new Events() ) )->send_due() );

		$this->assertCount( 1, $this->mail );
		$this->assertSame( 'legal@example.com', $this->mail[0]['to'] );
		$this->assertStringContainsString( 'Reminder: please review "Spring menu" by', $this->mail[0]['subject'] );
		$this->assertStringContainsString( 'Maria Chen asked you to review', $this->mail[0]['message'] );
		$this->assertMatchesRegularExpression( '/axle_review=[A-Za-z0-9_-]{40,}/', $this->mail[0]['message'] );

		// The claim, then the new token: the old link stops working.
		$this->assertStringContainsString( 'SET reminded_at', implode( "\n", $this->wpdb->queries ) );
		$this->assertArrayHasKey( 'token_hash', $this->wpdb->updated[0][1] );
		$this->assertSame( 'reminder', $this->wpdb->inserted['wp_axle_review_events'][0]['type'] );
	}

	public function test_a_link_already_claimed_by_another_run_is_not_reminded_again(): void {
		$this->wpdb->lists[]  = array( $this->due() );
		$this->wpdb->affected = 0;

		$this->assertSame( 0, ( new Reminders( new Links(), new Events() ) )->send_due() );
		$this->assertSame( array(), $this->mail );
	}

	public function test_the_due_query_asks_only_for_unanswered_links_with_an_address_that_still_open(): void {
		$now = time();
		Filters\expectApplied( 'axle_review_reminder_lead' )->andReturn( 2 * HOUR_IN_SECONDS );
		( new Reminders( new Links(), new Events() ) )->send_due( $now );

		$query = (string) $this->wpdb->queries[0];
		foreach ( array( 'reminded_at IS NULL', "decision = ''", "email <> ''", 'revoked_at IS NULL', 'views < max_views', 'review_by <= %s', 'created_at <= %s' ) as $part ) {
			$this->assertStringContainsString( $part, $query );
		}
		$this->assertStringContainsString( gmdate( 'Y-m-d H:i:s', $now + 2 * HOUR_IN_SECONDS ), $query, 'The lead time is filtered.' );
		$this->assertStringContainsString( gmdate( 'Y-m-d H:i:s', $now - HOUR_IN_SECONDS ), $query, 'A link made in the last hour waits.' );
	}

	public function test_no_address_or_an_ended_link_sends_nothing(): void {
		$reminders = new Reminders( new Links(), new Events() );
		$this->assertFalse( $reminders->remind( Links::normalize( $this->due( array( 'email' => null ) ) ) ) );

		$this->wpdb->rows[] = $this->due( array( 'revoked_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$this->assertFalse( $reminders->remind( Links::normalize( $this->due() ) ) );
		$this->assertSame( array(), $this->mail );
	}

	public function test_the_lead_time_is_clamped(): void {
		Filters\expectApplied( 'axle_review_reminder_lead' )->andReturn( 60 );
		$this->assertSame( HOUR_IN_SECONDS, Reminders::lead() );
	}
}
