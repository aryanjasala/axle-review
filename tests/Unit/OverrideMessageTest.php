<?php
/**
 * Tests for what the publish gate says is missing.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Alerts;
use AryanX\Axle\Review\Gate;
use AryanX\Axle\Review\Notes;
use AryanX\Axle\Review\Settings;
use Brain\Monkey\Functions;

/**
 * Covers the messages for open notes, approvals, both and neither.
 */
final class OverrideMessageTest extends ReviewTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_post_types' )->justReturn( array( 'post' ) );
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'post_type_exists' )->justReturn( true );
		Functions\when( 'get_all_post_type_supports' )->justReturn( array() );
		Functions\when( 'parse_blocks' )->justReturn( array() );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'sanitize_textarea_field' )->returnArg();
	}

	/**
	 * Every combination of what can be missing, with the words for each message.
	 *
	 * @return array<string, array{0: bool, 1: bool, 2: string, 3: string, 4: string}>
	 */
	public function cases(): array {
		return array(
			'open notes' => array(
				true,
				false,
				'Give a reason for publishing with open notes.',
				'You cannot publish past open notes.',
				'Admin published "Launch" with open notes. Reason: Phoned',
			),
			'approvals'  => array(
				false,
				true,
				'Give a reason for publishing without enough approvals.',
				'You cannot publish without enough approvals.',
				'Admin published "Launch" without enough approvals. Reason: Phoned',
			),
			'both'       => array(
				true,
				true,
				'Give a reason for publishing with open notes and without enough approvals.',
				'You cannot publish with open notes and without enough approvals.',
				'Admin published "Launch" with open notes and without enough approvals. Reason: Phoned',
			),
			'neither'    => array(
				false,
				false,
				'Give a reason for publishing past the publish gate.',
				'You cannot publish past the publish gate.',
				'Admin published "Launch" past the publish gate. Reason: Phoned',
			),
		);
	}

	/**
	 * @dataProvider cases
	 */
	public function test_the_override_errors_say_what_is_missing( bool $notes, bool $approvals, string $reason, string $cannot ): void {
		$this->hold( $notes, $approvals );
		$this->assertSame( $reason, $this->gate()->override( $this->draft(), 1, ' ' )->get_error_message() );

		$this->hold( $notes, $approvals );
		Functions\when( 'user_can' )->alias( static fn( $user, $cap ) => 'edit_post' === $cap );
		$this->assertSame( $cannot, $this->gate()->override( $this->draft(), 1, 'Phoned' )->get_error_message() );
	}

	public function test_someone_who_cannot_edit_the_post_is_not_told_what_holds_it(): void {
		$this->hold( true, true );
		Functions\when( 'user_can' )->justReturn( false );

		$this->assertSame( 'You cannot publish past the publish gate.', $this->gate()->override( $this->draft(), 2, 'Phoned' )->get_error_message() );
	}

	/**
	 * @dataProvider cases
	 */
	public function test_the_slack_message_says_what_was_missing( bool $notes, bool $approvals, string $reason, string $cannot, string $slack ): void {
		unset( $reason, $cannot );
		$this->options['axle_review_slack'] = 'https://hooks.slack.com/services/x';
		$sent                               = '';
		Functions\when( 'get_userdata' )->justReturn( new \WP_User( array( 'ID' => 1, 'display_name' => 'Admin' ) ) );
		Functions\when( 'get_the_title' )->justReturn( 'Launch' );
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( &$sent ) {
				$sent = json_decode( $args['body'], true )['text'];
				return array();
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );

		( new Alerts() )->on_override(
			$this->draft(),
			1,
			'Phoned',
			$notes ? array( new \WP_Comment( array( 'comment_ID' => '5' ) ) ) : array(),
			$approvals ? array( 'required' => 2, 'counted' => 0 ) : null
		);

		$this->assertSame( $slack, $sent );
	}

	/**
	 * Sets up what holds the post back.
	 */
	private function hold( bool $notes, bool $approvals ): void {
		$this->options['axle_review_settings'] = array(
			'gate_enabled'       => true,
			'gate_min_approvals' => $approvals ? 2 : 0,
		);
		$open = $notes ? array( new \WP_Comment( array( 'comment_ID' => '5', 'comment_post_ID' => '42', 'comment_author' => 'Priya' ) ) ) : array();
		Functions\when( 'get_comments' )->alias( static fn( $args ) => ! empty( $args['count'] ) ? count( $open ) : $open );
		$this->comment_meta[5]['_axr_link_id'] = 7;
		$this->wpdb->lists                     = array( array() );
	}

	private function gate(): Gate {
		return new Gate( new Settings(), new Notes(), $this->approvals() );
	}

	private function draft(): \WP_Post {
		return new \WP_Post( array( 'ID' => 42, 'post_type' => 'post', 'post_status' => 'draft' ) );
	}
}
