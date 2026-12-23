<?php
/**
 * The mail about a post that did not go live has a link to it.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Gate;
use AryanX\Axle\Review\Notes;
use AryanX\Axle\Review\PublishWhenApproved;
use AryanX\Axle\Review\Settings;
use Brain\Monkey\Functions;

final class Round8ArmedMailTest extends ReviewTestCase {

	public function test_the_mail_links_to_the_post_from_cron(): void {
		$sent = '';
		$meta = array(
			PublishWhenApproved::META_AT => time(),
			PublishWhenApproved::META_BY => 3,
		);

		Functions\when( 'get_post' )->justReturn(
			new \WP_Post(
				array(
					'ID'          => 9,
					'post_type'   => 'post',
					'post_status' => 'draft',
				)
			)
		);
		Functions\when( 'user_can' )->justReturn( false );
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key = '' ) => $meta[ $key ] ?? '' );
		Functions\when( 'delete_post_meta' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		Functions\when( 'get_userdata' )->justReturn( new \WP_User( array( 'ID' => 3, 'user_email' => 'a@example.com' ) ) );
		Functions\when( 'get_the_title' )->justReturn( 'Launch' );
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		// As core: WP-Cron has no user, so nobody may edit and there is no link.
		Functions\when( 'get_edit_post_link' )->justReturn( null );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.com/wp-admin/' . $path );
		Functions\when( 'wp_mail' )->alias(
			static function ( $to, $subject, $message ) use ( &$sent ) {
				$sent = $message;
				return true;
			}
		);

		$approvals = $this->approvals();
		( new PublishWhenApproved( new Gate( new Settings(), new Notes(), $approvals ), $approvals ) )->fire( 9 );

		$this->assertStringContainsString( 'https://example.com/wp-admin/post.php?post=9&action=edit', $sent );
	}
}
