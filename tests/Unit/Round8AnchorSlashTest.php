<?php
/**
 * A quote mark or an accent in what a reviewer selected survives in the anchor.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Notes;
use Brain\Monkey\Functions;

final class Round8AnchorSlashTest extends ReviewTestCase {

	public function test_the_anchor_is_still_json_after_it_is_saved(): void {
		Functions\when( 'wp_insert_comment' )->justReturn( 100 );
		Functions\when( 'wp_slash' )->alias( static fn( $value ) => is_array( $value ) ? $value : addslashes( (string) $value ) );
		// As core: meta is unslashed before it is saved.
		Functions\when( 'add_comment_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->comment_meta[ (int) $id ][ $key ] = is_string( $value ) ? stripslashes( $value ) : $value;
				return true;
			}
		);

		$quote = 'the "best" caf' . "\u{e9}" . ' \\ bar';
		( new Notes() )->create_guest_note(
			array(
				'post_id' => 42,
				'text'    => 'Hm',
				'anchor'  => array(
					'path'  => '3',
					'quote' => $quote,
				),
			)
		);

		$anchor = json_decode( $this->comment_meta[100]['_axr_anchor'], true );
		$this->assertIsArray( $anchor );
		$this->assertSame( $quote, $anchor['quote'] );
		$this->assertSame( '3', $anchor['path'] );
	}
}
