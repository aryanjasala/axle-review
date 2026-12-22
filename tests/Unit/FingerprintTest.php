<?php
/**
 * Tests for the post fingerprint and the block comparison.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Fingerprint;
use Brain\Monkey\Functions;

/**
 * Covers Fingerprint.
 */
final class FingerprintTest extends ReviewTestCase {

	/**
	 * The blocks parse_blocks() returns.
	 *
	 * @var array
	 */
	private array $blocks = array();

	/**
	 * Featured image ID.
	 *
	 * @var int
	 */
	private int $image = 0;

	/**
	 * Custom field values, key => list of values.
	 *
	 * @var array<string, array>
	 */
	private array $fields = array();

	protected function setUp(): void {
		parent::setUp();
		$this->blocks = $this->paragraphs( array( 'One', 'Two', 'Three' ) );
		Functions\when( 'parse_blocks' )->alias( fn() => $this->blocks );
		Functions\when( 'get_post_meta' )->alias( fn( $id = 0, $key = '', $single = false ) => '_thumbnail_id' === $key ? $this->image : ( $single ? '' : ( $this->fields[ $key ] ?? array() ) ) );
	}

	private function post( array $fields = array() ): \WP_Post {
		return new \WP_Post( array_merge( array( 'ID' => 42, 'post_title' => 'Spring menu', 'post_excerpt' => 'A short one', 'post_content' => 'x' ), $fields ) );
	}

	public function test_the_same_post_gives_the_same_hash_and_paths_follow_anchor(): void {
		$a = Fingerprint::of( $this->post() );
		$b = Fingerprint::of( $this->post() );

		$this->assertSame( $a['hash'], $b['hash'] );
		$this->assertSame( array( '0', '1', '2' ), array_map( 'strval', array_keys( $a['blocks'] ) ) );
		$this->assertStringStartsWith( 'core/paragraph|', $a['blocks'][0] );
	}

	public function test_a_note_attached_to_a_block_is_not_an_edit(): void {
		$before                               = Fingerprint::of( $this->post() )['hash'];
		$this->blocks[0]['attrs']['metadata'] = array( 'noteId' => 9 );
		$this->assertSame( $before, Fingerprint::of( $this->post() )['hash'] );

		$this->blocks[0]['attrs']['metadata'] = array( 'noteId' => array( 9, 10 ), 'name' => 'Intro' );
		$this->assertNotSame( $before, Fingerprint::of( $this->post() )['hash'], 'A renamed block is an edit.' );
	}

	public function test_an_inline_note_on_selected_text_is_not_an_edit(): void {
		$before = Fingerprint::of( $this->post() )['hash'];

		// WordPress 7.1+: a note on a selection wraps it in a marker and adds the ID to the block.
		$this->blocks[2]['innerHTML']         = '<p>T<mark class="wp-note" data-id="12">w</mark>o</p>';
		$this->blocks[2]['attrs']['metadata'] = array( 'noteId' => array( 12 ) );
		$this->assertSame( $before, Fingerprint::of( $this->post() )['hash'] );

		// Two notes, one inside the other, with the class among others.
		$this->blocks[2]['innerHTML'] = '<p><mark data-id="13" class="x wp-note">T<mark class="wp-note" data-id="12">w</mark></mark>o</p>';
		$this->assertSame( $before, Fingerprint::of( $this->post() )['hash'] );
	}

	public function test_a_highlight_that_is_not_a_note_still_counts(): void {
		$before = Fingerprint::of( $this->post() )['hash'];

		$this->blocks[2]['innerHTML'] = '<p>T<mark class="has-inline-color">w</mark>o</p>';
		$this->assertNotSame( $before, Fingerprint::of( $this->post() )['hash'] );

		$this->blocks[2]['innerHTML'] = '<p>T<mark class="wp-note-foo">w</mark>o</p>';
		$this->assertNotSame( $before, Fingerprint::of( $this->post() )['hash'] );

		// A highlight around a note keeps its own tags, and escaped text is not a tag.
		$this->assertSame( '<p><mark class="hl">Tw</mark>o</p>', Fingerprint::without_note_markers( '<p><mark class="hl">T<mark class="wp-note" data-id="4">w</mark></mark>o</p>' ) );
		$this->assertSame( '<p>&lt;mark class="wp-note"&gt;</p>', Fingerprint::without_note_markers( '<p>&lt;mark class="wp-note"&gt;</p>' ) );
	}

	public function test_text_attributes_title_excerpt_and_image_each_change_the_hash(): void {
		$base = Fingerprint::of( $this->post() )['hash'];

		$this->assertNotSame( $base, Fingerprint::of( $this->post( array( 'post_title' => 'Summer menu' ) ) )['hash'] );
		$this->assertNotSame( $base, Fingerprint::of( $this->post( array( 'post_excerpt' => 'Another' ) ) )['hash'] );

		$this->image = 12;
		$this->assertNotSame( $base, Fingerprint::of( $this->post() )['hash'] );
		$this->image = 0;

		$this->blocks[2]['attrs']['align'] = 'wide';
		$this->assertNotSame( $base, Fingerprint::of( $this->post() )['hash'] );
	}

	public function test_classic_content_is_fingerprinted_too(): void {
		$this->blocks                 = array(
			array( 'blockName' => null, 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '<p>Old classic text</p>', 'innerContent' => array() ),
		);
		$old                          = Fingerprint::of( $this->post() );
		$this->blocks[0]['innerHTML'] = '<p>New classic text</p>';
		$latest                       = Fingerprint::of( $this->post() );

		$this->assertArrayHasKey( 'f0', $old['blocks'] );
		$this->assertNotSame( $old['hash'], $latest['hash'] );
	}

	public function test_comparing_finds_changed_added_and_removed_blocks(): void {
		$old          = Fingerprint::of( $this->post() );
		$this->blocks = $this->paragraphs( array( 'One', 'Two, edited', 'Three', 'Four' ) );
		$latest       = Fingerprint::of( $this->post() );
		$diff         = Fingerprint::compare( $old, $latest );

		$this->assertFalse( $diff['same'] );
		$this->assertSame( array( '1' ), array_column( $diff['changed'], 'path' ) );
		$this->assertSame( array( '3' ), array_column( $diff['added'], 'path' ) );
		$this->assertSame( array(), $diff['removed'] );
		$this->assertSame( 2, $diff['count'] );

		$gone = Fingerprint::compare( $latest, $old );
		$this->assertSame( array( '1' ), array_column( $gone['changed'], 'path' ) );
		$this->assertSame( array( '3' ), array_column( $gone['removed'], 'path' ) );
	}

	public function test_inserting_a_block_does_not_mark_everything_below_it(): void {
		$old          = Fingerprint::of( $this->post() );
		$this->blocks = $this->paragraphs( array( 'Brand new', 'One', 'Two', 'Three' ) );
		$diff         = Fingerprint::compare( $old, Fingerprint::of( $this->post() ) );

		$this->assertSame( 1, $diff['count'] );
		$this->assertCount( 1, $diff['added'] );
		$this->assertCount( 0, $diff['removed'] );
	}

	public function test_moving_a_block_is_not_a_change_and_repeats_are_counted(): void {
		$old          = Fingerprint::of( $this->post() );
		$this->blocks = $this->paragraphs( array( 'Three', 'One', 'Two' ) );
		$this->assertSame( 0, Fingerprint::compare( $old, Fingerprint::of( $this->post() ) )['count'] );

		$this->blocks = $this->paragraphs( array( 'One', 'One' ) );
		$twice        = Fingerprint::of( $this->post() );
		$this->blocks = $this->paragraphs( array( 'One' ) );
		$once         = Fingerprint::of( $this->post() );
		$this->assertCount( 1, Fingerprint::compare( $twice, $once )['removed'] );
	}

	public function test_title_excerpt_and_image_changes_are_listed_by_name(): void {
		$old         = Fingerprint::of( $this->post() );
		$this->image = 5;
		$latest      = Fingerprint::of( $this->post( array( 'post_title' => 'New title' ) ) );
		$diff        = Fingerprint::compare( $old, $latest );

		$this->assertSame( array( 'title', 'image' ), $diff['meta'] );
		$this->assertSame( array( 'Title', 'Featured image' ), Fingerprint::meta_labels( $diff['meta'] ) );
	}

	public function test_a_stored_snapshot_is_read_back_or_refused(): void {
		$snapshot = Fingerprint::of( $this->post() );

		$this->assertSame( $snapshot, Fingerprint::decode( Fingerprint::encode( $snapshot ) ) );
		$this->assertNull( Fingerprint::decode( '' ) );
		$this->assertNull( Fingerprint::decode( '{"v":99,"hash":"x","blocks":[]}' ) );
		$this->assertNull( Fingerprint::decode( 'not json' ) );
	}

	public function test_the_matching_revision_skips_autosaves_and_needs_revisions_on(): void {
		$post = $this->post( array( 'post_content' => 'same' ) );
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'wp_revisions_to_keep' )->justReturn( -1 );
		Functions\when( 'wp_get_post_revisions' )->justReturn(
			array(
				new \WP_Post( array( 'ID' => 90, 'post_name' => '42-autosave-v1', 'post_content' => 'same' ) ),
				new \WP_Post( array( 'ID' => 80, 'post_name' => '42-revision-v1', 'post_content' => 'older' ) ),
				new \WP_Post( array( 'ID' => 70, 'post_name' => '42-revision-v1', 'post_content' => 'same' ) ),
			)
		);

		$this->assertSame( 70, Fingerprint::matching_revision( $post ) );
		$this->assertSame( 70, Fingerprint::with_revision( $post )['revision'] );
	}

	public function test_with_revisions_off_there_is_no_revision(): void {
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'wp_revisions_to_keep' )->justReturn( 0 );

		$this->assertFalse( Fingerprint::revisions_on( $this->post() ) );
		$this->assertSame( 0, Fingerprint::matching_revision( $this->post() ) );
	}

	public function test_the_old_text_comes_from_the_recorded_revision(): void {
		$revision     = new \WP_Post( array( 'ID' => 70, 'post_parent' => 42, 'post_content' => 'rev' ) );
		$this->blocks = $this->paragraphs( array( 'Old one', 'Old two' ) );
		Functions\when( 'get_post' )->justReturn( $revision );

		$text = Fingerprint::previous_text( 42, array( 'revision' => 70 ), array( '1', '9' ) );
		$this->assertSame( array( '1' => 'Old two' ), $text );
		$this->assertSame( array(), Fingerprint::previous_text( 42, array( 'revision' => 0 ), array( '1' ) ) );

		Functions\when( 'get_post' )->justReturn( new \WP_Post( array( 'ID' => 70, 'post_parent' => 99 ) ) );
		$this->assertSame( array(), Fingerprint::previous_text( 42, array( 'revision' => 70 ), array( '1' ) ), 'A revision of another post is never read.' );
	}

	public function test_a_new_slug_schedule_term_or_seo_field_is_an_edit(): void {
		$base = Fingerprint::of( $this->post( array( 'post_name' => 'spring', 'post_status' => 'draft' ) ) );

		$slug = Fingerprint::of( $this->post( array( 'post_name' => 'spring-2', 'post_status' => 'draft' ) ) );
		$this->assertFalse( Fingerprint::same( $base, $slug ) );
		$this->assertSame( array( 'slug' ), Fingerprint::compare( $base, $slug )['meta'] );

		$first = Fingerprint::of( $this->post( array( 'post_name' => 'spring', 'post_status' => 'future', 'post_date_gmt' => '2027-01-05 09:00:00' ) ) );
		$late  = Fingerprint::of( $this->post( array( 'post_name' => 'spring', 'post_status' => 'future', 'post_date_gmt' => '2027-01-06 09:00:00' ) ) );
		$this->assertSame( array( 'schedule' ), Fingerprint::compare( $first, $late )['meta'], 'Moving the date of a scheduled post is an edit.' );

		$this->fields['_yoast_wpseo_metadesc'] = array( 'Buy now' );
		$seo                                   = Fingerprint::of( $this->post( array( 'post_name' => 'spring', 'post_status' => 'draft' ) ) );
		$diff                                  = Fingerprint::compare( $base, $seo );
		$this->assertFalse( $diff['same'] );
		$this->assertSame( array( 'field:_yoast_wpseo_metadesc' ), $diff['meta'] );
		$this->assertSame( array( 'SEO description' ), Fingerprint::meta_labels( $diff['meta'] ) );
	}

	public function test_going_live_on_schedule_is_not_an_edit_and_terms_are(): void {
		$scheduled = Fingerprint::of( $this->post( array( 'post_status' => 'future', 'post_date_gmt' => '2027-01-05 09:00:00' ) ) );
		$live      = Fingerprint::of( $this->post( array( 'post_status' => 'publish' ) ) );
		$this->assertSame( array(), Fingerprint::compare( $scheduled, $live )['meta'] );

		$untagged = Fingerprint::of( $this->post() );
		Functions\when( 'get_object_taxonomies' )->justReturn( array( 'category' => (object) array( 'public' => true ), 'hidden' => (object) array( 'public' => false ) ) );
		Functions\when( 'wp_get_object_terms' )->justReturn( array( 5 ) );
		Functions\when( 'get_taxonomy' )->justReturn( (object) array( 'labels' => (object) array( 'name' => 'Categories' ) ) );
		$tagged = Fingerprint::of( $this->post() );
		$this->assertSame( array( 'category' ), array_keys( $tagged['terms'] ) );
		$this->assertSame( array( 'term:category' ), Fingerprint::compare( $untagged, $tagged )['meta'] );
		$this->assertSame( array( 'Categories' ), Fingerprint::meta_labels( array( 'term:category' ) ) );
	}

	public function test_an_approval_from_before_these_parts_were_tracked_still_matches(): void {
		$now = Fingerprint::of( $this->post( array( 'post_name' => 'spring' ) ) );
		$old = array(
			'v'      => 1,
			'hash'   => $now['lhash'],
			'title'  => $now['title'],
			'blocks' => $now['blocks'],
		);

		$this->assertTrue( Fingerprint::same( $old, $now ) );
		$this->assertTrue( Fingerprint::base_matches( $now['lhash'], $now ) );
		$this->assertFalse( Fingerprint::base_matches( '', $now ) );

		$this->blocks[1]['innerHTML'] = '<p>Changed</p>';
		$this->assertFalse( Fingerprint::same( $old, Fingerprint::of( $this->post( array( 'post_name' => 'spring' ) ) ) ) );
	}

	public function test_the_default_page_template_that_wordpress_writes_on_a_save_is_not_an_edit(): void {
		$before = Fingerprint::of( $this->post() );

		$this->fields['_wp_page_template'] = array( 'default' );
		$this->assertTrue( Fingerprint::same( $before, Fingerprint::of( $this->post() ) ) );

		$this->fields['_wp_page_template'] = array( 'landing.php' );
		$this->assertFalse( Fingerprint::same( $before, Fingerprint::of( $this->post() ) ) );
	}

	public function test_a_slug_wordpress_made_from_the_title_is_not_an_edit(): void {
		$none = Fingerprint::of( $this->post( array( 'post_title' => 'Spring menu', 'post_name' => '' ) ) );

		$this->assertTrue( Fingerprint::same( $none, Fingerprint::of( $this->post( array( 'post_title' => 'Spring menu', 'post_name' => 'spring-menu' ) ) ) ) );
		$this->assertTrue( Fingerprint::same( $none, Fingerprint::of( $this->post( array( 'post_title' => 'Spring menu', 'post_name' => 'spring-menu-2' ) ) ) ) );
		$this->assertFalse( Fingerprint::same( $none, Fingerprint::of( $this->post( array( 'post_title' => 'Spring menu', 'post_name' => 'menu' ) ) ) ) );
	}
}
