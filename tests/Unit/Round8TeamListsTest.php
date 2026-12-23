<?php
/**
 * Team lists per post and per post type, and the reminder to a missing team.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Approvals;
use AryanX\Axle\Review\Reminders;
use AryanX\Axle\Review\Links;
use AryanX\Axle\Review\Events;
use AryanX\Axle\Review\Gate;
use AryanX\Axle\Review\Notes;
use AryanX\Axle\Review\Settings;
use Brain\Monkey\Functions;

/**
 * Round 8, issue 295.
 */
final class Round8TeamListsTest extends ReviewTestCase {

	/**
	 * Post meta by key.
	 *
	 * @var array<string, mixed>
	 */
	private array $meta = array();

	/**
	 * The saved settings.
	 *
	 * @var array<string, mixed>
	 */
	private array $settings = array();

	protected function setUp(): void {
		parent::setUp();
		$this->meta = array();
		$this->settings = array(
			'gate_enabled'    => true,
			'gate_teams'      => array( 'Legal' ),
			'gate_type_teams' => array( 'page' => array( 'Brand' ) ),
		);
		Functions\when( 'get_option' )->alias( fn( $name ) => Settings::OPTION === $name ? $this->settings : '' );
		Functions\when( 'get_post_meta' )->alias( fn( $id, $key ) => $this->meta[ $key ] ?? '' );
		Functions\when( 'parse_blocks' )->justReturn( array() );
	}

	public function test_a_post_list_beats_the_type_list_which_beats_the_site_list(): void {
		$post = new \WP_Post(
			array(
				'ID'        => 42,
				'post_type' => 'post',
			)
		);
		$page = new \WP_Post(
			array(
				'ID'        => 43,
				'post_type' => 'page',
			)
		);

		$this->assertSame( array( 'Legal' ), Approvals::required_teams( $post ) );
		$this->assertSame( array( 'Brand' ), Approvals::required_teams( $page ) );

		$this->meta[ Approvals::META_TEAMS ] = array( 'Client' );
		$this->assertSame( array( 'Client' ), Approvals::required_teams( $page ) );
	}

	public function test_type_lists_are_cleaned_and_empty_ones_dropped(): void {
		$clean = Settings::sanitize(
			array(
				'gate_type_teams' => array(
					'page' => "Brand\n",
					'post' => '',
				),
			)
		);

		$this->assertSame( array( 'page' => array( 'Brand' ) ), $clean['gate_type_teams'] );
	}

	/**
	 * Runs the reminders for a draft with an undated Legal link and a date due in an hour.
	 *
	 * @return array[] Address and message per email.
	 */
	private function reminders(): array {
		Functions\when( 'get_post_types' )->justReturn( array( 'post' ) );
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'post_type_exists' )->justReturn( true );
		Functions\when( 'get_all_post_type_supports' )->justReturn( array() );
		Functions\when( 'get_post' )->justReturn(
			new \WP_Post(
				array(
					'ID'          => 42,
					'post_type'   => 'post',
					'post_status' => 'draft',
					'post_title'  => 'Spring',
				)
			)
		);
		Functions\when( 'get_userdata' )->justReturn( false );
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'get_the_title' )->justReturn( 'Spring' );
		Functions\when( 'wp_date' )->justReturn( '1 January' );
		$sent = array();
		Functions\when( 'wp_mail' )->alias(
			static function ( $to, $subject, $message ) use ( &$sent ) {
				$sent[] = array( $to, $message );
				return true;
			}
		);

		$row = $this->link_row(
			array(
				'email'      => 'legal@example.com',
				'created_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			)
		);
		// Due dated links, the posts due, the post's links for the reminder and for the missing teams.
		$this->wpdb->lists[] = array();
		$this->wpdb->lists[] = array(
			array(
				'post_id'   => '42',
				'review_by' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			),
		);
		$this->wpdb->lists[] = array( $row );
		$this->wpdb->lists[] = array( $row );
		$this->wpdb->lists[] = array( $row );
		$this->wpdb->rows[]  = $row;

		$gate = new Gate( new Settings(), new Notes(), $this->approvals() );
		$count = ( new Reminders( new Links(), new Events(), $this->approvals(), $gate ) )->send_due();
		$this->assertCount( $count, $sent );

		return $sent;
	}

	public function test_an_undated_link_of_a_missing_team_is_reminded_on_the_posts_date(): void {
		$sent = $this->reminders();

		$this->assertCount( 1, $sent );
		$this->assertSame( 'legal@example.com', $sent[0][0] );
		$this->assertStringContainsString( 'until Legal approves it', $sent[0][1] );
	}

	public function test_no_team_is_reminded_when_the_gate_is_off(): void {
		$this->settings['gate_enabled'] = false;

		$this->assertSame( array(), $this->reminders() );
	}
}
