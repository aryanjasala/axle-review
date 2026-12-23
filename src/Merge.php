<?php
/**
 * A three-way merge of two edits of the same page, block by block.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review;

defined( 'ABSPATH' ) || exit;

/**
 * Base is what the page was when the working copy was made. Live is the page
 * now, copy is the reviewed change. A top-level block only one side changed
 * goes through as that side has it. A stretch of blocks both sides changed,
 * to different results, is a conflict: the person publishing picks a side.
 *
 * Blocks are matched by a hash of the block and everything inside it, so a
 * block that moved is not a change.
 */
final class Merge {

	/**
	 * Longest list of top-level blocks (base size times the other side) worth aligning.
	 */
	private const MAX_CELLS = 1000000;

	/**
	 * Content this long, all three versions together, is worth remembering for a few minutes.
	 */
	private const CACHE_FROM = 20000;

	/**
	 * A hash of a block and its inner blocks.
	 *
	 * @param array $block Parsed block.
	 * @return string
	 */
	public static function deep_hash( array $block ): string {
		$parts = array( (string) ( $block['blockName'] ?? '' ) . ':' . Fingerprint::block_hash( $block ) );
		foreach ( (array) ( $block['innerBlocks'] ?? array() ) as $inner ) {
			$parts[] = self::deep_hash( (array) $inner );
		}

		return substr( md5( implode( '|', $parts ) ), 0, 12 );
	}

	/**
	 * The top-level blocks of some content, with empty freeform parts left out.
	 *
	 * @param string $content Post content.
	 * @return array<int, array>
	 */
	public static function top_level( string $content ): array {
		$blocks = array();
		foreach ( parse_blocks( $content ) as $block ) {
			if ( ! empty( $block['blockName'] ) || '' !== trim( $block['innerHTML'] ) ) {
				$blocks[] = $block;
			}
		}

		return $blocks;
	}

	/**
	 * Merges the content of three versions.
	 *
	 * @param string               $base    Content when the copy was made.
	 * @param string               $live    Content of the live post now.
	 * @param string               $copy    Content of the reviewed copy.
	 * @param array<string,string> $choices Conflict id (such as "block:2") => "live" or "copy".
	 * @return array{content: string, kept: int, conflicts: array<int, array{id: string, live: string, copy: string}>}|null Null when the lists are too long to align.
	 */
	public static function content( string $base, string $live, string $copy, array $choices = array() ): ?array {
		if ( strlen( $base ) + strlen( $live ) + strlen( $copy ) < self::CACHE_FROM ) {
			return self::align( $base, $live, $copy, $choices );
		}

		// A long page is aligned once, not on every editor load and every publish check.
		$key    = 'c' . md5( $base . "\0" . $live . "\0" . $copy . "\0" . (string) wp_json_encode( $choices ) );
		$cached = wp_cache_get( $key, 'axle_review_merge' );
		if ( is_array( $cached ) && array_key_exists( 'result', $cached ) ) {
			return $cached['result'];
		}

		$result = self::align( $base, $live, $copy, $choices );
		wp_cache_set( $key, array( 'result' => $result ), 'axle_review_merge', 5 * MINUTE_IN_SECONDS );

		return $result;
	}

	/**
	 * Does the work of content().
	 *
	 * @param string               $base    Content when the copy was made.
	 * @param string               $live    Content of the live post now.
	 * @param string               $copy    Content of the reviewed copy.
	 * @param array<string,string> $choices Conflict id => "live" or "copy".
	 * @return array{content: string, kept: int, conflicts: array<int, array{id: string, live: string, copy: string}>}|null
	 */
	private static function align( string $base, string $live, string $copy, array $choices ): ?array {
		$b = self::top_level( $base );
		$l = self::top_level( $live );
		$c = self::top_level( $copy );

		$bh = array_map( array( self::class, 'deep_hash' ), $b );
		$lh = array_map( array( self::class, 'deep_hash' ), $l );
		$ch = array_map( array( self::class, 'deep_hash' ), $c );

		/**
		 * Filters the largest block-list table the merge will build, base blocks
		 * times the longer of the other two lists. Past it, publishing a change
		 * falls back to replacing the live page.
		 *
		 * @param int $cells Default 1,000,000, between 10,000 and 4,000,000.
		 */
		$max_cells = max( 10000, min( 4000000, (int) apply_filters( 'axle_review_merge_max_cells', self::MAX_CELLS ) ) );
		if ( count( $bh ) * max( count( $lh ), count( $ch ), 1 ) > $max_cells ) {
			return null;
		}

		$in_live = self::lcs( $bh, $lh );
		$in_copy = self::lcs( $bh, $ch );

		// Anchors: base blocks both sides still have, in order.
		$anchors = array();
		foreach ( $in_live as $i => $j ) {
			if ( isset( $in_copy[ $i ] ) ) {
				$anchors[] = array( $i, $j, $in_copy[ $i ] );
			}
		}
		$anchors[] = array( count( $b ), count( $l ), count( $c ) );

		$out       = array();
		$kept      = 0;
		$conflicts = array();
		$last      = array( -1, -1, -1 );

		foreach ( $anchors as $anchor ) {
			$base_range = array( $last[0] + 1, $anchor[0] );
			$live_range = array( $last[1] + 1, $anchor[1] );
			$copy_range = array( $last[2] + 1, $anchor[2] );

			$base_hashes = array_slice( $bh, $base_range[0], $base_range[1] - $base_range[0] );
			$live_hashes = array_slice( $lh, $live_range[0], $live_range[1] - $live_range[0] );
			$copy_hashes = array_slice( $ch, $copy_range[0], $copy_range[1] - $copy_range[0] );

			$live_blocks = array_slice( $l, $live_range[0], $live_range[1] - $live_range[0] );
			$copy_blocks = array_slice( $c, $copy_range[0], $copy_range[1] - $copy_range[0] );

			if ( $live_hashes === $base_hashes ) {
				$out = array_merge( $out, $copy_blocks );
			} elseif ( $copy_hashes === $base_hashes || $live_hashes === $copy_hashes ) {
				if ( count( $live_blocks ) === count( $copy_blocks ) ) {
					foreach ( $live_blocks as $at => $live_block ) {
						$out[] = self::with_notes( $live_block, $copy_blocks[ $at ] );
					}
				} else {
					$out = array_merge( $out, $live_blocks );
				}
				if ( $copy_hashes === $base_hashes ) {
					$kept += max( 1, count( $live_blocks ), count( $base_hashes ) );
				}
			} elseif ( count( $base_hashes ) === count( $live_hashes ) && count( $base_hashes ) === count( $copy_hashes ) ) {
				// Blocks edited in place on both sides, side by side: decide each block on its own.
				foreach ( array_keys( $base_hashes ) as $at ) {
					if ( $live_hashes[ $at ] === $base_hashes[ $at ] || $live_hashes[ $at ] === $copy_hashes[ $at ] ) {
						$out[] = $copy_blocks[ $at ];
					} elseif ( $copy_hashes[ $at ] === $base_hashes[ $at ] ) {
						$out[] = self::with_notes( $live_blocks[ $at ], $copy_blocks[ $at ] );
						++$kept;
					} else {
						$id          = 'block:' . count( $conflicts );
						$conflicts[] = array(
							'id'   => $id,
							'live' => self::text_of( array( $live_blocks[ $at ] ) ),
							'copy' => self::text_of( array( $copy_blocks[ $at ] ) ),
						);
						$out[]       = isset( $choices[ $id ] ) && 'live' === $choices[ $id ] ? $live_blocks[ $at ] : $copy_blocks[ $at ];
					}
				}
			} else {
				$id          = 'block:' . count( $conflicts );
				$conflicts[] = array(
					'id'   => $id,
					'live' => self::text_of( $live_blocks ),
					'copy' => self::text_of( $copy_blocks ),
				);
				$pick        = isset( $choices[ $id ] ) && 'live' === $choices[ $id ] ? $live_blocks : $copy_blocks;
				$out         = array_merge( $out, $pick );
			}

			// The anchor block itself is the same on every side. The live one stays, with the Notes of both sides.
			if ( $anchor[1] < count( $l ) ) {
				$out[] = self::with_notes( $l[ $anchor[1] ], $c[ $anchor[2] ] );
			}
			$last = $anchor;
		}

		return array(
			'content'   => serialize_blocks( $out ),
			'kept'      => $kept,
			'conflicts' => $conflicts,
		);
	}

	/**
	 * A live block that also points to the Notes the copy's block has.
	 *
	 * Note IDs are not part of a block's hash, so a block both sides still have
	 * can differ in them. Inner blocks are paired by position.
	 *
	 * @param array $live Live block, kept.
	 * @param array $copy Block of the reviewed copy.
	 * @return array
	 */
	private static function with_notes( array $live, array $copy ): array {
		$from_copy = Anchor::note_ids( $copy );
		$have      = Anchor::note_ids( $live );
		$missing   = array_values( array_diff( $from_copy, $have ) );

		if ( $missing ) {
			$attrs    = isset( $live['attrs'] ) && is_array( $live['attrs'] ) ? $live['attrs'] : array();
			$metadata = isset( $attrs['metadata'] ) && is_array( $attrs['metadata'] ) ? $attrs['metadata'] : array();
			if ( $have ) {
				$metadata['noteId'] = array_merge( $have, $missing );
			} else {
				$metadata['noteId'] = $copy['attrs']['metadata']['noteId'];
			}
			$attrs['metadata'] = $metadata;
			$live['attrs']     = $attrs;
		}

		$inner_live = isset( $live['innerBlocks'] ) && is_array( $live['innerBlocks'] ) ? $live['innerBlocks'] : array();
		$inner_copy = isset( $copy['innerBlocks'] ) && is_array( $copy['innerBlocks'] ) ? $copy['innerBlocks'] : array();
		foreach ( $inner_live as $at => $inner ) {
			if ( isset( $inner_copy[ $at ] ) && is_array( $inner ) && is_array( $inner_copy[ $at ] ) && ( $inner['blockName'] ?? null ) === ( $inner_copy[ $at ]['blockName'] ?? null ) ) {
				$live['innerBlocks'][ $at ] = self::with_notes( $inner, $inner_copy[ $at ] );
			}
		}

		return $live;
	}

	/**
	 * A one-line text of some blocks, for the choice a person makes.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return string
	 */
	private static function text_of( array $blocks ): string {
		$text = array();
		foreach ( $blocks as $block ) {
			$one = Anchor::text( $block );
			if ( '' === $one ) {
				$one = Fingerprint::block_label( (string) ( $block['blockName'] ?? 'core/freeform' ) );
			}
			$text[] = $one;
		}
		$text = trim( implode( ' ', $text ) );

		return '' === $text ? '' : mb_substr( $text, 0, 300 );
	}

	/**
	 * A value both sides may have changed: title or excerpt.
	 *
	 * @param string $base   When the copy was made.
	 * @param string $live   Live now.
	 * @param string $copy   The copy.
	 * @param string $choice "live" or "copy" when it is a conflict.
	 * @return array{value: string, kept: bool, conflict: bool}
	 */
	public static function scalar( string $base, string $live, string $copy, string $choice = '' ): array {
		if ( $live === $base || $live === $copy ) {
			return array(
				'value'    => $copy,
				'kept'     => false,
				'conflict' => false,
			);
		}
		if ( $copy === $base ) {
			return array(
				'value'    => $live,
				'kept'     => true,
				'conflict' => false,
			);
		}

		return array(
			'value'    => 'live' === $choice ? $live : $copy,
			'kept'     => false,
			'conflict' => true,
		);
	}

	/**
	 * Longest common subsequence of two hash lists.
	 *
	 * @param string[] $a First list.
	 * @param string[] $b Second list.
	 * @return array<int, int> Index in $a => index in $b of the matched pairs.
	 */
	private static function lcs( array $a, array $b ): array {
		$n = count( $a );
		$m = count( $b );
		$t = array_fill( 0, $n + 1, array_fill( 0, $m + 1, 0 ) );
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			for ( $j = $m - 1; $j >= 0; $j-- ) {
				$t[ $i ][ $j ] = $a[ $i ] === $b[ $j ] ? $t[ $i + 1 ][ $j + 1 ] + 1 : max( $t[ $i + 1 ][ $j ], $t[ $i ][ $j + 1 ] );
			}
		}

		$pairs = array();
		$i     = 0;
		$j     = 0;
		while ( $i < $n && $j < $m ) {
			if ( $a[ $i ] === $b[ $j ] ) {
				$pairs[ $i ] = $j;
				++$i;
				++$j;
			} elseif ( $t[ $i + 1 ][ $j ] >= $t[ $i ][ $j + 1 ] ) {
				++$i;
			} else {
				++$j;
			}
		}

		return $pairs;
	}
}
