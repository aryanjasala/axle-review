<?php
/**
 * Tests for the WP-CLI synopses.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Cli\Command;
use Brain\Monkey\Functions;

/**
 * Checks the flags the commands declare.
 */
final class CliFlagsTest extends ReviewTestCase {

	public function test_no_command_declares_a_flag_wp_cli_keeps_for_itself(): void {
		// WP-CLI's global parameters: it takes these flags itself and never passes them to a command.
		$global  = array( 'path', 'url', 'ssh', 'ssh-args', 'http', 'blog', 'user', 'skip-plugins', 'skip-themes', 'skip-packages', 'require', 'exec', 'context', 'color', 'debug', 'prompt', 'quiet', 'allow-root', 'alias', 'assume-https' );
		$clashes = array();
		foreach ( (array) glob( dirname( __DIR__, 2 ) . '/src/Cli/*.php' ) as $file ) {
			preg_match_all( '/^\s*\*\s\[?--(?:no-)?([a-z][a-z0-9-]*)/m', (string) file_get_contents( (string) $file ), $flags );
			foreach ( array_intersect( $flags[1], $global ) as $flag ) {
				$clashes[] = basename( (string) $file ) . ': --' . $flag;
			}
		}

		$this->assertSame( array(), $clashes );
	}

	public function test_digest_send_finds_the_user_by_id_login_or_email(): void {
		$maria = new \WP_User( array( 'ID' => 7 ) );
		Functions\when( 'is_email' )->alias( static fn( $text ) => false !== strpos( (string) $text, '@' ) );
		Functions\when( 'get_user_by' )->alias(
			static function ( $field, $value ) use ( $maria ) {
				$known = array(
					'id'    => 7,
					'email' => 'maria@example.com',
					'login' => 'maria',
				);
				return isset( $known[ $field ] ) && $known[ $field ] === $value ? $maria : false;
			}
		);

		$this->assertSame( $maria, Command::find_user( '7' ) );
		$this->assertSame( $maria, Command::find_user( 'maria@example.com' ) );
		$this->assertSame( $maria, Command::find_user( 'maria' ) );
		$this->assertNull( Command::find_user( 'nobody' ) );
		$this->assertNull( Command::find_user( '' ) );
	}
}
