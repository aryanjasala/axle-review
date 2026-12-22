<?php
/**
 * Link passwords are kept as typed.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Access;
use AryanX\Axle\Review\Events;
use AryanX\Axle\Review\Links;
use Brain\Monkey\Functions;

/**
 * Round 7, issue 293 (B9).
 */
final class AccessPasswordTest extends ReviewTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_check_password' )->alias( static fn( $password, $hash ) => 'hashed:' . $password === $hash );
		Functions\when( 'wp_privacy_anonymize_ip' )->returnArg();
	}

	public function test_a_password_with_markup_characters_opens_the_link_as_typed(): void {
		$link = Links::normalize( $this->link_row( array( 'password_hash' => 'hashed: a<b%41 ' ) ) );

		$this->assertTrue( ( new Access( new Links(), new Events() ) )->check_password( $link, ' a<b%41 ' ) );
	}

	public function test_a_link_made_with_the_cleaned_password_still_opens(): void {
		$link = Links::normalize( $this->link_row( array( 'password_hash' => 'hashed:ab' ) ) );

		$this->assertTrue( ( new Access( new Links(), new Events() ) )->check_password( $link, ' a<i>b</i> ' ) );
	}
}
