<?php
/**
 * A post that publishes itself keeps its content.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Gate;
use AryanX\Axle\Review\Notes;
use AryanX\Axle\Review\PublishWhenApproved;
use AryanX\Axle\Review\Settings;
use Brain\Monkey\Functions;

final class Round8ArmedContentTest extends ReviewTestCase {

	public function test_publishing_does_not_filter_the_approved_text(): void {
		$status   = 'draft';
		$kses     = true;
		$filtered = null;
		$meta     = array(
			PublishWhenApproved::META_AT => time(),
			PublishWhenApproved::META_BY => 3,
		);

		Functions\when( 'get_option' )->justReturn(
			array(
				'gate_enabled'    => true,
				'gate_fresh_only' => false,
			)
		);
		Functions\when( 'get_post_types' )->justReturn( array( 'post' ) );
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'post_type_exists' )->justReturn( true );
		Functions\when( 'get_post' )->alias(
			static function ( $id ) use ( &$status ) {
				return new \WP_Post(
					array(
						'ID'          => (int) $id,
						'post_type'   => 'post',
						'post_status' => $status,
					)
				);
			}
		);
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key = '' ) => $meta[ $key ] ?? '' );
		Functions\when( 'delete_post_meta' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		Functions\when( 'get_comments' )->justReturn( array() );
		Functions\when( 'parse_blocks' )->justReturn( array() );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_set_current_user' )->justReturn( null );
		Functions\when( 'has_filter' )->justReturn( 10 );
		Functions\when( 'kses_remove_filters' )->alias(
			static function () use ( &$kses ) {
				$kses = false;
			}
		);
		Functions\when( 'kses_init_filters' )->alias(
			static function () use ( &$kses ) {
				$kses = true;
			}
		);
		Functions\when( 'wp_update_post' )->alias(
			static function () use ( &$kses, &$filtered, &$status ) {
				$filtered = $kses;
				$status   = 'publish';
				return 9;
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );

		$this->wpdb->lists = array(
			array( $this->link_row( array( 'post_id' => '9', 'decision' => 'approved', 'decision_snapshot' => '', 'decided_at' => null, 'reask_at' => null ) ) ),
		);

		$approvals = $this->approvals();
		( new PublishWhenApproved( new Gate( new Settings(), new Notes(), $approvals ), $approvals ) )->fire( 9 );

		$this->assertFalse( $filtered, 'The update ran with the HTML filters on.' );
		$this->assertTrue( $kses, 'The filters are back afterwards.' );
	}
}
