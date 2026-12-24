<?php
/**
 * Tests for the publish gate.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Gate;
use AryanX\Axle\Review\Notes;
use AryanX\Axle\Review\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Covers Gate.
 */
final class GateTest extends ReviewTestCase {

	/**
	 * Open notes get_comments() returns.
	 *
	 * @var \WP_Comment[]
	 */
	private array $open = array();

	protected function setUp(): void {
		parent::setUp();
		$this->options['axle_review_settings'] = array( 'gate_enabled' => true );
		$this->open                            = array(
			new \WP_Comment( array( 'comment_ID' => '5', 'comment_post_ID' => '42', 'comment_author' => 'Priya' ) ),
		);
		$this->comment_meta[5]['_axr_link_id'] = 7;
		Functions\when( 'get_post_types' )->justReturn( array( 'post' ) );
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'post_type_exists' )->justReturn( true );
		Functions\when( 'get_all_post_type_supports' )->justReturn( array() );
		Functions\when( 'get_comments' )->alias( fn( $args ) => ! empty( $args['count'] ) ? count( $this->open ) : $this->open );
		Functions\when( 'parse_blocks' )->justReturn( array() );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
	}

	/**
	 * The gate.
	 *
	 * @return Gate
	 */
	private function gate(): Gate {
		return new Gate( new Settings(), new Notes(), $this->approvals() );
	}

	/**
	 * A draft.
	 *
	 * @return \WP_Post
	 */
	private function draft(): \WP_Post {
		return new \WP_Post( array( 'ID' => 42, 'post_type' => 'post', 'post_status' => 'draft' ) );
	}

	public function test_only_moves_into_publish_or_future_are_checked(): void {
		$this->assertTrue( Gate::publishes( 'draft', 'publish' ) );
		$this->assertTrue( Gate::publishes( 'pending', 'future' ) );
		$this->assertFalse( Gate::publishes( 'publish', 'publish' ) );
		$this->assertFalse( Gate::publishes( 'draft', 'pending' ) );
	}

	public function test_open_notes_block_publishing_with_an_error_and_an_action(): void {
		Actions\expectDone( 'axle_review_gate_blocked' )->once()->with( Mockery::type( \WP_Post::class ), $this->open, 'publish' );
		Filters\expectApplied( 'axle_review_gate_message' )->once()->andReturn( 'Resolve the notes first.' );

		$error = $this->gate()->check( $this->draft(), 'publish' );

		$this->assertSame( Gate::ERROR_CODE, $error->get_error_code() );
		$this->assertSame( 'Resolve the notes first.', $error->get_error_message() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertSame( array( 5 ), $error->get_error_data()['notes'] );
	}

	public function test_the_gate_can_be_turned_off_per_post(): void {
		Filters\expectApplied( 'axle_review_gate_enabled' )->once()->with( true, Mockery::type( \WP_Post::class ) )->andReturn( false );
		$this->assertNull( $this->gate()->check( $this->draft(), 'publish' ) );
	}

	public function test_guest_notes_and_single_notes_can_be_left_out(): void {
		$this->options['axle_review_settings']['gate_guest_notes'] = false;
		$this->assertNull( $this->gate()->check( $this->draft(), 'publish' ) );

		$this->options['axle_review_settings']['gate_guest_notes'] = true;
		Filters\expectApplied( 'axle_review_gate_counts_note' )->once()->with( true, $this->open[0], Mockery::type( \WP_Post::class ) )->andReturn( false );
		$this->assertNull( $this->gate()->check( $this->draft(), 'publish' ) );
	}

	public function test_the_rest_check_returns_the_error_or_the_post(): void {
		Functions\when( 'get_post' )->justReturn( $this->draft() );
		$prepared = (object) array( 'ID' => 42, 'post_status' => 'publish' );
		$this->assertInstanceOf( \WP_Error::class, $this->gate()->rest_check( $prepared, null ) );

		$this->open = array();
		$this->assertSame( $prepared, $this->gate()->rest_check( $prepared, null ) );
	}

	public function test_classic_saves_keep_the_old_status(): void {
		Functions\when( 'get_post' )->justReturn( $this->draft() );
		$data = $this->gate()->hold_status( array( 'post_status' => 'publish' ), array( 'ID' => 42 ) );
		$this->assertSame( 'draft', $data['post_status'] );
		$this->assertArrayHasKey( 'axle_review_gate_notice_1', $this->transients );
	}

	public function test_the_held_notice_waits_for_the_screen_of_the_post(): void {
		$this->transients['axle_review_gate_notice_1'] = array(
			'message' => 'This post has 1 open note.',
			'post'    => 42,
		);
		Functions\when( 'get_post' )->justReturn( $this->draft() );
		$screen = (object) array(
			'base'      => 'dashboard',
			'post_type' => '',
		);
		Functions\when( 'get_current_screen' )->alias( static fn() => $screen );

		// Another screen: nothing, and the notice waits.
		ob_start();
		$this->gate()->notice();
		$this->assertSame( '', ob_get_clean() );
		$this->assertArrayHasKey( 'axle_review_gate_notice_1', $this->transients );

		// The list of another post type: nothing either.
		$screen->base      = 'edit';
		$screen->post_type = 'page';
		ob_start();
		$this->gate()->notice();
		$this->assertSame( '', ob_get_clean() );

		// The list of its post type (Quick Edit, Bulk Edit): once, and dismissible.
		$screen->post_type = 'post';
		ob_start();
		$this->gate()->notice();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'This post has 1 open note.', $html );
		$this->assertStringContainsString( 'is-dismissible', $html );
		$this->assertArrayNotHasKey( 'axle_review_gate_notice_1', $this->transients );
	}

	public function test_an_override_needs_the_capability_and_a_reason(): void {
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'get_userdata' )->justReturn( new \WP_User( array( 'ID' => 1, 'display_name' => 'Admin', 'user_email' => 'a@example.com' ) ) );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\expect( 'wp_insert_comment' )->once()->andReturn( 77 );
		Functions\when( 'get_comment' )->justReturn( null );

		$this->assertSame( 'axle_review_reason_required', $this->gate()->override( $this->draft(), 1, '  ' )->get_error_code() );

		Actions\expectDone( 'axle_review_gate_overridden' )->once()->with( Mockery::type( \WP_Post::class ), 1, 'Legal signed off by phone.', $this->open, null );
		$this->assertTrue( $this->gate()->override( $this->draft(), 1, 'Legal signed off by phone.' ) );
		$this->assertTrue( $this->gate()->has_override( 42 ) );
		$this->assertNull( $this->gate()->check( $this->draft(), 'publish' ) );
	}

	public function test_without_the_capability_there_is_no_override(): void {
		Functions\when( 'user_can' )->justReturn( false );
		$this->assertSame( 'axle_review_cannot_override', $this->gate()->override( $this->draft(), 2, 'Because.' )->get_error_code() );
	}

	/**
	 * Gate wants approvals, and the post has an approval from an older version.
	 */
	private function wants_approvals( int $required = 2 ): void {
		$this->options['axle_review_settings'] = array( 'gate_enabled' => true, 'gate_min_approvals' => $required );
		$this->open                            = array();
		Functions\when( 'get_post_meta' )->justReturn( '' );
	}

	public function test_too_few_approvals_block_publishing_with_their_own_error(): void {
		$this->wants_approvals();
		$this->wpdb->lists[] = array();
		Actions\expectDone( 'axle_review_gate_approvals_blocked' )->once()->with( Mockery::type( \WP_Post::class ), Mockery::type( 'array' ), 'publish' );

		$error = $this->gate()->check( $this->draft(), 'publish' );

		$this->assertSame( Gate::ERROR_APPROVALS, $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertStringContainsString( '0 of 2 approvals', $error->get_error_message() );
	}

	/**
	 * A new post, as REST prepares it: no ID.
	 *
	 * @param string $status Status it is sent with.
	 * @return object
	 */
	private function sent( string $status ) {
		return (object) array( 'post_type' => 'post', 'post_status' => $status, 'post_title' => 'New', 'post_content' => 'Text' );
	}

	public function test_a_new_post_sent_as_published_over_rest_needs_its_approvals(): void {
		$this->wants_approvals();
		Actions\expectDone( 'axle_review_gate_approvals_blocked' )->twice();

		foreach ( array( 'publish', 'future' ) as $status ) {
			$error = $this->gate()->rest_check( $this->sent( $status ), null );
			$this->assertInstanceOf( \WP_Error::class, $error );
			$this->assertSame( Gate::ERROR_APPROVALS, $error->get_error_code() );
			$this->assertSame( 409, $error->get_error_data()['status'] );
			$this->assertStringContainsString( 'Save it as a draft first', $error->get_error_message() );
		}

		$draft = $this->sent( 'draft' );
		$this->assertSame( $draft, $this->gate()->rest_check( $draft, null ) );
	}

	public function test_a_new_post_needs_the_approval_of_every_team(): void {
		$this->options['axle_review_settings'] = array( 'gate_enabled' => true, 'gate_teams' => array( 'Legal' ) );
		$error = $this->gate()->rest_check( $this->sent( 'publish' ), null );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertStringContainsString( 'Legal', $error->get_error_message() );
	}

	public function test_a_new_post_passes_when_no_approvals_are_needed_or_the_gate_is_off(): void {
		// Open notes on other posts must not count for a post without an ID.
		$sent = $this->sent( 'publish' );
		$this->assertSame( $sent, $this->gate()->rest_check( $sent, null ) );

		$this->wants_approvals();
		$this->options['axle_review_settings']['gate_enabled'] = false;
		$this->assertSame( $sent, $this->gate()->rest_check( $sent, null ) );
	}

	public function test_the_new_post_check_can_be_turned_off(): void {
		$this->wants_approvals();
		Filters\expectApplied( 'axle_review_gate_new_posts' )->once()->with( true, Mockery::type( \WP_Post::class ), 'rest' )->andReturn( false );
		$sent = $this->sent( 'publish' );
		$this->assertSame( $sent, $this->gate()->rest_check( $sent, null ) );
	}

	public function test_new_posts_from_code_pass_unless_the_filter_says_so(): void {
		$this->wants_approvals();
		$data = (array) $this->sent( 'publish' );
		$this->assertSame( 'publish', $this->gate()->hold_status( $data, array( 'ID' => 0 ) )['post_status'] );

		Filters\expectApplied( 'axle_review_gate_new_posts' )->once()->with( false, Mockery::type( \WP_Post::class ), 'code' )->andReturn( true );
		$this->assertSame( 'draft', $this->gate()->hold_status( $data, array() )['post_status'] );
	}

	/**
	 * XMLRPC_REQUEST is a constant, so this runs on its own.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_new_post_from_an_xmlrpc_app_is_saved_as_a_draft(): void {
		define( 'XMLRPC_REQUEST', true );
		$this->wants_approvals();
		$this->assertSame( 'draft', $this->gate()->hold_status( (array) $this->sent( 'publish' ), array() )['post_status'] );
	}

	public function test_enough_fresh_approvals_let_the_post_through(): void {
		$this->wants_approvals( 1 );
		$snapshot            = \AryanX\Axle\Review\Fingerprint::encode( \AryanX\Axle\Review\Fingerprint::of( $this->draft() ) );
		$this->wpdb->lists[] = array( $this->link_row( array( 'decision' => 'approved', 'decision_snapshot' => $snapshot ) ) );

		$this->assertNull( $this->gate()->check( $this->draft(), 'publish' ) );
	}

	public function test_an_approval_does_not_cover_the_edit_made_in_the_same_save(): void {
		$this->wants_approvals( 1 );
		$snapshot = \AryanX\Axle\Review\Fingerprint::encode( \AryanX\Axle\Review\Fingerprint::of( $this->draft() ) );
		Functions\when( 'parse_blocks' )->alias( static fn( $content ) => 'edited' === $content ? array( array( 'blockName' => 'core/paragraph', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '<p>Edited</p>' ) ) : array() );
		$this->wpdb->lists[] = array( $this->link_row( array( 'decision' => 'approved', 'decision_snapshot' => $snapshot ) ) );

		$error = $this->gate()->check( $this->draft(), 'publish', array( 'post_content' => 'edited' ) );

		$this->assertSame( Gate::ERROR_APPROVALS, $error->get_error_code() );
		$this->assertSame( 0, $this->gate()->approvals_missing( $this->draft() )['counted'] ?? 0 );
	}

	public function test_old_approvals_can_still_count_when_the_setting_says_so(): void {
		$this->wants_approvals( 1 );
		$this->options['axle_review_settings']['gate_fresh_only'] = false;
		$this->wpdb->lists[]                                      = array( $this->link_row( array( 'decision' => 'approved', 'decision_snapshot' => '{"v":1,"hash":"old","blocks":[]}' ) ) );

		$this->assertNull( $this->gate()->check( $this->draft(), 'publish' ) );
	}

	public function test_approvals_are_not_asked_for_unless_the_gate_is_on(): void {
		$this->wants_approvals();
		$this->options['axle_review_settings']['gate_enabled'] = false;

		$this->assertNull( $this->gate()->check( $this->draft(), 'publish' ) );
		$this->assertNull( $this->gate()->readiness( $this->draft() )['approvals'] );
	}

	public function test_an_override_covers_missing_approvals_and_is_logged_as_a_note(): void {
		$this->wants_approvals();
		$this->wpdb->lists[] = array();
		$this->wpdb->lists[] = array();
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'get_userdata' )->justReturn( new \WP_User( array( 'ID' => 1, 'display_name' => 'Admin', 'user_email' => 'a@example.com' ) ) );
		$logged = array();
		Functions\when( 'wp_insert_comment' )->alias(
			static function ( $data ) use ( &$logged ) {
				$logged = $data;
				return 88;
			}
		);

		$this->assertTrue( $this->gate()->override( $this->draft(), 1, 'Client approved by phone.' ) );

		$this->assertSame( 1, $logged['comment_approved'], 'The log note is resolved, so it never blocks the gate itself.' );
		$this->assertStringContainsString( 'Client approved by phone.', $logged['comment_content'] );
		$this->assertNull( $this->gate()->check( $this->draft(), 'publish' ) );
	}

	public function test_the_approvals_message_is_filterable(): void {
		$count = array( 'required' => 2, 'counted' => 1, 'approved' => 2, 'outdated' => 1, 'fresh_only' => true );
		$this->assertStringContainsString( 'older version', Gate::approvals_message( $count, $this->draft() ) );

		Filters\expectApplied( 'axle_review_gate_approvals_message' )->once()->andReturn( 'Need sign-off.' );
		$this->assertSame( 'Need sign-off.', Gate::approvals_message( $count, $this->draft() ) );
	}
}
