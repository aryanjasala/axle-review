<?php
/**
 * JSON, CSV and YAML output is the list and nothing else.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Changes;
use AryanX\Axle\Review\Cli\ChangeCommand;
use AryanX\Axle\Review\Cli\ReviewCommand;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/cli.php';

final class Round8CliFormatTest extends ReviewTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_post' )->justReturn(
			new \WP_Post(
				array(
					'ID'        => 9,
					'post_type' => 'post',
				)
			)
		);
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_comments' )->justReturn( array() );
		Functions\when( 'parse_blocks' )->justReturn( array() );
	}

	private function output( string $format ): string {
		$command = ( new \ReflectionClass( ReviewCommand::class ) )->newInstanceWithoutConstructor();
		ob_start();
		$command->went_live( array( '9' ), array( 'format' => $format ) );

		return (string) ob_get_clean();
	}

	public function test_a_post_with_no_kept_approval_is_an_empty_list(): void {
		$this->assertSame( "[]\n", $this->output( 'csv' ) );
		$this->assertSame( "[]\n", $this->output( 'yaml' ) );
	}

	public function test_a_change_plan_with_no_conflicts_is_an_empty_list(): void {
		$changes = ( new \ReflectionClass( Changes::class ) )->newInstanceWithoutConstructor();
		$reflect = new \ReflectionClass( ChangeCommand::class );
		$command = $reflect->newInstanceWithoutConstructor();
		$held    = $reflect->getProperty( 'changes' );
		$held->setAccessible( true );
		$held->setValue( $command, $changes );
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key = '', $single = false ) => $single ? '' : array() );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		ob_start();
		$command->plan( array( '9' ), array( 'format' => 'json' ) );

		$this->assertSame( "[]\n", (string) ob_get_clean() );
	}

	public function test_the_table_still_says_why(): void {
		$this->assertStringContainsString( 'No approval of this post kept its text.', $this->output( 'table' ) );
	}
}
