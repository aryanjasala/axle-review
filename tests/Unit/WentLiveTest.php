<?php
/**
 * Tests for the comparison of what was approved with what went live.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\WentLive;
use Brain\Monkey\Functions;

/**
 * Covers WentLive.
 */
final class WentLiveTest extends ReviewTestCase {

	/**
	 * A snapshot with one paragraph entry per text; the hash is the text.
	 *
	 * @param string[] $texts Paragraph texts.
	 * @param string   $title Title.
	 * @return array
	 */
	private function snap( array $texts, string $title = 'Pricing' ): array {
		return array(
			't'  => $title,
			'at' => '2026-03-02 10:00:00',
			'b'  => array_map( static fn( $text ) => array( 'core/paragraph', $text, md5( $text ) ), $texts ),
		);
	}

	private function states( array $rows ): array {
		return array_column( $rows, 'state' );
	}

	public function test_identical_snapshots_are_all_same(): void {
		$rows = WentLive::compare( $this->snap( array( 'A', 'B' ) ), $this->snap( array( 'A', 'B' ) ) );

		$this->assertSame( array( 'same', 'same' ), $this->states( $rows ) );
	}

	public function test_a_sentence_changed_after_approval_shows_both_versions(): void {
		$rows = WentLive::compare( $this->snap( array( 'A', 'Price is 10', 'C' ) ), $this->snap( array( 'A', 'Price is 12', 'C' ) ) );

		$this->assertSame( array( 'same', 'changed', 'same' ), $this->states( $rows ) );
		$this->assertSame( 'Price is 10', $rows[1]['approved'] );
		$this->assertSame( 'Price is 12', $rows[1]['live'] );
	}

	public function test_text_that_went_live_without_being_approved_is_added_and_dropped_text_is_removed(): void {
		$rows = WentLive::compare( $this->snap( array( 'A', 'B' ) ), $this->snap( array( 'A', 'B', 'Extra claim' ) ) );
		$this->assertSame( array( 'same', 'same', 'added' ), $this->states( $rows ) );
		$this->assertSame( 'Extra claim', $rows[2]['live'] );
		$this->assertSame( '', $rows[2]['approved'] );

		$rows = WentLive::compare( $this->snap( array( 'A', 'B' ) ), $this->snap( array( 'A' ) ) );
		$this->assertSame( array( 'same', 'removed' ), $this->states( $rows ) );
		$this->assertSame( 'B', $rows[1]['approved'] );
	}

	public function test_a_new_title_is_a_row_of_its_own(): void {
		$rows = WentLive::compare( $this->snap( array( 'A' ), 'Pricing' ), $this->snap( array( 'A' ), 'Plans' ) );

		$this->assertSame( array( 'changed', 'same' ), $this->states( $rows ) );
		$this->assertSame( 'Plans', $rows[0]['live'] );
	}

	public function test_a_snapshot_keeps_block_text_cut_to_the_limit(): void {
		Functions\when( 'parse_blocks' )->justReturn(
			array(
				array(
					'blockName'   => 'core/paragraph',
					'attrs'       => array(),
					'innerBlocks' => array(),
					'innerHTML'   => '<p>' . str_repeat( 'x', 600 ) . '</p>',
				),
			)
		);

		$snapshot = WentLive::snapshot( new \WP_Post( array( 'ID' => 7, 'post_title' => 'Plans', 'post_content' => 'x' ) ) );

		$this->assertSame( 'Plans', $snapshot['t'] );
		$this->assertCount( 1, $snapshot['b'] );
		$this->assertSame( 400, strlen( $snapshot['b'][0][1] ) );
	}

	public function test_decode_ignores_junk(): void {
		$this->assertNull( WentLive::decode( '' ) );
		$this->assertNull( WentLive::decode( '{"x":1}' ) );
		$this->assertIsArray( WentLive::decode( '{"b":[]}' ) );
	}
}
