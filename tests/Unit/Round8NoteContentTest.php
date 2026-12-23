<?php
/**
 * Adding a note from WP-CLI leaves the rest of the post alone.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Notes;
use Brain\Monkey\Functions;

final class Round8NoteContentTest extends ReviewTestCase {

	public function test_saving_the_note_id_does_not_filter_the_post(): void {
		$kses     = true;
		$filtered = null;

		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'get_post_types' )->justReturn( array( 'post' ) );
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'post_type_exists' )->justReturn( true );
		Functions\when( 'get_post' )->justReturn( new \WP_Post( array( 'ID' => 42, 'post_type' => 'post' ) ) );
		Functions\when( 'parse_blocks' )->justReturn( $this->paragraphs( array( 'One' ) ) );
		Functions\when( 'serialize_blocks' )->justReturn( '<p>One</p>' );
		Functions\when( 'get_userdata' )->justReturn( new \WP_User( array( 'ID' => 3, 'display_name' => 'Maria', 'user_email' => 'm@example.com' ) ) );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'wp_insert_comment' )->justReturn( 100 );
		Functions\when( 'get_comment' )->justReturn( null );
		Functions\when( 'wp_notify_note_mentions' )->justReturn( null );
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
			static function () use ( &$kses, &$filtered ) {
				$filtered = $kses;
				return 42;
			}
		);

		( new Notes() )->add_on_block(
			array(
				'post'  => 42,
				'text'  => 'Check this',
				'block' => '0',
			),
			3
		);

		$this->assertFalse( $filtered, 'The update ran with the HTML filters on.' );
		$this->assertTrue( $kses, 'The filters are back afterwards.' );
	}
}
