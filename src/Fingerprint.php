<?php
/**
 * What a reviewer saw: a fingerprint of a post, and the blocks that differ between two.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review;

defined( 'ABSPATH' ) || exit;

/**
 * A snapshot is a small array: one hash for the whole post, a hash for the
 * title, the excerpt and the featured image, and one hash per block, keyed by
 * the block's path (the same paths Anchor uses). It holds no text, so it can
 * sit in the links table.
 *
 * Block hashes cover the block name, its attributes and its own HTML, but not
 * the Notes attached to it: attaching a reviewer's note rewrites
 * metadata.noteId, and a note on selected text (WordPress 7.1+) also wraps the
 * text in a <mark class="wp-note"> marker. Neither is an edit.
 *
 * Comparing two snapshots matches blocks by hash, so moving a block is not a
 * change, and one block inserted at the top does not mark everything below it.
 */
final class Fingerprint {

	public const VERSION = 1;

	/**
	 * The snapshot of a post as it is now.
	 *
	 * @param \WP_Post $post Post (or a candidate with the content about to be saved).
	 * @return array{v: int, hash: string, title: string, excerpt: string, image: string, blocks: array<string, string>, revision: int}
	 */
	public static function of( \WP_Post $post ): array {
		$blocks = array();
		$free   = 0;
		self::collect( parse_blocks( (string) $post->post_content ), '', $blocks, $free );

		$title   = self::short( (string) $post->post_title );
		$excerpt = self::short( (string) $post->post_excerpt );
		$image   = (string) (int) get_post_meta( (int) $post->ID, '_thumbnail_id', true );
		$legacy  = hash( 'sha256', (string) wp_json_encode( array( $title, $excerpt, $image, $blocks ) ) );

		$slug   = self::short( self::custom_slug( $post ) );
		$sched  = self::schedule_of( $post );
		$terms  = self::terms_of( $post );
		$fields = self::fields_of( $post );

		return array(
			'v'        => self::VERSION,
			'hash'     => self::combine( $legacy, $slug, $sched, $terms, $fields ),
			'lhash'    => $legacy,
			'title'    => $title,
			'excerpt'  => $excerpt,
			'image'    => $image,
			'slug'     => $slug,
			'sched'    => $sched,
			'terms'    => $terms,
			'fields'   => $fields,
			'blocks'   => $blocks,
			'revision' => 0,
		);
	}

	/**
	 * Whether a post still matches an older snapshot. A snapshot saved before
	 * slug, terms, schedule and fields were tracked has no "lhash", and is
	 * compared on what it did record.
	 *
	 * @param array|null $old    Older snapshot.
	 * @param array      $latest Snapshot of the post now.
	 * @return bool
	 */
	public static function same( ?array $old, array $latest ): bool {
		if ( ! $old ) {
			return false;
		}
		if ( isset( $old['lhash'] ) ) {
			if ( hash_equals( (string) $old['hash'], (string) $latest['hash'] ) ) {
				return true;
			}

			// Scheduling an approved draft is a step of publishing it, not an edit.
			return self::newly_scheduled( $old, $latest )
				&& hash_equals( (string) $old['hash'], self::combine( (string) $latest['lhash'], (string) ( $latest['slug'] ?? '' ), '', (array) ( $latest['terms'] ?? array() ), (array) ( $latest['fields'] ?? array() ) ) );
		}

		return hash_equals( (string) $old['hash'], (string) $latest['lhash'] );
	}

	/**
	 * Whether a post that had no schedule now has a date set.
	 *
	 * @param array $old    Stored snapshot.
	 * @param array $latest Snapshot of the post now.
	 * @return bool
	 */
	private static function newly_scheduled( array $old, array $latest ): bool {
		$now = (string) ( $latest['sched'] ?? '' );

		return '' === (string) ( $old['sched'] ?? '' ) && '' !== $now && 'live' !== $now;
	}

	/**
	 * The combined hash of a snapshot.
	 *
	 * @param string $legacy Hash of title, excerpt, image and blocks.
	 * @param string $slug   Chosen slug.
	 * @param string $sched  Schedule marker.
	 * @param array  $terms  Term hashes.
	 * @param array  $fields Field hashes.
	 * @return string
	 */
	private static function combine( string $legacy, string $slug, string $sched, array $terms, array $fields ): string {
		return hash( 'sha256', (string) wp_json_encode( array( $legacy, $slug, $sched, $terms, $fields ) ) );
	}

	/**
	 * Whether a stored base hash (from a working copy) still matches a post.
	 *
	 * @param string $stored Hash stored when the copy was made.
	 * @param array  $latest Snapshot of the live post now.
	 * @return bool
	 */
	public static function base_matches( string $stored, array $latest ): bool {
		return '' !== $stored && ( hash_equals( $stored, (string) $latest['hash'] ) || hash_equals( $stored, (string) $latest['lhash'] ) );
	}

	/**
	 * The slug of a post when someone chose it. A slug WordPress made from the
	 * title (or the same with a number added) is empty here, so the slug
	 * WordPress fills in on a save or at publishing is not an edit.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private static function custom_slug( \WP_Post $post ): string {
		$slug = (string) $post->post_name;
		$auto = sanitize_title( (string) $post->post_title );

		return '' === $slug || 1 === preg_match( '/^' . preg_quote( $auto, '/' ) . '(-\d+)?$/', $slug ) ? '' : $slug;
	}

	/**
	 * The scheduled date of a post, "live" once it is published, empty otherwise.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private static function schedule_of( \WP_Post $post ): string {
		if ( 'future' === $post->post_status ) {
			return (string) $post->post_date_gmt;
		}

		return 'publish' === $post->post_status ? 'live' : '';
	}

	/**
	 * Hash of the terms of each public taxonomy of a post.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string, string> Taxonomy => short hash. Taxonomies without terms are left out.
	 */
	private static function terms_of( \WP_Post $post ): array {
		$taxonomies = (array) get_object_taxonomies( $post->post_type, 'objects' );
		$names      = array();
		foreach ( $taxonomies as $name => $taxonomy ) {
			if ( ! empty( $taxonomy->public ) ) {
				$names[] = (string) $name;
			}
		}

		/**
		 * Filters the taxonomies whose terms an approval covers.
		 *
		 * @param string[] $names     Taxonomy names (the public ones by default).
		 * @param \WP_Post $post      The post.
		 */
		$names = (array) apply_filters( 'axle_review_fingerprint_taxonomies', $names, $post );

		$out = array();
		foreach ( array_values( array_unique( array_map( 'strval', $names ) ) ) as $name ) {
			$ids = wp_get_object_terms( (int) $post->ID, $name, array( 'fields' => 'ids' ) );
			if ( ! is_array( $ids ) || ! $ids ) {
				continue;
			}
			$ids = array_map( 'intval', $ids );
			sort( $ids );
			$out[ $name ] = self::short( implode( ',', $ids ) );
		}
		ksort( $out );

		return $out;
	}

	/**
	 * The custom fields an approval covers: the ones registered for the REST
	 * API, the page template, and the SEO title and description of the common
	 * SEO plugins.
	 *
	 * @param \WP_Post $post Post (or its post type is enough).
	 * @return string[] Meta keys.
	 */
	public static function field_keys( \WP_Post $post ): array {
		$keys = array( '_wp_page_template', '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_canonical', '_yoast_wpseo_meta-robots-noindex', 'rank_math_title', 'rank_math_description', 'rank_math_canonical_url', 'rank_math_robots' );

		if ( function_exists( 'get_registered_meta_keys' ) ) {
			foreach ( (array) get_registered_meta_keys( 'post', (string) $post->post_type ) as $key => $args ) {
				if ( ! empty( $args['show_in_rest'] ) ) {
					$keys[] = (string) $key;
				}
			}
		}

		/**
		 * Filters the custom fields an approval covers. A change to one of them after
		 * approval marks the approval "Edited since approval".
		 *
		 * @param string[] $keys Meta keys.
		 * @param \WP_Post $post The post.
		 */
		$keys = (array) apply_filters( 'axle_review_fingerprint_fields', $keys, $post );
		$keys = array_filter( array_map( 'strval', $keys ), static fn( $key ) => '' !== $key );

		return array_values( array_unique( $keys ) );
	}

	/**
	 * Short hash of each covered field that has a value.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string, string> Meta key => hash.
	 */
	private static function fields_of( \WP_Post $post ): array {
		$out = array();
		foreach ( self::field_keys( $post ) as $key ) {
			$values = get_post_meta( (int) $post->ID, $key, false );
			// WordPress writes "default" on a save when no template was ever chosen: that is no template.
			if ( ! is_array( $values ) || ! $values || ( '_wp_page_template' === $key && array( 'default' ) === $values ) ) {
				continue;
			}
			$out[ $key ] = self::short( (string) maybe_serialize( $values ) );
		}
		ksort( $out );

		return $out;
	}

	/**
	 * The snapshot, with the newest revision that holds exactly this content,
	 * so the old text can be shown later.
	 *
	 * @param \WP_Post $post Post as stored.
	 * @return array
	 */
	public static function with_revision( \WP_Post $post ): array {
		$snapshot             = self::of( $post );
		$snapshot['revision'] = self::matching_revision( $post );

		return $snapshot;
	}

	/**
	 * Whether this WordPress keeps revisions of the post.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function revisions_on( \WP_Post $post ): bool {
		if ( ! post_type_supports( $post->post_type, 'revisions' ) ) {
			return false;
		}

		return 0 !== (int) wp_revisions_to_keep( $post );
	}

	/**
	 * The newest revision (not an autosave) with the same content as the post.
	 *
	 * @param \WP_Post $post Post as stored.
	 * @return int Revision ID, 0 when there is none.
	 */
	public static function matching_revision( \WP_Post $post ): int {
		if ( ! self::revisions_on( $post ) ) {
			return 0;
		}

		$revisions = wp_get_post_revisions(
			(int) $post->ID,
			array(
				'numberposts' => 5,
				'order'       => 'DESC',
				'orderby'     => 'ID',
			)
		);

		foreach ( (array) $revisions as $revision ) {
			if ( ! $revision instanceof \WP_Post || false !== strpos( (string) $revision->post_name, '-autosave-v' ) ) {
				continue;
			}
			if ( (string) $revision->post_content === (string) $post->post_content ) {
				return (int) $revision->ID;
			}
		}

		return 0;
	}

	/**
	 * Encodes a snapshot for the database.
	 *
	 * @param array $snapshot Snapshot.
	 * @return string
	 */
	public static function encode( array $snapshot ): string {
		return (string) wp_json_encode( $snapshot );
	}

	/**
	 * Reads a stored snapshot.
	 *
	 * @param string $stored JSON from the database.
	 * @return array|null Null when empty or from an unknown version.
	 */
	public static function decode( string $stored ): ?array {
		if ( '' === $stored ) {
			return null;
		}

		$snapshot = json_decode( $stored, true );
		if ( ! is_array( $snapshot ) || self::VERSION !== (int) ( $snapshot['v'] ?? 0 ) || ! isset( $snapshot['hash'], $snapshot['blocks'] ) || ! is_array( $snapshot['blocks'] ) ) {
			return null;
		}

		return $snapshot;
	}

	/**
	 * A short hash of a string.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function short( string $text ): string {
		return substr( md5( $text ), 0, 12 );
	}

	/**
	 * The hash of one block: name, attributes without its Notes, and its own HTML.
	 *
	 * @param array $block Parsed block.
	 * @return string
	 */
	public static function block_hash( array $block ): string {
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		if ( isset( $attrs['metadata'] ) && is_array( $attrs['metadata'] ) ) {
			unset( $attrs['metadata']['noteId'] );
			if ( ! $attrs['metadata'] ) {
				unset( $attrs['metadata'] );
			}
		}
		unset( $attrs['axleRvPath'], $attrs['axleRvHash'] );
		$html = self::without_note_markers( trim( (string) ( $block['innerHTML'] ?? '' ) ) );

		return substr( md5( (string) ( $block['blockName'] ?? '' ) . '|' . wp_json_encode( $attrs ) . '|' . $html ), 0, 12 );
	}

	/**
	 * Block HTML without the markers of notes on selected text: each
	 * <mark class="wp-note"> and its own closer go, the text they wrap stays.
	 * Other <mark> tags, such as a highlight colour, stay as they are.
	 *
	 * @param string $html Block HTML.
	 * @return string
	 */
	public static function without_note_markers( string $html ): string {
		if ( false === strpos( $html, 'wp-note' ) ) {
			return $html;
		}

		// Core's own (7.1+) reads tags with the HTML API.
		if ( function_exists( 'wp_strip_inline_note_markers' ) ) {
			return (string) wp_strip_inline_note_markers( $html );
		}

		$parts = preg_split( '#(<mark\b[^>]*>|</mark\s*>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return $html;
		}

		// A stack pairs each opener with its own closer, so a highlight around a note keeps its tags.
		$out   = '';
		$stack = array();
		foreach ( $parts as $index => $part ) {
			if ( 1 === $index % 2 ) {
				if ( '</' === substr( $part, 0, 2 ) ) {
					$is_note = array_pop( $stack );
				} else {
					$is_note = self::is_note_marker( $part );
					$stack[] = $is_note;
				}
				if ( true === $is_note ) {
					continue;
				}
			}
			$out .= $part;
		}

		return $out;
	}

	/**
	 * Whether an opening <mark> tag has the wp-note class, as a whole class name.
	 *
	 * @param string $tag Opening tag.
	 * @return bool
	 */
	private static function is_note_marker( string $tag ): bool {
		if ( ! preg_match( '#\sclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))#i', $tag, $found ) ) {
			return false;
		}

		$classes = preg_split( '#\s+#', trim( $found[1] . ( $found[2] ?? '' ) . ( $found[3] ?? '' ) ) );

		return is_array( $classes ) && in_array( 'wp-note', $classes, true );
	}

	/**
	 * Adds every block to the map, depth first. Paths match Anchor's. Classic
	 * (freeform) content with text in it gets a path like "f0" that Anchor
	 * does not have, so it is listed but never outlined.
	 *
	 * @param array                     $blocks Parsed blocks.
	 * @param string                    $prefix Path of the parent.
	 * @param array<int|string, string> $map Result, path => "name|hash".
	 * @param int                       $free   Running count of freeform parts.
	 */
	private static function collect( array $blocks, string $prefix, array &$map, int &$free ): void {
		$index = 0;
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( empty( $block['blockName'] ) ) {
				if ( '' !== trim( (string) ( $block['innerHTML'] ?? '' ) ) ) {
					$map[ 'f' . $free ] = 'core/freeform|' . self::block_hash( array( 'innerHTML' => (string) $block['innerHTML'] ) );
					++$free;
				}
				continue;
			}

			$path         = '' === $prefix ? (string) $index : $prefix . '.' . $index;
			$map[ $path ] = $block['blockName'] . '|' . self::block_hash( $block );
			if ( ! empty( $block['innerBlocks'] ) ) {
				self::collect( (array) $block['innerBlocks'], $path, $map, $free );
			}
			++$index;
		}
	}

	/**
	 * What changed between an older snapshot and a newer one.
	 *
	 * @param array $old Older snapshot.
	 * @param array $latest Newer snapshot.
	 * @return array{same: bool, changed: array<int, array{path: string, name: string}>, added: array<int, array{path: string, name: string}>, removed: array<int, array{path: string, name: string}>, meta: string[], count: int}
	 */
	public static function compare( array $old, array $latest ): array {
		$result = array(
			'same'    => self::same( $old, $latest ),
			'changed' => array(),
			'added'   => array(),
			'removed' => array(),
			'meta'    => array(),
			'count'   => 0,
		);
		if ( $result['same'] ) {
			return $result;
		}

		foreach ( array( 'title', 'excerpt', 'image' ) as $key ) {
			if ( ( $old[ $key ] ?? '' ) !== ( $latest[ $key ] ?? '' ) ) {
				$result['meta'][] = $key;
			}
		}

		// Snapshots from before slug, terms, schedule and fields were tracked have none of them to compare.
		if ( isset( $old['lhash'] ) ) {
			if ( ( $old['slug'] ?? '' ) !== ( $latest['slug'] ?? '' ) ) {
				$result['meta'][] = 'slug';
			}
			// A post that went live on its own schedule is not an edit.
			if ( ( $old['sched'] ?? '' ) !== ( $latest['sched'] ?? '' ) && 'live' !== ( $latest['sched'] ?? '' ) && ! self::newly_scheduled( $old, $latest ) ) {
				$result['meta'][] = 'schedule';
			}
			foreach ( array(
				'terms'  => 'term:',
				'fields' => 'field:',
			) as $part => $prefix ) {
				$was = (array) ( $old[ $part ] ?? array() );
				$now = (array) ( $latest[ $part ] ?? array() );
				foreach ( array_unique( array_merge( array_keys( $was ), array_keys( $now ) ) ) as $key ) {
					if ( ( $was[ $key ] ?? '' ) !== ( $now[ $key ] ?? '' ) ) {
						$result['meta'][] = $prefix . $key;
					}
				}
			}
		}

		$old_blocks = (array) ( $old['blocks'] ?? array() );
		$new_blocks = (array) ( $latest['blocks'] ?? array() );

		// Hashes both sides have, counted, so a repeated block is matched as often as it repeats.
		$available = array();
		foreach ( $old_blocks as $entry ) {
			$hash               = self::entry_hash( (string) $entry );
			$available[ $hash ] = ( $available[ $hash ] ?? 0 ) + 1;
		}

		$unmatched_new = array();
		foreach ( $new_blocks as $path => $entry ) {
			$hash = self::entry_hash( (string) $entry );
			if ( ! empty( $available[ $hash ] ) ) {
				--$available[ $hash ];
				continue;
			}
			$unmatched_new[ (string) $path ] = (string) $entry;
		}

		// What is left of the old side: the entries whose hash was not matched.
		$left = $available;
		$gone = array();
		foreach ( $old_blocks as $path => $entry ) {
			$hash = self::entry_hash( (string) $entry );
			if ( ! empty( $left[ $hash ] ) ) {
				--$left[ $hash ];
				$gone[ (string) $path ] = (string) $entry;
			}
		}

		foreach ( $unmatched_new as $path => $entry ) {
			$path = (string) $path;
			$name = self::entry_name( $entry );
			if ( isset( $gone[ $path ] ) && self::entry_name( $gone[ $path ] ) === $name ) {
				$result['changed'][] = array(
					'path' => $path,
					'name' => $name,
				);
				unset( $gone[ $path ] );
			} else {
				$result['added'][] = array(
					'path' => $path,
					'name' => $name,
				);
			}
		}

		foreach ( $gone as $path => $entry ) {
			$result['removed'][] = array(
				'path' => (string) $path,
				'name' => self::entry_name( $entry ),
			);
		}

		$result['count'] = count( $result['changed'] ) + count( $result['added'] ) + count( $result['removed'] ) + count( $result['meta'] );

		return $result;
	}

	/**
	 * The hash part of a map entry.
	 *
	 * @param string $entry "name|hash".
	 * @return string
	 */
	private static function entry_hash( string $entry ): string {
		$at = strrpos( $entry, '|' );
		return false === $at ? $entry : substr( $entry, $at + 1 );
	}

	/**
	 * The block name part of a map entry.
	 *
	 * @param string $entry "name|hash".
	 * @return string
	 */
	private static function entry_name( string $entry ): string {
		$at = strrpos( $entry, '|' );
		return false === $at ? '' : substr( $entry, 0, $at );
	}

	/**
	 * A readable name for a block type, such as "Paragraph".
	 *
	 * @param string $name Block name, such as core/paragraph.
	 * @return string
	 */
	public static function block_label( string $name ): string {
		if ( 'core/freeform' === $name ) {
			return __( 'Classic content', 'axle-review' );
		}

		$type = class_exists( '\WP_Block_Type_Registry' ) ? \WP_Block_Type_Registry::get_instance()->get_registered( $name ) : null;
		if ( $type && ! empty( $type->title ) ) {
			return (string) $type->title;
		}

		$slug = false === strpos( $name, '/' ) ? $name : substr( $name, (int) strpos( $name, '/' ) + 1 );

		return ucfirst( str_replace( '-', ' ', $slug ) );
	}

	/**
	 * The labels of the title, excerpt and image parts that changed.
	 *
	 * @param string[] $keys Keys from compare().
	 * @return string[]
	 */
	public static function meta_labels( array $keys ): array {
		$fixed = array(
			'title'    => __( 'Title', 'axle-review' ),
			'excerpt'  => __( 'Excerpt', 'axle-review' ),
			'image'    => __( 'Featured image', 'axle-review' ),
			'slug'     => __( 'Link (slug)', 'axle-review' ),
			'schedule' => __( 'Publish date', 'axle-review' ),
		);
		$seo   = array(
			'_wp_page_template'                => __( 'Page template', 'axle-review' ),
			'_yoast_wpseo_title'               => __( 'SEO title', 'axle-review' ),
			'rank_math_title'                  => __( 'SEO title', 'axle-review' ),
			'_yoast_wpseo_metadesc'            => __( 'SEO description', 'axle-review' ),
			'rank_math_description'            => __( 'SEO description', 'axle-review' ),
			'_yoast_wpseo_canonical'           => __( 'Canonical URL', 'axle-review' ),
			'rank_math_canonical_url'          => __( 'Canonical URL', 'axle-review' ),
			'_yoast_wpseo_meta-robots-noindex' => __( 'Search engine visibility', 'axle-review' ),
			'rank_math_robots'                 => __( 'Search engine visibility', 'axle-review' ),
		);

		$labels = array();
		foreach ( $keys as $key ) {
			$key = (string) $key;
			if ( isset( $fixed[ $key ] ) ) {
				$label = $fixed[ $key ];
			} elseif ( 0 === strpos( $key, 'term:' ) ) {
				$taxonomy = function_exists( 'get_taxonomy' ) ? get_taxonomy( substr( $key, 5 ) ) : null;
				$label    = $taxonomy && ! empty( $taxonomy->labels->name ) ? (string) $taxonomy->labels->name : substr( $key, 5 );
			} elseif ( 0 === strpos( $key, 'field:' ) ) {
				$name = substr( $key, 6 );
				/* translators: %s: custom field name. */
				$label = $seo[ $name ] ?? sprintf( __( 'Field %s', 'axle-review' ), $name );
			} else {
				$label = $key;
			}
			$labels[] = $label;
		}

		return array_values( array_unique( $labels ) );
	}

	/**
	 * The old text of blocks, from the revision a snapshot recorded.
	 *
	 * @param int      $post_id  Post ID.
	 * @param array    $snapshot The older snapshot.
	 * @param string[] $paths    Block paths to read.
	 * @return array<string, string> Path => text. Empty when there is no revision.
	 */
	public static function previous_text( int $post_id, array $snapshot, array $paths ): array {
		$revision_id = (int) ( $snapshot['revision'] ?? 0 );
		if ( $revision_id <= 0 || ! $paths ) {
			return array();
		}

		$revision = get_post( $revision_id );
		if ( ! $revision instanceof \WP_Post || (int) $revision->post_parent !== $post_id ) {
			return array();
		}

		$blocks = parse_blocks( (string) $revision->post_content );
		$found  = array();
		foreach ( array_slice( array_values( array_unique( $paths ) ), 0, 200 ) as $path ) {
			$block = Anchor::at( $blocks, $path );
			$text  = $block ? Anchor::text( $block ) : '';
			if ( '' !== $text ) {
				$found[ $path ] = mb_substr( $text, 0, 600 );
			}
		}

		return $found;
	}
}
