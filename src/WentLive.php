<?php
/**
 * What went live next to what was approved.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review;

defined( 'ABSPATH' ) || exit;

/**
 * Links end when a post goes live and events are pruned, so a question like
 * "did legal approve this sentence?" months later has nothing to look at.
 * This keeps two small text snapshots: the text of the post at the moment a
 * reviewer approved it (on the decision's own Note, so erasing the Note erases
 * it), and the text at the moment the post went live (on the post). Comparing
 * them shows, block by block, what shipped without sign-off.
 *
 * A snapshot holds block names, a hash, and each block's own text cut to a
 * limit. It is not a revision: it works when revisions are off or pruned.
 */
final class WentLive implements Service {

	/**
	 * Decision note meta: the post as the reviewer approved it.
	 */
	public const META_APPROVED = '_axr_approved_text';

	/**
	 * Post meta: the post as it went live.
	 */
	public const META_LIVE = '_axr_went_live';

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'transition_post_status', array( $this, 'on_status' ), 20, 3 );
	}

	/**
	 * Keeps the text of a post as it went live.
	 *
	 * @param string $to   New status.
	 * @param string $from Old status.
	 * @param mixed  $post Post.
	 */
	public function on_status( $to, $from, $post ): void {
		if ( 'publish' !== $to || 'publish' === $from || ! $post instanceof \WP_Post || ! in_array( $post->post_type, Settings::post_types(), true ) ) {
			return;
		}

		/**
		 * Filters whether the text of a post is kept as it goes live. By default
		 * only a post that had a review link is, because nothing else is compared
		 * with it.
		 *
		 * @param bool     $record Whether to keep it.
		 * @param \WP_Post $post   The post going live.
		 */
		if ( apply_filters( 'axle_review_record_went_live', ( new Links() )->has_any( (int) $post->ID ), $post ) ) {
			self::record_live( $post );
		}
	}

	/**
	 * The compact text snapshot of a post.
	 *
	 * @param \WP_Post $post Post (or the content about to be saved).
	 * @return array{t: string, at: string, b: array<int, array{0: string, 1: string, 2: string}>}
	 */
	public static function snapshot( \WP_Post $post ): array {
		/**
		 * Filters how many characters of each block's text a snapshot keeps.
		 *
		 * @param int $limit Default 400.
		 */
		$limit = max( 20, (int) apply_filters( 'axle_review_snapshot_text_limit', 400 ) );

		/**
		 * Filters how many blocks a snapshot keeps.
		 *
		 * @param int $max Default 400.
		 */
		$max = max( 10, (int) apply_filters( 'axle_review_snapshot_max_blocks', 400 ) );

		$blocks = array();
		Anchor::walk(
			parse_blocks( (string) $post->post_content ),
			static function ( array $block ) use ( &$blocks, $limit, $max ): void {
				if ( count( $blocks ) < $max ) {
					$blocks[] = array(
						(string) $block['blockName'],
						mb_substr( Anchor::text( $block ), 0, $limit ),
						Fingerprint::block_hash( $block ),
					);
				}
			}
		);

		return array(
			't'  => mb_substr( (string) $post->post_title, 0, 200 ),
			'at' => gmdate( 'Y-m-d H:i:s' ),
			'b'  => $blocks,
		);
	}

	/**
	 * Keeps what the reviewer approved on the decision's Note.
	 *
	 * @param int      $note_id Decision Note ID.
	 * @param \WP_Post $post    The post as the reviewer saw it.
	 */
	public static function record_approved( int $note_id, \WP_Post $post ): void {
		if ( $note_id > 0 ) {
			update_comment_meta( $note_id, self::META_APPROVED, wp_slash( (string) wp_json_encode( self::snapshot( $post ) ) ) );
		}
	}

	/**
	 * Keeps what went live.
	 *
	 * @param \WP_Post $post The post as it is now live.
	 */
	public static function record_live( \WP_Post $post ): void {
		update_post_meta( (int) $post->ID, self::META_LIVE, wp_slash( (string) wp_json_encode( self::snapshot( $post ) ) ) );

		/**
		 * Fires after the text of a post was kept as it went live.
		 *
		 * @param \WP_Post $post The post.
		 */
		do_action( 'axle_review_went_live_recorded', $post );
	}

	/**
	 * Reads a stored snapshot.
	 *
	 * @param mixed $stored Meta value.
	 * @return array|null
	 */
	public static function decode( $stored ): ?array {
		$data = json_decode( (string) $stored, true );

		return is_array( $data ) && isset( $data['b'] ) && is_array( $data['b'] ) ? $data : null;
	}

	/**
	 * Every approval of a post, each compared with what went live.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{live: array{at: string, source: string}, approvals: array<int, array>}
	 */
	public static function report( \WP_Post $post ): array {
		$stored = self::decode( get_post_meta( (int) $post->ID, self::META_LIVE, true ) );
		$live   = $stored ? $stored : self::snapshot( $post );

		$report = array(
			'live'      => array(
				'at'     => Links::iso( (string) $live['at'] ),
				'source' => $stored ? 'recorded' : 'now',
			),
			'approvals' => array(),
		);

		$notes = get_comments(
			array(
				'post_id'  => (int) $post->ID,
				'type'     => 'note',
				'status'   => 'all',
				'number'   => 50,
				'orderby'  => 'comment_ID',
				'order'    => 'DESC',
				'meta_key' => self::META_APPROVED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- On demand, for one post.
			)
		);

		foreach ( (array) $notes as $note ) {
			$approved = self::decode( get_comment_meta( (int) $note->comment_ID, self::META_APPROVED, true ) );
			if ( ! $approved ) {
				continue;
			}

			$rows = self::compare( $approved, $live );
			$diff = array_values( array_filter( $rows, static fn( $row ) => 'same' !== $row['state'] ) );

			$report['approvals'][] = array(
				'note'      => (int) $note->comment_ID,
				'reviewer'  => (string) $note->comment_author,
				'at'        => Links::iso( (string) $approved['at'] ),
				'same'      => ! $diff,
				'unchanged' => count( $rows ) - count( $diff ),
				'rows'      => array_slice( $diff, 0, 200 ),
			);
		}

		/**
		 * Filters the report of what went live next to what was approved.
		 *
		 * @param array    $report The report: live (when and from where) and approvals.
		 * @param \WP_Post $post   The post.
		 */
		return (array) apply_filters( 'axle_review_went_live_report', $report, $post );
	}

	/**
	 * Lines up two snapshots block by block.
	 *
	 * @param array $approved Snapshot at approval.
	 * @param array $live     Snapshot at going live.
	 * @return array<int, array{state: string, name: string, label: string, approved: string, live: string}> state is same, changed, added (live only) or removed (approved only).
	 */
	public static function compare( array $approved, array $live ): array {
		$a = array_values( (array) $approved['b'] );
		$b = array_values( (array) $live['b'] );

		$pairs = self::lcs( array_column( $a, 2 ), array_column( $b, 2 ) );

		$rows = array();
		if ( (string) ( $approved['t'] ?? '' ) !== (string) ( $live['t'] ?? '' ) ) {
			$rows[] = array(
				'state'    => 'changed',
				'name'     => 'title',
				'label'    => __( 'Title', 'axle-review' ),
				'approved' => (string) ( $approved['t'] ?? '' ),
				'live'     => (string) ( $live['t'] ?? '' ),
			);
		}

		$flush = static function ( array $gone, array $came ) use ( &$rows ): void {
			$both = min( count( $gone ), count( $came ) );
			for ( $i = 0; $i < $both; $i++ ) {
				$rows[] = self::row( 'changed', $gone[ $i ], $came[ $i ] );
			}
			foreach ( array_slice( $gone, $both ) as $entry ) {
				$rows[] = self::row( 'removed', $entry, null );
			}
			foreach ( array_slice( $came, $both ) as $entry ) {
				$rows[] = self::row( 'added', null, $entry );
			}
		};

		$from_a = 0;
		$from_b = 0;
		foreach ( $pairs as $i => $j ) {
			$flush( array_slice( $a, $from_a, $i - $from_a ), array_slice( $b, $from_b, $j - $from_b ) );
			$rows[] = self::row( 'same', $a[ $i ], $b[ $j ] );
			$from_a = $i + 1;
			$from_b = $j + 1;
		}
		$flush( array_slice( $a, $from_a ), array_slice( $b, $from_b ) );

		return $rows;
	}

	/**
	 * One row of the comparison.
	 *
	 * @param string     $state    same, changed, added or removed.
	 * @param array|null $approved Entry at approval.
	 * @param array|null $live     Entry at going live.
	 * @return array{state: string, name: string, label: string, approved: string, live: string}
	 */
	private static function row( string $state, ?array $approved, ?array $live ): array {
		$entry = $live ? $live : $approved;
		$name  = (string) ( $entry[0] ?? '' );
		$text  = static fn( ?array $entry ): string => null === $entry ? '' : ( '' !== (string) $entry[1] ? (string) $entry[1] : Fingerprint::block_label( (string) $entry[0] ) );

		return array(
			'state'    => $state,
			'name'     => $name,
			'label'    => Fingerprint::block_label( $name ),
			'approved' => $text( $approved ),
			'live'     => $text( $live ),
		);
	}

	/**
	 * Longest common subsequence of two hash lists.
	 *
	 * @param string[] $a First list.
	 * @param string[] $b Second list.
	 * @return array<int, int> Index in $a => index in $b.
	 */
	private static function lcs( array $a, array $b ): array {
		$n = count( $a );
		$m = count( $b );
		if ( $n * $m > 4000000 ) {
			return array();
		}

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
