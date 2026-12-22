<?php
/**
 * A long page is aligned once, and the table size can be lowered.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Merge;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Round 7, issue 293 (B6).
 */
final class MergeCacheTest extends ReviewTestCase {

	/**
	 * How many times the content was parsed.
	 *
	 * @var int
	 */
	private int $parsed = 0;

	/**
	 * The object cache.
	 *
	 * @var array<string, mixed>
	 */
	private array $cache = array();

	protected function setUp(): void {
		parent::setUp();
		$this->parsed = 0;
		$this->cache  = array();
		Functions\when( 'parse_blocks' )->alias(
			function ( $content ) {
				++$this->parsed;
				$blocks = array();
				foreach ( '' === $content ? array() : explode( '|', $content ) as $text ) {
					$blocks[] = array(
						'blockName'    => 'core/paragraph',
						'attrs'        => array(),
						'innerBlocks'  => array(),
						'innerHTML'    => '<p>' . $text . '</p>',
						'innerContent' => array( '<p>' . $text . '</p>' ),
					);
				}
				return $blocks;
			}
		);
		Functions\when( 'serialize_blocks' )->alias( static fn( $blocks ) => implode( '|', array_map( static fn( $block ) => substr( $block['innerHTML'], 3, -4 ), $blocks ) ) );
		Functions\when( 'wp_cache_get' )->alias( fn( $key ) => $this->cache[ $key ] ?? false );
		Functions\when( 'wp_cache_set' )->alias(
			function ( $key, $value ) {
				$this->cache[ $key ] = $value;
				return true;
			}
		);
	}

	public function test_a_long_page_is_merged_once(): void {
		$base = implode( '|', array_map( static fn( $i ) => 'Paragraph ' . $i . str_repeat( 'x', 100 ), range( 1, 200 ) ) );
		$live = str_replace( 'Paragraph 5x', 'Paragraph five x', $base );

		$first  = Merge::content( $base, $live, $base );
		$parsed = $this->parsed;
		$second = Merge::content( $base, $live, $base );

		$this->assertSame( $first, $second );
		$this->assertSame( $parsed, $this->parsed, 'The second call reads the cache.' );
	}

	public function test_the_table_limit_can_be_lowered(): void {
		$base = implode( '|', range( 1, 150 ) );
		$this->assertNotNull( Merge::content( $base, $base, $base ) );

		Filters\expectApplied( 'axle_review_merge_max_cells' )->andReturn( 10000 );
		$this->assertNull( Merge::content( $base . '|x', $base, $base ), '151 x 150 cells is over a limit of 10,000.' );
	}
}
