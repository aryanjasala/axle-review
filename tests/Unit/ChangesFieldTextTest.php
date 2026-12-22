<?php
/**
 * The value shown next to a custom field conflict.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Changes;
use Brain\Monkey\Functions;

/**
 * Round 7, issue 293 (B10).
 */
final class ChangesFieldTextTest extends ReviewTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'maybe_unserialize' )->returnArg();
	}

	public function test_a_scalar_field_is_shown_and_a_long_one_is_trimmed(): void {
		Functions\when( 'get_post_meta' )->justReturn( array( '  12.50 ' ) );
		$this->assertSame( '12.50', Changes::field_text( 5, 'price' ) );

		Functions\when( 'get_post_meta' )->justReturn( array( str_repeat( 'a', 300 ) ) );
		$this->assertSame( 120, strlen( Changes::field_text( 5, 'price' ) ) );
	}

	public function test_a_list_is_shown_as_json_and_a_missing_field_as_empty(): void {
		Functions\when( 'get_post_meta' )->justReturn( array( array( 'a' => 1 ) ) );
		$this->assertSame( '{"a":1}', Changes::field_text( 5, 'sizes' ) );

		Functions\when( 'get_post_meta' )->justReturn( array() );
		$this->assertSame( '', Changes::field_text( 5, 'gone' ) );
	}
}
