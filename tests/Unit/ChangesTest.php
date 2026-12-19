<?php
/**
 * Tests for working copies of live posts.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Changes;
use AryanX\Axle\Review\Gate;
use AryanX\Axle\Review\Notes;
use AryanX\Axle\Review\Settings;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Covers Changes. The block parser is replaced by JSON, so the tests cover
 * the logic; the end-to-end suite covers real markup.
 */
final class ChangesTest extends ReviewTestCase {

	/**
	 * Post meta by post ID.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $meta = array();

	/**
	 * Posts by ID.
	 *
	 * @var array<int, \WP_Post>
	 */
	private array $posts = array();

	protected function setUp(): void {
		parent::setUp();
		$this->meta  = array();
		$this->posts = array();

		Functions\when( 'parse_blocks' )->alias( static fn( $content ) => (array) json_decode( (string) $content, true ) );
		Functions\when( 'serialize_blocks' )->alias( static fn( $blocks ) => (string) wp_json_encode( $blocks ) );
		Functions\when( 'get_post_meta' )->alias( fn( $id, $key = '' ) => $this->meta[ (int) $id ][ $key ] ?? '' );
		Functions\when( 'get_post' )->alias( fn( $id ) => $this->posts[ (int) $id ] ?? null );
		Functions\when( 'get_post_types' )->justReturn( array( 'post' ) );
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'post_type_exists' )->justReturn( true );
		Functions\when( 'get_all_post_type_supports' )->justReturn( array() );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_wp_error' )->alias( static fn( $thing ) => $thing instanceof \WP_Error );
	}

	/**
	 * A post in the fake store.
	 *
	 * @param int    $id     ID.
	 * @param string $status Status.
	 * @return \WP_Post
	 */
	private function post( int $id, string $status = 'publish' ): \WP_Post {
		$this->posts[ $id ] = new \WP_Post(
			array(
				'ID'          => $id,
				'post_type'   => 'post',
				'post_status' => $status,
				'post_title'  => 'Pricing',
			)
		);

		return $this->posts[ $id ];
	}

	/**
	 * The service.
	 *
	 * @return Changes
	 */
	private function changes(): Changes {
		return new Changes( new Gate( new Settings(), new Notes() ) );
	}

	/**
	 * A paragraph block with an optional note.
	 *
	 * @param string $text Text.
	 * @param mixed  $note Note ID or array of IDs; null for none.
	 * @return array
	 */
	private function block( string $text, $note = null ): array {
		return array(
			'blockName'   => 'core/paragraph',
			'attrs'       => null === $note ? array() : array( 'metadata' => array( 'noteId' => $note ) ),
			'innerBlocks' => array(),
			'innerHTML'   => '<p>' . $text . '</p>',
		);
	}

	public function test_a_copy_starts_without_notes(): void {
		$content = (string) wp_json_encode( array( $this->block( 'One', array( 3, 4 ) ), $this->block( 'Two' ) ) );
		$clean   = json_decode( Changes::strip_note_ids( $content ), true );

		$this->assertSame( array(), $clean[0]['attrs'] );
		$this->assertSame( 'core/paragraph', $clean[0]['blockName'] );
		$this->assertSame( '<p>One</p>', $clean[0]['innerHTML'] );
	}

	public function test_stripping_keeps_other_block_metadata_and_inner_blocks(): void {
		$inner         = $this->block( 'Inner', 9 );
		$outer         = $this->block( 'Outer' );
		$outer['attrs'] = array( 'metadata' => array( 'noteId' => 8, 'name' => 'Intro' ) );
		$outer['innerBlocks'] = array( $inner );

		$clean = json_decode( Changes::strip_note_ids( (string) wp_json_encode( array( $outer ) ) ), true );

		$this->assertSame( array( 'metadata' => array( 'name' => 'Intro' ) ), $clean[0]['attrs'] );
		$this->assertSame( array(), $clean[0]['innerBlocks'][0]['attrs'] );
	}

	public function test_content_without_notes_is_left_alone(): void {
		$content = '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->';
		$this->assertSame( $content, Changes::strip_note_ids( $content ) );
	}

	public function test_notes_stay_on_blocks_that_did_not_change(): void {
		$live     = (string) wp_json_encode( array( $this->block( 'Keep me', 5 ), $this->block( 'Old price', 6 ) ) );
		$incoming = (string) wp_json_encode( array( $this->block( 'Keep me' ), $this->block( 'New price' ) ) );

		$merged = json_decode( Changes::carry_notes( $live, $incoming ), true );

		$this->assertSame( array( 5 ), $merged[0]['attrs']['metadata']['noteId'], 'WordPress 7.1 writes an array.' );
		$this->assertArrayNotHasKey( 'metadata', $merged[1]['attrs'], 'The text changed, so its note is not guessed onto the new text.' );
	}

	public function test_two_identical_blocks_each_keep_their_own_notes(): void {
		$live     = (string) wp_json_encode( array( $this->block( 'Same', 5 ), $this->block( 'Same', 6 ) ) );
		$incoming = (string) wp_json_encode( array( $this->block( 'Same' ), $this->block( 'Same' ) ) );

		$merged = json_decode( Changes::carry_notes( $live, $incoming ), true );

		$this->assertSame( array( 5 ), $merged[0]['attrs']['metadata']['noteId'], 'WordPress 7.1 writes an array.' );
		$this->assertSame( array( 6 ), $merged[1]['attrs']['metadata']['noteId'] );
	}

	public function test_a_copy_starts_without_the_markers_of_notes_on_selected_text(): void {
		$marked                 = $this->block( 'T<mark class="wp-note" data-id="7">w</mark>o', array( 7 ) );
		$marked['innerContent'] = array( $marked['innerHTML'] );
		$highlight              = $this->block( '<mark class="hl">Lit</mark>' );

		$clean = json_decode( Changes::strip_note_ids( (string) wp_json_encode( array( $marked, $highlight ) ) ), true );

		$this->assertSame( '<p>Two</p>', $clean[0]['innerHTML'] );
		$this->assertSame( array( '<p>Two</p>' ), $clean[0]['innerContent'] );
		$this->assertSame( array(), $clean[0]['attrs'] );
		$this->assertSame( '<p><mark class="hl">Lit</mark></p>', $clean[1]['innerHTML'], 'Only note markers go.' );
	}

	public function test_a_note_on_selected_text_keeps_its_marker_when_the_block_is_unchanged(): void {
		$marked                 = $this->block( 'T<mark class="wp-note" data-id="7">w</mark>o', array( 7 ) );
		$marked['innerContent'] = array( $marked['innerHTML'] );
		$same                   = $this->block( 'Two' );
		$same['innerContent']   = array( '<p>Two</p>' );
		$other                  = $this->block( 'Old', array( 8 ) );
		$other['innerHTML']     = '<p><mark class="wp-note" data-id="8">Old</mark></p>';
		$other['innerContent']  = array( $other['innerHTML'] );
		$edited                 = $this->block( 'New' );
		$edited['innerContent'] = array( '<p>New</p>' );

		$merged = json_decode( Changes::carry_notes( (string) wp_json_encode( array( $marked, $other ) ), (string) wp_json_encode( array( $same, $edited ) ) ), true );

		$this->assertSame( '<p>T<mark class="wp-note" data-id="7">w</mark>o</p>', $merged[0]['innerHTML'] );
		$this->assertSame( array( '<p>T<mark class="wp-note" data-id="7">w</mark>o</p>' ), $merged[0]['innerContent'] );
		$this->assertSame( array( 7 ), $merged[0]['attrs']['metadata']['noteId'] );
		$this->assertSame( '<p>New</p>', $merged[1]['innerHTML'], 'Changed text gets no guessed marker.' );
	}

	public function test_custom_fields_edited_on_the_live_page_are_kept_or_asked_about(): void {
		$base = array(
			'price'    => 'a',
			'seo_desc' => 'b',
			'old_key'  => 'c',
			'both'     => 'd',
			'same'     => 'e',
		);
		// After the copy was made: the live page changed seo_desc, added new_key,
		// dropped old_key, and both sides changed "both". The copy changed price.
		$live = array(
			'price'    => 'a',
			'seo_desc' => 'B',
			'new_key'  => 'n',
			'both'     => 'live',
			'same'     => 'E',
		);
		$copy = array(
			'price'    => 'A',
			'seo_desc' => 'b',
			'old_key'  => 'c',
			'both'     => 'copy',
			'same'     => 'E',
		);

		$plan = Changes::meta_plan( $base, $live, $copy );

		$this->assertSame( array( 'seo_desc', 'new_key', 'old_key' ), $plan['keep'], 'Only the live page touched these.' );
		$this->assertSame( array( 'both' ), $plan['conflicts'] );
	}

	public function test_a_copy_made_before_custom_fields_were_recorded_merges_as_before(): void {
		$plan = Changes::meta_plan( null, array( 'a' => 'x' ), array( 'a' => 'y' ) );
		$this->assertSame( array(), $plan['keep'] );
		$this->assertSame( array(), $plan['conflicts'] );
	}

	public function test_stored_content_is_written_back_without_kses_and_kses_comes_back(): void {
		$calls = array();
		Functions\when( 'has_filter' )->justReturn( 10 );
		Functions\when( 'kses_remove_filters' )->alias( static function () use ( &$calls ) {
			$calls[] = 'off';
		} );
		Functions\when( 'kses_init_filters' )->alias( static function () use ( &$calls ) {
			$calls[] = 'on';
		} );
		Functions\when( 'wp_update_post' )->alias( static function ( $postarr ) use ( &$calls ) {
			$calls[] = 'write ' . $postarr['post_content'];
			return (int) $postarr['ID'];
		} );

		$this->assertSame( 42, Changes::write_stored( array( 'ID' => 42, 'post_content' => '<iframe src="x"></iframe>' ) ) );
		$this->assertSame( array( 'off', 'write <iframe src="x"></iframe>', 'on' ), $calls );

		// A site where kses is not on for this user is left alone.
		$calls = array();
		Functions\when( 'has_filter' )->justReturn( false );
		Changes::write_stored( array( 'ID' => 42, 'post_content' => 'x' ) );
		$this->assertSame( array( 'write x' ), $calls );
	}

	public function test_content_with_no_old_notes_is_published_as_is(): void {
		$incoming = (string) wp_json_encode( array( $this->block( 'New', 12 ) ) );
		$this->assertSame( $incoming, Changes::carry_notes( (string) wp_json_encode( array( $this->block( 'Old' ) ) ), $incoming ) );
	}

	public function test_internal_meta_stays_out_of_the_copy(): void {
		foreach ( array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_trash_meta_status', '_oembed_abc', '_axr_change_of', '_axr_change_undo' ) as $key ) {
			$this->assertTrue( Changes::skips_meta( $key ), $key );
		}
		foreach ( array( '_thumbnail_id', '_wp_page_template', '_yoast_wpseo_title', 'rank_math_description', 'price' ) as $key ) {
			$this->assertFalse( Changes::skips_meta( $key ), $key );
		}
	}

	public function test_the_skip_list_is_filterable(): void {
		Filters\expectApplied( 'axle_review_change_skip_meta' )->andReturn( array( 'price', 'seo_*' ) );
		$this->assertTrue( Changes::skips_meta( 'price' ) );
		$this->assertTrue( Changes::skips_meta( 'seo_title' ) );
		$this->assertFalse( Changes::skips_meta( '_thumbnail_id' ) );
	}

	public function test_only_a_published_post_can_have_a_copy_made(): void {
		$this->post( 42, 'draft' );
		$error = $this->changes()->request( 42, 1 );

		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 'axle_review_change_status', $error->get_error_code() );
		$this->assertSame( 'axle_review_no_post', $this->changes()->request( 999, 1 )->get_error_code() );
	}

	public function test_a_copy_cannot_have_a_copy(): void {
		$this->post( 42 );
		$this->meta[42][ Changes::META_OF ] = 7;

		$this->assertSame( 'axle_review_change_type', $this->changes()->request( 42, 1 )->get_error_code() );
	}

	public function test_a_second_copy_is_refused_and_names_the_first_only_to_who_can_edit_it(): void {
		$this->post( 42 );
		$this->post( 50, 'draft' );
		$this->meta[42][ Changes::META_COPY ] = 50;
		$this->meta[50][ Changes::META_OF ]   = 42;

		$error = $this->changes()->request( 42, 1 );
		$this->assertSame( 'axle_review_change_exists', $error->get_error_code() );
		$this->assertSame( 50, $error->get_error_data()['copy'] );

		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertSame( 0, $this->changes()->request( 42, 1 )->get_error_data()['copy'] );
	}

	public function test_a_copy_is_not_published_directly(): void {
		$this->post( 50, 'draft' );
		$this->meta[50][ Changes::META_OF ] = 42;
		$this->post( 42 );

		$data = $this->changes()->hold_copy( array( 'post_status' => 'publish' ), array( 'ID' => 50 ) );
		$this->assertSame( 'draft', $data['post_status'] );
		$this->assertArrayHasKey( 'axle_review_change_notice_1', $this->transients );

		// A draft save, and a post that is not a copy, pass through.
		$this->assertSame( 'draft', $this->changes()->hold_copy( array( 'post_status' => 'draft' ), array( 'ID' => 50 ) )['post_status'] );
		$this->assertSame( 'publish', $this->changes()->hold_copy( array( 'post_status' => 'publish' ), array( 'ID' => 42 ) )['post_status'] );
	}

	public function test_a_rest_save_that_publishes_a_copy_is_refused(): void {
		$this->post( 50, 'draft' );
		$this->meta[50][ Changes::META_OF ] = 42;

		$refused = $this->changes()->rest_check( (object) array( 'ID' => 50, 'post_status' => 'publish' ), null );
		$this->assertInstanceOf( \WP_Error::class, $refused );
		$this->assertSame( Changes::ERROR_USE_MERGE, $refused->get_error_code() );
		$this->assertSame( 409, $refused->get_error_data()['status'] );

		$ok = (object) array( 'ID' => 50, 'post_status' => 'draft' );
		$this->assertSame( $ok, $this->changes()->rest_check( $ok, null ) );
	}

	public function test_get_post_with_zero_is_never_asked_for_the_live_post(): void {
		$this->post( 50, 'draft' );
		$this->assertSame( 0, Changes::original_of( 50 ) );
		$this->assertNull( Changes::live_baseline( $this->posts[50] ) );
		$this->assertFalse( Changes::can_undo( 0 ) );
	}

	public function test_the_undo_state_is_empty_without_a_record(): void {
		$this->post( 42 );
		$this->assertSame(
			array(
				'available' => false,
				'time'      => '',
				'edited'    => false,
			),
			Changes::undo_state( 42 )
		);
		$this->assertSame( 'axle_review_no_undo', $this->changes()->undo( 42, 1 )->get_error_code() );
	}

	public function test_publishing_something_that_is_not_a_copy_is_refused(): void {
		$this->post( 42 );
		$this->assertSame( 'axle_review_change_missing', $this->changes()->publish( 42, 1 )->get_error_code() );
		$this->assertSame( 'axle_review_change_missing', $this->changes()->discard( 42, 1 )->get_error_code() );
	}

	public function test_a_copy_whose_live_post_is_not_published_cannot_go_live(): void {
		$this->post( 50, 'draft' );
		$this->post( 42, 'draft' );
		$this->meta[50][ Changes::META_OF ] = 42;

		$this->assertSame( 'axle_review_change_not_live', $this->changes()->publish( 50, 1 )->get_error_code() );
	}

	/**
	 * A live post and its copy, with the text the live post had when the copy was made.
	 *
	 * @param string[] $base Paragraphs when the copy was made.
	 * @param string[] $live Paragraphs on the live post now.
	 * @param string[] $copy Paragraphs in the copy.
	 * @return array{0: \WP_Post, 1: \WP_Post} Copy, live post.
	 */
	private function pair( array $base, array $live, array $copy ): array {
		Functions\when( 'get_post_meta' )->alias( fn( $id, $key = '', $single = false ) => '' === $key ? array() : ( $this->meta[ (int) $id ][ $key ] ?? '' ) );
		Functions\when( 'maybe_unserialize' )->returnArg();

		$paragraphs = static fn( array $texts ): string => (string) wp_json_encode(
			array_map(
				static fn( $text ) => array(
					'blockName'   => 'core/paragraph',
					'attrs'       => array(),
					'innerBlocks' => array(),
					'innerHTML'   => '<p>' . $text . '</p>',
				),
				$texts
			)
		);

		$original               = $this->post( 42 );
		$original->post_content = $paragraphs( $live );
		$original->post_excerpt = '';
		$copy_post               = $this->post( 50, 'draft' );
		$copy_post->post_content = $paragraphs( $copy );
		$copy_post->post_excerpt = '';

		$this->meta[50][ Changes::META_OF ]           = 42;
		$this->meta[50][ Changes::META_BASE_CONTENT ] = (string) wp_json_encode(
			array(
				'title'   => 'Pricing',
				'excerpt' => '',
				'content' => $paragraphs( $base ),
			)
		);

		return array( $copy_post, $original );
	}

	public function test_a_live_edit_is_kept_and_asks_nothing(): void {
		list( $copy, $original ) = $this->pair( array( 'A', 'B', 'C' ), array( 'A', 'B fixed', 'C' ), array( 'A', 'B', 'C', 'D' ) );
		$plan                    = $this->changes()->plan( $copy, $original );

		$this->assertFalse( $plan['legacy'] );
		$this->assertTrue( $plan['edited'] );
		$this->assertSame( 1, $plan['kept'] );
		$this->assertSame( array(), $plan['open'] );
		$this->assertStringContainsString( 'B fixed', (string) $plan['parts']['content'] );
		$this->assertStringContainsString( '>D<', (string) $plan['parts']['content'] );
	}

	public function test_a_part_both_sides_changed_stays_open_until_a_side_is_chosen(): void {
		list( $copy, $original ) = $this->pair( array( 'A', 'B' ), array( 'A', 'B live' ), array( 'A', 'B copy' ) );

		$open = $this->changes()->plan( $copy, $original );
		$this->assertSame( array( 'block:0' ), array_column( $open['open'], 'id' ) );

		$chosen = $this->changes()->plan( $copy, $original, array( 'block:0' => 'live' ) );
		$this->assertSame( array(), $chosen['open'] );
		$this->assertStringContainsString( 'B live', (string) $chosen['parts']['content'] );
	}

	public function test_publishing_asks_with_the_conflicts_and_goes_through_once_chosen(): void {
		list( $copy, $original ) = $this->pair( array( 'A', 'B' ), array( 'A', 'B live' ), array( 'A', 'B copy' ) );
		unset( $copy, $original );

		$error = $this->changes()->publish( 50, 1 );
		$this->assertSame( 'axle_review_live_changed', $error->get_error_code() );
		$this->assertSame( 'block:0', $error->get_error_data()['conflicts'][0]['id'] );
		$this->assertFalse( $error->get_error_data()['legacy'] );
	}

	public function test_a_copy_without_a_kept_starting_text_keeps_the_replace_or_cancel_rule(): void {
		list( $copy, $original ) = $this->pair( array( 'A' ), array( 'A' ), array( 'A' ) );
		unset( $this->meta[50][ Changes::META_BASE_CONTENT ] );
		$this->meta[50][ Changes::META_BASE ] = 'older-hash';
		$plan                                 = $this->changes()->plan( $copy, $original );

		$this->assertTrue( $plan['legacy'] );
		$this->assertTrue( $plan['edited'] );
	}

	public function test_a_site_can_turn_live_edit_merging_off(): void {
		list( $copy, $original ) = $this->pair( array( 'A', 'B' ), array( 'A', 'B live' ), array( 'A', 'B' ) );
		Filters\expectApplied( 'axle_review_change_merge_live_edits' )->andReturn( false );

		$this->assertTrue( $this->changes()->plan( $copy, $original )['legacy'] );
	}
}
