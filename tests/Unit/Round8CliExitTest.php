<?php
/**
 * A command that could not do what it was asked exits with an error.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Cli\LinkCommand;
use AryanX\Axle\Review\Cli\NotesCommand;
use AryanX\Axle\Review\Links;
use AryanX\Axle\Review\Notes;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/cli.php';

final class Round8CliExitTest extends ReviewTestCase {

	private function command( string $class_name, string $name, object $value ): object {
		$reflect  = new \ReflectionClass( $class_name );
		$command  = $reflect->newInstanceWithoutConstructor();
		$property = $reflect->getProperty( $name );
		$property->setAccessible( true );
		$property->setValue( $command, $value );

		return $command;
	}

	private function failure( callable $run ): string {
		ob_start();
		try {
			$run();
			return '';
		} catch ( \RuntimeException $error ) {
			return $error->getMessage();
		} finally {
			ob_end_clean();
		}
	}

	public function test_revoking_a_link_that_is_not_there_fails(): void {
		$command = $this->command( LinkCommand::class, 'links', new Links() );

		$this->assertSame( '1 of 1 links were not revoked.', $this->failure( static fn() => $command->revoke( array( '999' ), array() ) ) );
	}

	public function test_resolving_a_note_that_is_not_there_fails(): void {
		Functions\when( 'get_comment' )->justReturn( null );
		$command = $this->command( NotesCommand::class, 'notes', new Notes() );

		$this->assertSame( '1 of 1 notes were not changed.', $this->failure( static fn() => $command->resolve( array( '999' ), array() ) ) );
	}
}
