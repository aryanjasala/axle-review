<?php
/**
 * Tests for the three-way merge of a live page and a working copy.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Merge;
use Brain\Monkey\Functions;

/**
 * Covers Merge. Content is a list of paragraphs joined with "|".
 */
final class MergeTest extends ReviewTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'parse_blocks' )->alias(
			function ( $content ) {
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
	}

	public function test_an_edit_only_the_live_page_made_is_kept(): void {
		$result = Merge::content( 'A|B|C', 'A|B fixed|C', 'A|B|C|D' );

		$this->assertSame( 'A|B fixed|C|D', $result['content'] );
		$this->assertSame( 1, $result['kept'] );
		$this->assertSame( array(), $result['conflicts'] );
	}

	public function test_an_edit_only_the_copy_made_goes_through_and_nothing_is_kept(): void {
		$result = Merge::content( 'A|B|C', 'A|B|C', 'A|B changed|C' );

		$this->assertSame( 'A|B changed|C', $result['content'] );
		$this->assertSame( 0, $result['kept'] );
	}

	public function test_a_block_the_live_page_moved_does_not_clash_with_edits_elsewhere(): void {
		$result = Merge::content( 'A|B|C|D|E', 'C|A|B|D|E', 'A|B|C|D|E extended' );

		$this->assertSame( array(), $result['conflicts'] );
		$this->assertSame( 'C|A|B|D|E extended', $result['content'] );
	}

	public function test_both_sides_changing_the_same_block_is_a_conflict_the_choice_settles(): void {
		$open = Merge::content( 'A|B|C', 'A|B live|C', 'A|B copy|C' );
		$this->assertCount( 1, $open['conflicts'] );
		$this->assertSame( 'block:0', $open['conflicts'][0]['id'] );
		$this->assertSame( 'B live', $open['conflicts'][0]['live'] );
		$this->assertSame( 'B copy', $open['conflicts'][0]['copy'] );

		$live = Merge::content( 'A|B|C', 'A|B live|C', 'A|B copy|C', array( 'block:0' => 'live' ) );
		$this->assertSame( 'A|B live|C', $live['content'] );

		$copy = Merge::content( 'A|B|C', 'A|B live|C', 'A|B copy|C', array( 'block:0' => 'copy' ) );
		$this->assertSame( 'A|B copy|C', $copy['content'] );
	}

	public function test_edits_in_different_blocks_both_survive(): void {
		$result = Merge::content( 'A|B|C|D', 'A fixed|B|C|D', 'A|B|C|D changed' );

		$this->assertSame( 'A fixed|B|C|D changed', $result['content'] );
		$this->assertSame( array(), $result['conflicts'] );
	}

	public function test_a_block_the_live_page_deleted_stays_deleted_unless_the_copy_edited_it(): void {
		$this->assertSame( 'A|C', Merge::content( 'A|B|C', 'A|C', 'A|B|C' )['content'] );
		$this->assertCount( 1, Merge::content( 'A|B|C', 'A|C', 'A|B edited|C' )['conflicts'] );
	}

	public function test_titles_and_excerpts_merge_the_same_way(): void {
		$this->assertSame(
			array( 'value' => 'Live', 'kept' => true, 'conflict' => false ),
			Merge::scalar( 'Old', 'Live', 'Old' )
		);
		$this->assertSame( 'Copy', Merge::scalar( 'Old', 'Old', 'Copy' )['value'] );
		$this->assertTrue( Merge::scalar( 'Old', 'Live', 'Copy' )['conflict'] );
		$this->assertSame( 'Live', Merge::scalar( 'Old', 'Live', 'Copy', 'live' )['value'] );
		$this->assertSame( 'Copy', Merge::scalar( 'Old', 'Live', 'Copy', 'copy' )['value'] );
		$this->assertFalse( Merge::scalar( 'Old', 'Same', 'Same' )['conflict'] );
	}

	public function test_edits_to_neighbouring_blocks_are_decided_one_block_at_a_time(): void {
		$result = Merge::content( 'A|B|C', 'A|B live|C live', 'A|B copy|C' );

		$this->assertSame( 'block:0', $result['conflicts'][0]['id'] );
		$this->assertCount( 1, $result['conflicts'] );
		$this->assertSame( 'A|B copy|C live', $result['content'] );
		$this->assertSame( 1, $result['kept'] );

		$live = Merge::content( 'A|B|C', 'A|B live|C live', 'A|B copy|C', array( 'block:0' => 'live' ) );
		$this->assertSame( 'A|B live|C live', $live['content'] );
	}

	/**
	 * Paragraphs with Notes: "text@7" is a paragraph whose metadata.noteId is 7, "text@7,8" holds two.
	 */
	private function with_note_blocks(): void {
		Functions\when( 'parse_blocks' )->alias(
			static function ( $content ) {
				$blocks = array();
				foreach ( '' === $content ? array() : explode( '|', $content ) as $part ) {
					$bits  = explode( '@', $part );
					$attrs = array();
					if ( isset( $bits[1] ) ) {
						$ids                         = array_map( 'intval', explode( ',', $bits[1] ) );
						$attrs['metadata']['noteId'] = 1 === count( $ids ) ? $ids[0] : $ids;
					}
					$blocks[] = array(
						'blockName'    => 'core/paragraph',
						'attrs'        => $attrs,
						'innerBlocks'  => array(),
						'innerHTML'    => '<p>' . $bits[0] . '</p>',
						'innerContent' => array( '<p>' . $bits[0] . '</p>' ),
					);
				}
				return $blocks;
			}
		);
		Functions\when( 'serialize_blocks' )->alias(
			static function ( $blocks ) {
				return implode(
					'|',
					array_map(
						static function ( $block ) {
							$ids = (array) ( $block['attrs']['metadata']['noteId'] ?? array() );
							return substr( $block['innerHTML'], 3, -4 ) . ( $ids ? '@' . implode( ',', $ids ) : '' );
						},
						$blocks
					)
				);
			}
		);
	}

	public function test_a_note_on_a_block_only_the_copy_has_a_note_on_survives_a_merge_that_keeps_live_edits(): void {
		$this->with_note_blocks();

		$result = Merge::content( 'A|B|C', 'A|B|C live', 'A@7|B|C' );

		$this->assertSame( 'A@7|B|C live', $result['content'] );
	}

	public function test_notes_of_both_sides_stay_on_the_same_block(): void {
		$this->with_note_blocks();

		$result = Merge::content( 'A|B|C', 'A@3|B|C live', 'A@7|B|C' );

		$this->assertSame( 'A@3,7|B|C live', $result['content'] );
	}

	public function test_a_note_on_a_block_the_live_page_edited_stays_on_that_block(): void {
		$this->with_note_blocks();

		$result = Merge::content( 'A|B|C', 'A|B live|C', 'A|B@9|C' );

		$this->assertSame( 'A|B live@9|C', $result['content'] );
	}

	public function test_a_note_survives_when_both_sides_made_the_same_edit(): void {
		$this->with_note_blocks();

		$result = Merge::content( 'A|B|C', 'A|B live|C', 'A@4|B live|C' );

		$this->assertSame( 'A@4|B live|C', $result['content'] );
	}
}
