<?php
/**
 * Tests for posts that publish themselves once approved.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Gate;
use AryanX\Axle\Review\Notes;
use AryanX\Axle\Review\PublishWhenApproved;
use AryanX\Axle\Review\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Round 7, issue 297.
 */
final class PublishWhenApprovedTest extends ReviewTestCase {

	/**
	 * Post meta written: key => value.
	 *
	 * @var array<string, mixed>
	 */
	private array $meta = array();

	/**
	 * Scheduled single events: hook.
	 *
	 * @var string[]
	 */
	private array $events = array();

	/**
	 * Option value.
	 *
	 * @var array
	 */
	private array $option = array();

	/**
	 * Whether the user may publish.
	 *
	 * @var bool
	 */
	private bool $can = true;

	/**
	 * Post status.
	 *
	 * @var string
	 */
	private string $status = 'draft';

	protected function setUp(): void {
		parent::setUp();
		$this->meta   = array();
		$this->events = array();
		$this->option = array( 'gate_enabled' => true );
		$this->can    = true;
		$this->status = 'draft';

		Functions\when( 'get_option' )->alias( fn() => $this->option );
		Functions\when( 'get_post_types' )->justReturn( array( 'post' ) );
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'post_type_exists' )->justReturn( true );
		Functions\when( 'get_post' )->alias( fn( $id ) => new \WP_Post( array( 'ID' => (int) $id, 'post_type' => 'post', 'post_status' => $this->status ) ) );
		Functions\when( 'user_can' )->alias( fn() => $this->can );
		Functions\when( 'get_post_meta' )->alias( fn( $id, $key ) => $this->meta[ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			function ( $id, $key ) {
				unset( $this->meta[ $key ] );
				return true;
			}
		);
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $at, $hook ) {
				$this->events[] = $hook;
				return true;
			}
		);
	}

	private function service(): PublishWhenApproved {
		$approvals = $this->approvals();

		return new PublishWhenApproved( new Gate( new Settings(), new Notes(), $approvals ), $approvals );
	}

	public function test_a_time_is_read_in_the_site_zone_or_as_a_unix_time(): void {
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'Asia/Kolkata' ) );

		$this->assertSame( (int) gmmktime( 3, 30, 0, 1, 5, 2027 ), PublishWhenApproved::parse_time( '2027-01-05 09:00' ) );
		$this->assertSame( 1800000000, PublishWhenApproved::parse_time( '1800000000' ) );
		$this->assertSame( 0, PublishWhenApproved::parse_time( 'whenever' ) );
	}

	public function test_the_horizon_is_clamped(): void {
		Filters\expectApplied( 'axle_review_publish_when_horizon' )->andReturn( 5 );
		$this->assertSame( HOUR_IN_SECONDS, PublishWhenApproved::horizon() );
	}

	public function test_arming_needs_the_right_to_publish_that_post(): void {
		$this->can = false;

		$result = $this->service()->arm( 9, time() + DAY_IN_SECONDS, 3 );

		$this->assertSame( 'axle_review_forbidden', $result->get_error_code() );
		$this->assertSame( array(), $this->meta );
	}

	public function test_only_a_draft_or_pending_post_can_be_armed_and_the_gate_must_be_on(): void {
		$this->status = 'publish';
		$this->assertSame( 'axle_review_publish_status', $this->service()->arm( 9, time() + DAY_IN_SECONDS, 3 )->get_error_code() );

		$this->status = 'draft';
		$this->option = array( 'gate_enabled' => false );
		$this->assertSame( 'axle_review_publish_gate_off', $this->service()->arm( 9, time() + DAY_IN_SECONDS, 3 )->get_error_code() );
	}

	public function test_the_time_must_be_ahead_and_inside_the_horizon(): void {
		$service = $this->service();

		$this->assertSame( 'axle_review_publish_time', $service->arm( 9, time() - 5, 3 )->get_error_code() );
		$this->assertSame( 'axle_review_publish_time', $service->arm( 9, time() + 400 * DAY_IN_SECONDS, 3 )->get_error_code() );
	}

	public function test_an_armed_post_keeps_its_time_and_user_and_one_event(): void {
		Actions\expectDone( 'axle_review_publish_armed' )->once();
		$at = time() + DAY_IN_SECONDS;

		$result = $this->service()->arm( 9, $at, 3 );

		$this->assertSame( array( 'at' => $at, 'by' => 3 ), $result );
		$this->assertSame( $at, $this->meta[ PublishWhenApproved::META_AT ] );
		$this->assertSame( array( PublishWhenApproved::HOOK ), $this->events );
		$this->assertSame( array( 'at' => $at, 'by' => 3 ), PublishWhenApproved::armed( 9 ) );
	}

	public function test_disarming_clears_the_arming(): void {
		Actions\expectDone( 'axle_review_publish_disarmed' )->once()->with( 9, 'cancelled' );
		$service = $this->service();
		$service->arm( 9, time() + DAY_IN_SECONDS, 3 );

		$this->assertTrue( $service->disarm( 9 ) );
		$this->assertNull( PublishWhenApproved::armed( 9 ) );
		$this->assertFalse( $service->disarm( 9 ) );
	}
}
