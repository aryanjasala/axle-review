<?php
/**
 * Review a change to a live page: working copies.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review;

defined( 'ABSPATH' ) || exit;

/**
 * A published post has no review links: they stop when it is published. For a
 * change to a live page, an editor asks for review of a change. That makes a
 * working copy: a draft that points to the original. Review links, the gate
 * and Notes work on the copy as on any draft. Reviewers see the copy with
 * "changed since live" marks. Publishing the change merges the copy into the
 * original: it keeps its ID, URL, slug, date, author, comments and terms, and
 * takes the copy's title, content, excerpt and meta (the featured image is
 * meta). The copy's Notes move to the original, the live version before the
 * merge is kept as Undo, and the copy is deleted.
 *
 * The service methods do not check capabilities. Callers do, per object:
 * REST routes through the can_* helpers, WP-CLI as a trusted
 * context.
 */
final class Changes implements Service {

	/**
	 * Post meta on the copy: the ID of the live post it changes.
	 */
	public const META_OF = '_axr_change_of';

	/**
	 * Post meta on the live post: the ID of its working copy.
	 */
	public const META_COPY = '_axr_change_copy';

	/**
	 * Post meta on the copy: hash of the live post when the copy was made.
	 */
	public const META_BASE = '_axr_change_base';

	/**
	 * Post meta on the copy: a hash of each custom field of the live post when
	 * the copy was made (JSON), so a merge keeps fields edited live meanwhile.
	 */
	public const META_BASE_FIELDS = '_axr_change_base_meta';

	/**
	 * Copy meta key: the title, excerpt and content the live post had when the copy was made.
	 */
	public const META_BASE_CONTENT = '_axr_change_base_content';

	/**
	 * Post meta on the live post: what Undo puts back (JSON).
	 */
	public const META_UNDO = '_axr_change_undo';

	/**
	 * Error code of a direct publish of a copy.
	 */
	public const ERROR_USE_MERGE = 'axle_review_change_use_merge';

	/**
	 * Gate.
	 *
	 * @var Gate
	 */
	private Gate $gate;

	/**
	 * Sets up working copies.
	 *
	 * @param Gate $gate Gate.
	 */
	public function __construct( Gate $gate ) {
		$this->gate = $gate;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'wp_insert_post_data', array( $this, 'hold_copy' ), 5, 2 );
		add_action( 'init', array( $this, 'rest_hooks' ), 99 );
		add_action( 'trashed_post', array( $this, 'forget_copy' ) );
		add_action( 'before_delete_post', array( $this, 'on_before_delete' ) );
		add_filter( 'display_post_states', array( $this, 'post_states' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Refuses a direct publish of a copy in REST saves (the block editor).
	 */
	public function rest_hooks(): void {
		foreach ( Settings::post_types() as $type ) {
			add_filter( 'rest_pre_insert_' . $type, array( $this, 'rest_check' ), 9, 2 );
		}
	}

	/* The two posts. */

	/**
	 * The live post a copy changes.
	 *
	 * @param int $copy_id Copy ID.
	 * @return int Post ID, 0 when the post is not a working copy or the live post is gone.
	 */
	public static function original_of( int $copy_id ): int {
		if ( $copy_id <= 0 ) {
			return 0;
		}

		$original = (int) get_post_meta( $copy_id, self::META_OF, true );

		return $original > 0 && get_post( $original ) instanceof \WP_Post ? $original : 0;
	}

	/**
	 * The working copy of a live post.
	 *
	 * @param int $original_id Live post ID.
	 * @return int Copy ID, 0 when none is open.
	 */
	public static function copy_of( int $original_id ): int {
		if ( $original_id <= 0 ) {
			return 0;
		}

		$copy = (int) get_post_meta( $original_id, self::META_COPY, true );
		if ( $copy > 0 && (int) get_post_meta( $copy, self::META_OF, true ) === $original_id && get_post( $copy ) instanceof \WP_Post ) {
			return $copy;
		}

		return 0;
	}

	/**
	 * Whether a post is a working copy (even when its live post is gone).
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_copy( int $post_id ): bool {
		return $post_id > 0 && (int) get_post_meta( $post_id, self::META_OF, true ) > 0;
	}

	/**
	 * The statuses a post can have to be changed through a copy.
	 *
	 * @return string[]
	 */
	public static function source_statuses(): array {
		/**
		 * Filters the post statuses that can be changed through a working copy.
		 *
		 * @param string[] $statuses Default publish.
		 */
		$statuses = (array) apply_filters( 'axle_review_change_source_statuses', array( 'publish' ) );

		return array_values( array_filter( array_map( 'strval', $statuses ) ) );
	}

	/**
	 * The snapshot of the live post a reviewer of the copy compares with.
	 *
	 * @param \WP_Post $copy The copy.
	 * @return array{snapshot: array, post_id: int}|null Null when the post is not a copy or its live post is gone.
	 */
	public static function live_baseline( \WP_Post $copy ): ?array {
		$original_id = self::original_of( (int) $copy->ID );
		$original    = $original_id ? get_post( $original_id ) : null;
		if ( ! $original instanceof \WP_Post ) {
			return null;
		}

		return array(
			'snapshot' => Fingerprint::with_revision( $original ),
			'post_id'  => (int) $original->ID,
		);
	}

	/* Capabilities, per object. */

	/**
	 * Whether the current user may ask for review of a change to this post.
	 *
	 * @param int $post_id Live post ID.
	 * @return bool
	 */
	public static function can_request( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! Settings::can_share( $post_id ) ) {
			return false;
		}

		$type = get_post_type_object( $post->post_type );

		return $type && current_user_can( $type->cap->create_posts );
	}

	/**
	 * Whether the current user may publish the change in this copy.
	 *
	 * @param int $copy_id Copy ID.
	 * @return bool
	 */
	public static function can_publish( int $copy_id ): bool {
		$original = self::original_of( $copy_id );
		$post     = $original ? get_post( $original ) : null;
		$type     = $post ? get_post_type_object( $post->post_type ) : null;

		return $type && current_user_can( 'edit_post', $copy_id ) && current_user_can( 'edit_post', $original ) && current_user_can( $type->cap->publish_posts );
	}

	/**
	 * Whether the current user may undo the last published change of a post.
	 *
	 * @param int $original_id Live post ID.
	 * @return bool
	 */
	public static function can_undo( int $original_id ): bool {
		$post = $original_id > 0 ? get_post( $original_id ) : null;
		$type = $post ? get_post_type_object( $post->post_type ) : null;

		return $type && current_user_can( 'edit_post', $original_id ) && current_user_can( $type->cap->publish_posts );
	}

	/* Asking for review of a change. */

	/**
	 * Makes a working copy of a live post.
	 *
	 * @param int $post_id Live post ID.
	 * @param int $user_id Who asked.
	 * @return array{copy: int, original: int}|\WP_Error
	 */
	public function request( int $post_id, int $user_id ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'axle_review_no_post', __( 'That post does not exist.', 'axle-review' ), array( 'status' => 404 ) );
		}

		if ( ! in_array( $post->post_type, Settings::post_types(), true ) || self::is_copy( $post_id ) ) {
			return new \WP_Error( 'axle_review_change_type', __( 'A change to this post cannot be sent for review.', 'axle-review' ), array( 'status' => 400 ) );
		}

		if ( ! in_array( $post->post_status, self::source_statuses(), true ) ) {
			return new \WP_Error( 'axle_review_change_status', __( 'Only a published post can have a change sent for review. Share a draft with a review link instead.', 'axle-review' ), array( 'status' => 400 ) );
		}

		$existing = self::copy_of( $post_id );
		if ( $existing ) {
			return new \WP_Error(
				'axle_review_change_exists',
				__( 'A change to this post is already in review.', 'axle-review' ),
				array(
					'status' => 409,
					'copy'   => current_user_can( 'edit_post', $existing ) ? $existing : 0,
				)
			);
		}

		$copy_id = $this->make_copy( $post, $user_id );
		if ( is_wp_error( $copy_id ) ) {
			return $copy_id;
		}

		update_post_meta( $post_id, self::META_COPY, $copy_id );

		/**
		 * Fires after a working copy was made of a live post.
		 *
		 * @param int $copy_id     The copy.
		 * @param int $original_id The live post.
		 * @param int $user_id     Who asked.
		 */
		do_action( 'axle_review_change_requested', $copy_id, $post_id, $user_id );

		return array(
			'copy'     => $copy_id,
			'original' => $post_id,
		);
	}

	/**
	 * Inserts the copy: a draft with the live post's content, excerpt and meta.
	 *
	 * @param \WP_Post $post    Live post.
	 * @param int      $user_id Author of the copy.
	 * @return int|\WP_Error
	 */
	private function make_copy( \WP_Post $post, int $user_id ) {
		$args = array(
			'post_type'      => $post->post_type,
			'post_status'    => 'draft',
			'post_title'     => $post->post_title,
			'post_content'   => self::strip_note_ids( (string) $post->post_content ),
			'post_excerpt'   => $post->post_excerpt,
			'post_author'    => $user_id > 0 ? $user_id : (int) $post->post_author,
			'post_parent'    => (int) $post->post_parent,
			'menu_order'     => (int) $post->menu_order,
			'post_password'  => $post->post_password,
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
		);

		/**
		 * Filters the fields of a new working copy before it is inserted.
		 *
		 * @param array    $args The fields for wp_insert_post().
		 * @param \WP_Post $post The live post.
		 */
		$args = (array) apply_filters( 'axle_review_change_copy_args', $args, $post );

		// The content is a copy of what is already stored on the live post, so
		// nothing new enters. Without this, a user who may not write unfiltered
		// HTML would silently lose an embed or Custom HTML block from the copy.
		$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			kses_remove_filters();
		}

		try {
			$copy_id = wp_insert_post( wp_slash( $args ), true );
		} finally {
			if ( $kses ) {
				kses_init_filters();
			}
		}

		if ( is_wp_error( $copy_id ) ) {
			return $copy_id;
		}

		$copy_id = (int) $copy_id;
		update_post_meta( $copy_id, self::META_OF, (int) $post->ID );
		update_post_meta( $copy_id, self::META_BASE, (string) Fingerprint::of( $post )['hash'] );
		update_post_meta(
			$copy_id,
			self::META_BASE_CONTENT,
			wp_slash(
				(string) wp_json_encode(
					array(
						'title'   => (string) $post->post_title,
						'excerpt' => (string) $post->post_excerpt,
						'content' => (string) $post->post_content,
					)
				)
			)
		);
		self::sync_meta( (int) $post->ID, $copy_id );
		update_post_meta( $copy_id, self::META_BASE_FIELDS, wp_slash( (string) wp_json_encode( self::meta_hashes( (int) $post->ID ) ) ) );

		// Terms go with the copy so the theme shows it as it will look. They are not merged back (see merge_terms()).
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$terms = wp_get_object_terms( (int) $post->ID, $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_array( $terms ) && $terms ) {
				wp_set_object_terms( $copy_id, array_map( 'intval', $terms ), $taxonomy );
			}
		}

		return $copy_id;
	}

	/* Publishing the change. */

	/**
	 * Merges a copy into its live post.
	 *
	 * @param int                   $copy_id   Copy ID.
	 * @param int                   $user_id   Who publishes.
	 * @param bool                  $overwrite Publish even though the live post was edited after the copy was made.
	 * @param array<string, string> $resolve Conflict id => "live" or "copy", for parts both sides changed.
	 * @return array{original: int, notes: int, undo: bool, kept: int}|\WP_Error
	 */
	public function publish( int $copy_id, int $user_id, bool $overwrite = false, array $resolve = array() ) {
		$copy        = get_post( $copy_id );
		$original_id = $copy instanceof \WP_Post ? self::original_of( $copy_id ) : 0;
		$original    = $original_id ? get_post( $original_id ) : null;
		if ( ! $copy instanceof \WP_Post || ! $original instanceof \WP_Post ) {
			return new \WP_Error( 'axle_review_change_missing', __( 'This is not a working copy of a live post.', 'axle-review' ), array( 'status' => 404 ) );
		}

		if ( ! in_array( $original->post_status, self::source_statuses(), true ) ) {
			return new \WP_Error( 'axle_review_change_not_live', __( 'The live post is no longer published, so there is nothing to change.', 'axle-review' ), array( 'status' => 409 ) );
		}

		if ( in_array( $copy->post_status, array( 'trash', 'publish', 'future' ), true ) ) {
			return new \WP_Error( 'axle_review_change_missing', __( 'This working copy cannot be published.', 'axle-review' ), array( 'status' => 409 ) );
		}

		$blocked = $this->gate->check( $copy, 'publish' );
		if ( $blocked ) {
			return $blocked;
		}

		// Edits to the live page meanwhile are kept where the copy did not touch the same part; a part both changed is asked about.
		$plan = $this->plan( $copy, $original, $overwrite ? array() : $resolve );
		if ( ! $overwrite && $plan['edited'] && ( $plan['legacy'] || $plan['open'] ) ) {
			$message = $plan['legacy']
				? __( 'The live post was edited after this copy was made. Publishing the change replaces those edits. They stay in the undo.', 'axle-review' )
				: __( 'The live page and this copy both changed some of the same parts. Choose which version to keep for each.', 'axle-review' );

			return new \WP_Error(
				'axle_review_live_changed',
				$message,
				array(
					'status'    => 409,
					'legacy'    => $plan['legacy'],
					'kept'      => $plan['kept'],
					'conflicts' => $plan['open'],
				)
			);
		}

		$lock = 'axle_review_merge_' . (int) $original->ID;
		if ( get_transient( $lock ) ) {
			return new \WP_Error( 'axle_review_change_busy', __( 'A change is being published right now. Try again in a minute.', 'axle-review' ), array( 'status' => 409 ) );
		}
		set_transient( $lock, 1, MINUTE_IN_SECONDS );

		try {
			$result = $this->merge( $copy, $original, $user_id, $overwrite ? $plan['keep_fields'] : $plan['keep'], $overwrite ? array() : $plan['parts'] );
		} finally {
			delete_transient( $lock );
		}

		if ( ! is_wp_error( $result ) ) {
			$result['kept'] = $overwrite ? 0 : (int) $plan['kept'];
			if ( $result['kept'] > 0 ) {
				/**
				 * Fires after a change went live and kept edits made to the live page meanwhile.
				 *
				 * @param int   $original_id The live post.
				 * @param int   $copy_id     The copy, now deleted.
				 * @param int   $kept        How many live edits were kept (blocks, title, excerpt, custom fields).
				 * @param array $conflicts   The parts both sides changed, with the side that was chosen for each in "choice".
				 */
				do_action( 'axle_review_change_live_edits_kept', (int) $original->ID, $copy_id, $result['kept'], array_map( static fn( $conflict ) => $conflict + array( 'choice' => (string) ( $resolve[ $conflict['id'] ] ?? 'copy' ) ), $plan['conflicts'] ) );
			}
		}

		return $result;
	}

	/**
	 * What publishing a copy would do about edits made to the live page since
	 * the copy was made: which edits are kept, and which parts both sides
	 * changed (conflicts).
	 *
	 * @param \WP_Post              $copy    Working copy.
	 * @param \WP_Post              $original Live post.
	 * @param array<string, string> $resolve Conflict id (block:N, title, excerpt, field:KEY) => "live" or "copy".
	 * @return array{legacy: bool, edited: bool, kept: int, conflicts: array, open: array, keep: string[], keep_fields: string[], parts: array}
	 */
	public function plan( \WP_Post $copy, \WP_Post $original, array $resolve = array() ): array {
		$fields = self::meta_plan( self::base_fields( (int) $copy->ID ), self::meta_hashes( (int) $original->ID ), self::meta_hashes( (int) $copy->ID ) );
		$base   = self::base_content( (int) $copy->ID );
		$latest = Fingerprint::of( $original );

		$plan = array(
			'legacy'      => false,
			'edited'      => false,
			'kept'        => count( $fields['keep'] ),
			'conflicts'   => array(),
			'open'        => array(),
			'keep'        => $fields['keep'],
			'keep_fields' => $fields['keep'],
			'parts'       => array(),
		);

		foreach ( $fields['conflicts'] as $key ) {
			$labels              = Fingerprint::meta_labels( array( 'field:' . $key ) );
			$plan['conflicts'][] = array(
				'id'    => 'field:' . $key,
				'label' => (string) ( $labels[0] ?? $key ),
				'live'  => self::field_text( (int) $original->ID, (string) $key ),
				'copy'  => self::field_text( (int) $copy->ID, (string) $key ),
			);
		}

		/**
		 * Filters whether publishing a change keeps edits made to the live page
		 * meanwhile. Return false to ask for a replace-or-cancel decision instead.
		 *
		 * @param bool     $merge    Whether to merge. Default true.
		 * @param \WP_Post $copy     The working copy.
		 * @param \WP_Post $original The live post.
		 */
		$merge = (bool) apply_filters( 'axle_review_change_merge_live_edits', true, $copy, $original );

		if ( null === $base || ! $merge ) {
			// A copy made before the starting text was kept: the old all-or-nothing check.
			$plan['legacy'] = true;
			$plan['edited'] = ! Fingerprint::base_matches( (string) get_post_meta( (int) $copy->ID, self::META_BASE, true ), $latest ) || (bool) $fields['conflicts'];
		} else {
			$content = Merge::content( $base['content'], (string) $original->post_content, (string) $copy->post_content, self::choices( $resolve, 'block:' ) );
			if ( null === $content ) {
				$plan['legacy'] = true;
				$plan['edited'] = ! Fingerprint::base_matches( (string) get_post_meta( (int) $copy->ID, self::META_BASE, true ), $latest ) || (bool) $fields['conflicts'];
			} else {
				$title   = Merge::scalar( $base['title'], (string) $original->post_title, (string) $copy->post_title, (string) ( $resolve['title'] ?? '' ) );
				$excerpt = Merge::scalar( $base['excerpt'], (string) $original->post_excerpt, (string) $copy->post_excerpt, (string) ( $resolve['excerpt'] ?? '' ) );

				foreach ( $content['conflicts'] as $conflict ) {
					$plan['conflicts'][] = array(
						'id'    => $conflict['id'],
						'label' => __( 'Text', 'axle-review' ),
						'live'  => $conflict['live'],
						'copy'  => $conflict['copy'],
					);
				}
				foreach ( array(
					'title'   => array( __( 'Title', 'axle-review' ), $title, (string) $original->post_title, (string) $copy->post_title ),
					'excerpt' => array( __( 'Excerpt', 'axle-review' ), $excerpt, (string) $original->post_excerpt, (string) $copy->post_excerpt ),
				) as $id => $row ) {
					if ( $row[1]['conflict'] ) {
						$plan['conflicts'][] = array(
							'id'    => $id,
							'label' => $row[0],
							'live'  => mb_substr( $row[2], 0, 300 ),
							'copy'  => mb_substr( $row[3], 0, 300 ),
						);
					}
				}

				$plan['kept']  += (int) $content['kept'] + (int) $title['kept'] + (int) $excerpt['kept'];
				$plan['parts']  = array(
					'content' => $content['kept'] > 0 || array_intersect( array_keys( $resolve ), array_column( $content['conflicts'], 'id' ) ) ? $content['content'] : null,
					'title'   => $title['value'],
					'excerpt' => $excerpt['value'],
				);
				$plan['edited'] = $plan['kept'] > 0 || (bool) $plan['conflicts'];
			}
		}

		// A conflict is open until the person publishing has chosen a side for it.
		foreach ( $plan['conflicts'] as $conflict ) {
			$choice = (string) ( $resolve[ $conflict['id'] ] ?? '' );
			if ( ! in_array( $choice, array( 'live', 'copy' ), true ) ) {
				$plan['open'][] = $conflict;
			} elseif ( 'live' === $choice && 0 === strpos( $conflict['id'], 'field:' ) ) {
				$plan['keep'][] = substr( $conflict['id'], 6 );
			}
		}

		/**
		 * Filters what publishing a change will do about edits made to the live page meanwhile.
		 *
		 * @param array    $plan     kept (live edits kept), conflicts, open (not yet chosen), keep (custom fields left as live) and parts.
		 * @param \WP_Post $copy     The working copy.
		 * @param \WP_Post $original The live post.
		 */
		return (array) apply_filters( 'axle_review_change_merge_plan', $plan, $copy, $original );
	}

	/**
	 * The choices for one kind of conflict.
	 *
	 * @param array<string, string> $resolve All choices.
	 * @param string                $prefix  Id prefix.
	 * @return array<string, string>
	 */
	private static function choices( array $resolve, string $prefix ): array {
		$out = array();
		foreach ( $resolve as $id => $choice ) {
			if ( 0 === strpos( (string) $id, $prefix ) && in_array( $choice, array( 'live', 'copy' ), true ) ) {
				$out[ (string) $id ] = (string) $choice;
			}
		}

		return $out;
	}

	/**
	 * The text the live post had when a copy was made.
	 *
	 * @param int $copy_id Copy ID.
	 * @return array{title: string, excerpt: string, content: string}|null Null for a copy made before it was kept.
	 */
	private static function base_content( int $copy_id ): ?array {
		$stored = json_decode( (string) get_post_meta( $copy_id, self::META_BASE_CONTENT, true ), true );
		if ( ! is_array( $stored ) || ! isset( $stored['content'] ) ) {
			return null;
		}

		return array(
			'title'   => (string) ( $stored['title'] ?? '' ),
			'excerpt' => (string) ( $stored['excerpt'] ?? '' ),
			'content' => (string) $stored['content'],
		);
	}

	/**
	 * The merge itself, after every check.
	 *
	 * @param \WP_Post $copy     Copy.
	 * @param \WP_Post $original Live post.
	 * @param int      $user_id  Who publishes.
	 * @param string[] $keep     Custom fields only the live page changed since the copy was made.
	 * @param array    $parts    content (null for the copy's own), title and excerpt, from plan(). Empty takes the copy's.
	 * @return array{original: int, notes: int, undo: bool}|\WP_Error
	 */
	private function merge( \WP_Post $copy, \WP_Post $original, int $user_id, array $keep = array(), array $parts = array() ) {
		$original_id = (int) $original->ID;
		$copy_id     = (int) $copy->ID;

		// 1. Keep the live version: a core revision, and everything a revision does not hold.
		$revision = 0;
		if ( Fingerprint::revisions_on( $original ) ) {
			$revision = Fingerprint::matching_revision( $original );
			if ( ! $revision ) {
				$saved    = _wp_put_post_revision( $original );
				$revision = is_int( $saved ) ? $saved : 0;
			}
		}
		$this->store_undo( $original, $revision );

		// 2. The content. Notes that were already on the live post stay on their blocks where the block is unchanged.
		$incoming = isset( $parts['content'] ) && is_string( $parts['content'] ) ? $parts['content'] : (string) $copy->post_content;
		$content  = self::carry_notes( (string) $original->post_content, $incoming );
		$updated  = self::write_stored(
			array(
				'ID'           => $original_id,
				'post_title'   => isset( $parts['title'] ) ? (string) $parts['title'] : $copy->post_title,
				'post_content' => $content,
				'post_excerpt' => isset( $parts['excerpt'] ) ? (string) $parts['excerpt'] : $copy->post_excerpt,
			)
		);

		if ( is_wp_error( $updated ) ) {
			delete_post_meta( $original_id, self::META_UNDO );

			return $updated;
		}

		// 3. Meta and featured image, then terms when a site asks for it.
		self::sync_meta( $copy_id, $original_id, $keep );
		$this->merge_terms( $copy, $original );

		// 4. The copy's Notes belong to the live post now.
		$moved = $this->move_notes( $copy_id, $original_id );

		$went_live = get_post( $original_id );
		if ( $went_live instanceof \WP_Post ) {
			WentLive::record_live( $went_live );
		}

		// 5. A record on the live post, then the copy goes.
		$this->log( $original_id, $user_id, $this->approved_by( $copy_id ) );
		$this->remember_after( $original_id );
		delete_post_meta( $original_id, self::META_COPY );
		delete_post_meta( $copy_id, self::META_OF );
		wp_delete_post( $copy_id, true );

		/**
		 * Fires after a working copy was merged into its live post.
		 *
		 * @param int   $original_id The live post.
		 * @param int   $copy_id     The copy, now deleted.
		 * @param int   $user_id     Who published the change.
		 * @param array $info        notes (how many moved), revision (the revision kept as undo, 0 when revisions are off).
		 */
		do_action(
			'axle_review_change_published',
			$original_id,
			$copy_id,
			$user_id,
			array(
				'notes'    => $moved,
				'revision' => $revision,
			)
		);

		return array(
			'original' => $original_id,
			'notes'    => $moved,
			'undo'     => true,
		);
	}

	/**
	 * Writes content that is already stored (the copy, or the live version kept
	 * for Undo) to a post. kses is off for this write, as when the copy was
	 * made: nothing new enters, and a user who may not write unfiltered HTML
	 * (multisite site admins, DISALLOW_UNFILTERED_HTML) would otherwise
	 * silently lose an embed, a form or a Custom HTML block.
	 *
	 * @param array $postarr Unslashed fields for wp_update_post(), with ID.
	 * @return int|\WP_Error
	 */
	public static function write_stored( array $postarr ) {
		$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			kses_remove_filters();
		}

		try {
			return wp_update_post( wp_slash( $postarr ), true );
		} finally {
			if ( $kses ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * Copies post meta from one post to another: every key except the skipped
	 * ones and the kept ones. A key the target has and the source lacks is
	 * removed, so the target ends up like the source.
	 *
	 * @param int      $from Source post.
	 * @param int      $to   Target post.
	 * @param string[] $keep Keys left as they are on the target.
	 */
	public static function sync_meta( int $from, int $to, array $keep = array() ): void {
		$source = array_diff_key( self::syncable_meta( $from ), array_flip( $keep ) );
		$target = array_diff_key( self::syncable_meta( $to ), array_flip( $keep ) );

		foreach ( array_keys( $target ) as $key ) {
			if ( ! array_key_exists( $key, $source ) ) {
				delete_post_meta( $to, $key );
			}
		}

		foreach ( $source as $key => $values ) {
			if ( ! array_key_exists( $key, $target ) || $values !== $target[ $key ] ) {
				delete_post_meta( $to, $key );
				foreach ( $values as $value ) {
					add_post_meta( $to, $key, wp_slash( $value ) );
				}
			}
		}
	}

	/**
	 * A hash of each custom field that moves between a live post and its copy.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, string> Key => hash of its values.
	 */
	public static function meta_hashes( int $post_id ): array {
		return array_map( static fn( $values ): string => md5( (string) wp_json_encode( $values ) ), self::syncable_meta( $post_id ) );
	}

	/**
	 * The custom field hashes of the live post when a copy was made.
	 *
	 * @param int $copy_id Copy ID.
	 * @return array<string, string>|null Null for a copy made before they were recorded.
	 */
	private static function base_fields( int $copy_id ): ?array {
		$stored = json_decode( (string) get_post_meta( $copy_id, self::META_BASE_FIELDS, true ), true );

		return is_array( $stored ) ? array_map( 'strval', $stored ) : null;
	}

	/**
	 * Which custom fields a merge leaves alone, and which both sides changed.
	 * A field the live page changed (or added, or removed) after the copy was
	 * made, and the copy did not, is kept. A field both changed, to different
	 * values, is a conflict.
	 *
	 * @param array<string, string>|null $base Hashes when the copy was made, null when unknown.
	 * @param array<string, string>      $live Hashes of the live post now.
	 * @param array<string, string>      $copy Hashes of the copy now.
	 * @return array{keep: string[], conflicts: string[]}
	 */
	public static function meta_plan( ?array $base, array $live, array $copy ): array {
		$plan = array(
			'keep'      => array(),
			'conflicts' => array(),
		);
		if ( null === $base ) {
			return $plan;
		}

		foreach ( array_keys( $live + $base ) as $key ) {
			$key  = (string) $key;
			$was  = $base[ $key ] ?? null;
			$now  = $live[ $key ] ?? null;
			$mine = $copy[ $key ] ?? null;
			if ( $now === $was || $mine === $now ) {
				continue;
			}
			if ( $mine === $was ) {
				$plan['keep'][] = $key;
			} else {
				$plan['conflicts'][] = $key;
			}
		}

		return $plan;
	}

	/**
	 * A post's meta that moves between a live post and its copy.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, array> Key => values.
	 */
	public static function syncable_meta( int $post_id ): array {
		$meta = array();
		foreach ( (array) get_post_meta( $post_id ) as $key => $values ) {
			if ( ! self::skips_meta( (string) $key ) ) {
				$meta[ (string) $key ] = array_map( 'maybe_unserialize', (array) $values );
			}
		}

		return $meta;
	}

	/**
	 * A custom field's value as short text, to show next to its conflict.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return string
	 */
	public static function field_text( int $post_id, string $key ): string {
		$values = array_map( 'maybe_unserialize', (array) get_post_meta( $post_id, $key, false ) );
		$parts  = array_map( static fn( $value ): string => is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ), $values );
		$text   = trim( implode( ', ', $parts ) );

		/**
		 * Filters how many characters of a custom field's value the live-edits dialog shows.
		 *
		 * @param int $length Default 120, between 20 and 1000.
		 */
		$length = max( 20, min( 1000, (int) apply_filters( 'axle_review_conflict_value_length', 120 ) ) );

		return function_exists( 'mb_strimwidth' ) ? mb_strimwidth( $text, 0, $length, '...' ) : substr( $text, 0, $length );
	}

	/**
	 * Whether a meta key stays out of the copy and the merge.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public static function skips_meta( string $key ): bool {
		$skip = array(
			'_edit_lock',
			'_edit_last',
			'_wp_old_slug',
			'_wp_old_date',
			'_wp_desired_post_slug',
			'_encloseme',
			'_pingme',
			'_edit_*',
			'_wp_trash_meta_*',
			'_oembed_*',
			'_axr_*',
		);

		/**
		 * Filters the post meta keys that are not copied to a working copy and
		 * not merged back. A key ending in * matches every key that starts the same.
		 *
		 * @param string[] $skip Keys and prefixes.
		 */
		$skip = (array) apply_filters( 'axle_review_change_skip_meta', $skip );

		foreach ( $skip as $pattern ) {
			$pattern = (string) $pattern;
			if ( '' === $pattern ) {
				continue;
			}
			if ( '*' === substr( $pattern, -1 ) ? 0 === strpos( $key, substr( $pattern, 0, -1 ) ) : $key === $pattern ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Copies terms from the copy to the live post, when a site asks for it.
	 * By default the live post keeps its own terms.
	 *
	 * @param \WP_Post $copy     Copy.
	 * @param \WP_Post $original Live post.
	 */
	private function merge_terms( \WP_Post $copy, \WP_Post $original ): void {
		/**
		 * Filters whether publishing a change also takes the copy's categories,
		 * tags and other terms. The default keeps the live post's own terms.
		 *
		 * @param bool     $merge    Default false.
		 * @param \WP_Post $copy     The copy.
		 * @param \WP_Post $original The live post.
		 */
		if ( ! apply_filters( 'axle_review_change_merge_terms', false, $copy, $original ) ) {
			return;
		}

		foreach ( get_object_taxonomies( $original->post_type ) as $taxonomy ) {
			$terms = wp_get_object_terms( (int) $copy->ID, $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_array( $terms ) ) {
				wp_set_object_terms( (int) $original->ID, array_map( 'intval', $terms ), $taxonomy );
			}
		}
	}

	/**
	 * Moves every Note of the copy (threads, replies, resolved ones) and their reactions to the live post.
	 *
	 * @param int $copy_id     Copy.
	 * @param int $original_id Live post.
	 * @return int Notes moved.
	 */
	private function move_notes( int $copy_id, int $original_id ): int {
		global $wpdb;

		$notes = get_comments(
			array(
				'post_id' => $copy_id,
				'type'    => 'note',
				'status'  => 'all',
				'fields'  => 'ids',
				'number'  => 0,
			)
		);
		if ( ! $notes ) {
			return 0;
		}

		// Emoji reactions on notes (WordPress 7.2) are comments of their own type; they go with their notes.
		$reactions = get_comments(
			array(
				'post_id' => $copy_id,
				'type'    => 'reaction',
				'status'  => 'all',
				'fields'  => 'ids',
				'number'  => 0,
			)
		);
		$ids       = array_merge( (array) $notes, (array) $reactions );

		foreach ( array_chunk( array_map( 'intval', $ids ), 200 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Moving comment rows between two posts; the cache is cleared right after.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET comment_post_ID = %d WHERE comment_ID IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->comments, $original_id ), $chunk ) ) );
			clean_comment_cache( $chunk );
		}

		Notes::flush();

		return count( $notes );
	}

	/**
	 * How many reviewers approved the copy (their names are not copied, so
	 * erasing a reviewer's data stays complete).
	 *
	 * @param int $copy_id Copy.
	 * @return int
	 */
	private function approved_by( int $copy_id ): int {
		$links    = new Links();
		$approved = 0;
		foreach ( $links->for_post( $copy_id ) as $link ) {
			if ( 'approved' === $link['decision'] && 'revoked' !== $link['status'] ) {
				++$approved;
			}
		}

		return $approved;
	}

	/**
	 * Writes a resolved note on the live post saying the change went live.
	 *
	 * @param int $post_id  Live post.
	 * @param int $user_id  Who published.
	 * @param int $approved Reviewers who approved.
	 */
	private function log( int $post_id, int $user_id, int $approved ): void {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		$text = $approved > 0
			? sprintf(
				/* translators: %d: number of reviewers who approved. */
				_n( 'Published a reviewed change. %d reviewer approved it.', 'Published a reviewed change. %d reviewers approved it.', $approved, 'axle-review' ),
				$approved
			)
			: __( 'Published a reviewed change.', 'axle-review' );

		$id = wp_insert_comment(
			wp_slash(
				array(
					'comment_post_ID'      => $post_id,
					'comment_type'         => 'note',
					'comment_approved'     => 1,
					'comment_parent'       => 0,
					'user_id'              => $user ? (int) $user->ID : 0,
					'comment_author'       => $user ? $user->display_name : __( 'WP-CLI', 'axle-review' ),
					'comment_author_email' => $user ? $user->user_email : '',
					'comment_content'      => esc_html( $text ),
				)
			)
		);
		if ( $id ) {
			Notes::flush();
		}
	}

	/* Undo. */

	/**
	 * Saves what Undo puts back: title, content, excerpt and meta of the live post.
	 *
	 * @param \WP_Post $original Live post, before the merge.
	 * @param int      $revision Core revision of it, 0 when revisions are off.
	 */
	private function store_undo( \WP_Post $original, int $revision ): void {
		$record = array(
			'time'     => time(),
			'revision' => $revision,
			'title'    => (string) $original->post_title,
			'content'  => (string) $original->post_content,
			'excerpt'  => (string) $original->post_excerpt,
			'meta'     => self::syncable_meta( (int) $original->ID ),
			'after'    => '',
		);

		update_post_meta( (int) $original->ID, self::META_UNDO, wp_slash( (string) wp_json_encode( $record ) ) );
	}

	/**
	 * Remembers the live post's hash after the merge, so Undo can tell when it was edited since.
	 *
	 * @param int $post_id Live post.
	 */
	private function remember_after( int $post_id ): void {
		$record = self::undo_record( $post_id );
		$post   = get_post( $post_id );
		if ( ! $record || ! $post instanceof \WP_Post ) {
			return;
		}

		$record['after'] = (string) Fingerprint::of( $post )['hash'];
		update_post_meta( $post_id, self::META_UNDO, wp_slash( (string) wp_json_encode( $record ) ) );
	}

	/**
	 * The undo record of a live post.
	 *
	 * @param int $post_id Live post.
	 * @return array|null
	 */
	public static function undo_record( int $post_id ): ?array {
		$raw    = (string) get_post_meta( $post_id, self::META_UNDO, true );
		$record = '' === $raw ? null : json_decode( $raw, true );

		return is_array( $record ) && isset( $record['content'], $record['title'] ) ? $record : null;
	}

	/**
	 * What the undo of a post looks like, for screens.
	 *
	 * @param int $post_id Live post.
	 * @return array{available: bool, time: string, edited: bool}
	 */
	public static function undo_state( int $post_id ): array {
		$record = self::undo_record( $post_id );
		$post   = get_post( $post_id );
		if ( ! $record || ! $post instanceof \WP_Post ) {
			return array(
				'available' => false,
				'time'      => '',
				'edited'    => false,
			);
		}

		return array(
			'available' => true,
			'time'      => gmdate( 'c', (int) $record['time'] ),
			'edited'    => '' !== (string) $record['after'] && (string) Fingerprint::of( $post )['hash'] !== (string) $record['after'],
		);
	}

	/**
	 * Puts the live post back to how it was before the last published change.
	 *
	 * @param int  $post_id   Live post.
	 * @param int  $user_id   Who undoes it.
	 * @param bool $overwrite Undo even though the post was edited after the change.
	 * @return true|\WP_Error
	 */
	public function undo( int $post_id, int $user_id, bool $overwrite = false ) {
		$post   = get_post( $post_id );
		$record = self::undo_record( $post_id );
		if ( ! $post instanceof \WP_Post || ! $record ) {
			return new \WP_Error( 'axle_review_no_undo', __( 'There is no published change to undo on this post.', 'axle-review' ), array( 'status' => 404 ) );
		}

		$state = self::undo_state( $post_id );
		if ( $state['edited'] && ! $overwrite ) {
			return new \WP_Error( 'axle_review_undo_edited', __( 'The post was edited after the change went live. Undoing the change also removes those edits.', 'axle-review' ), array( 'status' => 409 ) );
		}

		$updated = self::write_stored(
			array(
				'ID'           => $post_id,
				'post_title'   => (string) $record['title'],
				'post_content' => (string) $record['content'],
				'post_excerpt' => (string) $record['excerpt'],
			)
		);
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		$source = array();
		foreach ( (array) ( $record['meta'] ?? array() ) as $key => $values ) {
			$source[ (string) $key ] = (array) $values;
		}
		self::restore_meta( $post_id, $source );

		delete_post_meta( $post_id, self::META_UNDO );

		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		$id   = wp_insert_comment(
			wp_slash(
				array(
					'comment_post_ID'      => $post_id,
					'comment_type'         => 'note',
					'comment_approved'     => 1,
					'comment_parent'       => 0,
					'user_id'              => $user ? (int) $user->ID : 0,
					'comment_author'       => $user ? $user->display_name : __( 'WP-CLI', 'axle-review' ),
					'comment_author_email' => $user ? $user->user_email : '',
					'comment_content'      => esc_html__( 'Undid the last published change.', 'axle-review' ),
				)
			)
		);
		if ( $id ) {
			Notes::flush();
		}

		/**
		 * Fires after the last published change of a post was undone.
		 *
		 * @param int $post_id The live post.
		 * @param int $user_id Who undid it.
		 */
		do_action( 'axle_review_change_undone', $post_id, $user_id );

		return true;
	}

	/**
	 * Sets a post's syncable meta to exactly the given values.
	 *
	 * @param int                  $post_id Post.
	 * @param array<string, array> $source  Key => values.
	 */
	private static function restore_meta( int $post_id, array $source ): void {
		foreach ( array_keys( self::syncable_meta( $post_id ) ) as $key ) {
			if ( ! array_key_exists( $key, $source ) ) {
				delete_post_meta( $post_id, $key );
			}
		}

		foreach ( $source as $key => $values ) {
			if ( self::skips_meta( $key ) ) {
				continue;
			}
			delete_post_meta( $post_id, $key );
			foreach ( $values as $value ) {
				add_post_meta( $post_id, $key, wp_slash( $value ) );
			}
		}
	}

	/* Discarding. */

	/**
	 * Deletes a working copy and its review links. The live post is not touched.
	 *
	 * @param int $copy_id Copy.
	 * @param int $user_id Who discards it.
	 * @return true|\WP_Error
	 */
	public function discard( int $copy_id, int $user_id ) {
		$copy = get_post( $copy_id );
		if ( ! $copy instanceof \WP_Post || ! self::is_copy( $copy_id ) ) {
			return new \WP_Error( 'axle_review_change_missing', __( 'This is not a working copy of a live post.', 'axle-review' ), array( 'status' => 404 ) );
		}

		$original_id = (int) get_post_meta( $copy_id, self::META_OF, true );
		if ( $original_id && (int) get_post_meta( $original_id, self::META_COPY, true ) === $copy_id ) {
			delete_post_meta( $original_id, self::META_COPY );
		}

		wp_delete_post( $copy_id, true );

		/**
		 * Fires after a working copy was discarded without publishing it.
		 *
		 * @param int $copy_id     The copy, now deleted.
		 * @param int $original_id The live post.
		 * @param int $user_id     Who discarded it.
		 */
		do_action( 'axle_review_change_discarded', $copy_id, $original_id, $user_id );

		return true;
	}

	/* State, for screens. */

	/**
	 * What a screen needs to know about a post's changes. Titles and links are
	 * only given for posts the current user may edit.
	 *
	 * @param \WP_Post $post The post being edited.
	 * @return array
	 */
	public function state( \WP_Post $post ): array {
		$id    = (int) $post->ID;
		$state = array(
			'role'        => 'none',
			'canRequest'  => false,
			'canPublish'  => false,
			'canUndo'     => false,
			'copy'        => null,
			'original'    => null,
			'liveChanged' => false,
			'liveEdits'   => array(
				'legacy'    => false,
				'kept'      => 0,
				'conflicts' => array(),
			),
			'undo'        => self::undo_state( $id ),
		);

		if ( self::is_copy( $id ) ) {
			$state['role']       = 'copy';
			$original_id         = self::original_of( $id );
			$original            = $original_id ? get_post( $original_id ) : null;
			$state['canPublish'] = $original instanceof \WP_Post && self::can_publish( $id );
			if ( $original instanceof \WP_Post ) {
				$may                  = current_user_can( 'edit_post', $original_id );
				$state['original']    = array(
					'id'      => $original_id,
					'status'  => $original->post_status,
					'title'   => $may ? get_the_title( $original ) : '',
					'url'     => 'publish' === $original->post_status ? get_permalink( $original ) : '',
					'editUrl' => $may ? (string) get_edit_post_link( $original_id, 'raw' ) : '',
				);
				$copy_post            = get_post( $id );
				$plan                 = $copy_post instanceof \WP_Post ? $this->plan( $copy_post, $original ) : array();
				$state['liveChanged'] = ! empty( $plan['edited'] );
				$state['liveEdits']   = array(
					'legacy'    => ! empty( $plan['legacy'] ),
					'kept'      => (int) ( $plan['kept'] ?? 0 ),
					'conflicts' => array_values( (array) ( $plan['conflicts'] ?? array() ) ),
				);
			}

			return $state;
		}

		$state['canUndo'] = $state['undo']['available'] && self::can_undo( $id );
		if ( ! $state['canUndo'] ) {
			$state['undo'] = array(
				'available' => false,
				'time'      => '',
				'edited'    => false,
			);
		}

		if ( in_array( $post->post_status, self::source_statuses(), true ) && in_array( $post->post_type, Settings::post_types(), true ) ) {
			$state['role']       = 'original';
			$state['canRequest'] = self::can_request( $id );
			$copy_id             = self::copy_of( $id );
			if ( $copy_id && current_user_can( 'edit_post', $copy_id ) ) {
				$state['copy'] = array(
					'id'      => $copy_id,
					'status'  => get_post_status( $copy_id ),
					'editUrl' => (string) get_edit_post_link( $copy_id, 'raw' ),
				);
			} elseif ( $copy_id ) {
				$state['copy'] = array(
					'id'      => 0,
					'status'  => '',
					'editUrl' => '',
				);
			}
		}

		return $state;
	}

	/* Hooks. */

	/**
	 * Keeps a copy from being published directly: the change goes live only by merging.
	 *
	 * @param mixed $data    Slashed post data.
	 * @param mixed $postarr Raw post array.
	 * @return array
	 */
	public function hold_copy( $data, $postarr ): array {
		$data = (array) $data;
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return $data;
		}

		$post_id = (int) ( ( (array) $postarr )['ID'] ?? 0 );
		if ( ! $post_id || ! self::is_copy( $post_id ) || ! in_array( (string) ( $data['post_status'] ?? '' ), array( 'publish', 'future' ), true ) ) {
			return $data;
		}

		$data['post_status'] = 'draft';
		if ( get_current_user_id() ) {
			set_transient(
				'axle_review_change_notice_' . get_current_user_id(),
				array(
					'message' => self::use_merge_message(),
					'post'    => $post_id,
				),
				MINUTE_IN_SECONDS
			);
		}

		return $data;
	}

	/**
	 * Refuses a REST save that would publish a copy.
	 *
	 * @param \stdClass|\WP_Error $prepared Prepared post.
	 * @param \WP_REST_Request    $request  Request.
	 * @return \stdClass|\WP_Error
	 */
	public function rest_check( $prepared, $request ) {
		unset( $request );
		if ( is_wp_error( $prepared ) || empty( $prepared->ID ) || empty( $prepared->post_status ) ) {
			return $prepared;
		}

		if ( self::is_copy( (int) $prepared->ID ) && in_array( (string) $prepared->post_status, array( 'publish', 'future' ), true ) ) {
			return new \WP_Error( self::ERROR_USE_MERGE, self::use_merge_message(), array( 'status' => 409 ) );
		}

		return $prepared;
	}

	/**
	 * The message when someone publishes a copy directly.
	 *
	 * @return string
	 */
	public static function use_merge_message(): string {
		$message = __( 'This is a working copy of a live post. Open Share for review and choose Publish the change to put it live.', 'axle-review' );

		/**
		 * Filters the message shown when someone tries to publish a working copy directly.
		 *
		 * @param string $message Message.
		 */
		$filtered = (string) apply_filters( 'axle_review_change_use_merge_message', $message );

		return '' !== trim( $filtered ) ? $filtered : $message;
	}

	/**
	 * Tells a classic-editor, Quick Edit or Bulk Edit user why the copy was not
	 * published, on the screen the save came from.
	 */
	public function notice(): void {
		Gate::held_notice( 'axle_review_change_notice_' . get_current_user_id() );
	}

	/**
	 * A trashed copy no longer counts as the open change of its live post.
	 *
	 * @param int $post_id Post ID.
	 */
	public function forget_copy( $post_id ): void {
		$original = (int) get_post_meta( (int) $post_id, self::META_OF, true );
		if ( $original && (int) get_post_meta( $original, self::META_COPY, true ) === (int) $post_id ) {
			delete_post_meta( $original, self::META_COPY );
		}
	}

	/**
	 * Before a post is deleted for good: a copy clears its live post's pointer;
	 * a live post takes its open copy with it.
	 *
	 * @param int $post_id Post ID.
	 */
	public function on_before_delete( $post_id ): void {
		$post_id = (int) $post_id;
		$this->forget_copy( $post_id );

		$copy = (int) get_post_meta( $post_id, self::META_COPY, true );
		if ( $copy && (int) get_post_meta( $copy, self::META_OF, true ) === $post_id ) {
			delete_post_meta( $post_id, self::META_COPY );
			wp_delete_post( $copy, true );
		}
	}

	/**
	 * Marks both posts in the posts list.
	 *
	 * @param array    $states Post states.
	 * @param \WP_Post $post   Post.
	 * @return array
	 */
	public function post_states( $states, $post ): array {
		$states = (array) $states;

		if ( self::is_copy( (int) $post->ID ) ) {
			$states['axle_rv_change'] = __( 'Change in review', 'axle-review' );
		} elseif ( self::copy_of( (int) $post->ID ) && current_user_can( 'edit_post', (int) $post->ID ) ) {
			$states['axle_rv_change'] = __( 'Has a change in review', 'axle-review' );
		}

		return $states;
	}

	/* Content helpers. */

	/**
	 * Removes every Note ID from a post's blocks, and the markers of notes on
	 * selected text (WordPress 7.1+). A copy starts with no Notes: the live
	 * post's notes stay on the live post.
	 *
	 * @param string $content Block markup.
	 * @return string
	 */
	public static function strip_note_ids( string $content ): string {
		if ( false === strpos( $content, 'noteId' ) && false === strpos( $content, 'wp-note' ) ) {
			return $content;
		}

		$strip = static function ( array $blocks ) use ( &$strip ): array {
			foreach ( $blocks as $key => $block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}
				if ( isset( $block['attrs']['metadata']['noteId'] ) ) {
					unset( $blocks[ $key ]['attrs']['metadata']['noteId'] );
					if ( ! $blocks[ $key ]['attrs']['metadata'] ) {
						unset( $blocks[ $key ]['attrs']['metadata'] );
					}
				}
				if ( isset( $block['innerHTML'] ) ) {
					$blocks[ $key ]['innerHTML'] = Fingerprint::without_note_markers( (string) $block['innerHTML'] );
				}
				foreach ( (array) ( $block['innerContent'] ?? array() ) as $at => $piece ) {
					if ( is_string( $piece ) ) {
						$blocks[ $key ]['innerContent'][ $at ] = Fingerprint::without_note_markers( $piece );
					}
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$blocks[ $key ]['innerBlocks'] = $strip( $block['innerBlocks'] );
				}
			}

			return $blocks;
		};

		return serialize_blocks( $strip( parse_blocks( $content ) ) );
	}

	/**
	 * Puts the Notes that were on the live post's blocks onto the same blocks
	 * of the new content, where the block is unchanged. Notes whose block was
	 * changed or removed stay on the post, without a block (see Dashboard > Notes).
	 *
	 * @param string $live Content of the live post.
	 * @param string $incoming Content to publish.
	 * @return string
	 */
	public static function carry_notes( string $live, string $incoming ): string {
		if ( false === strpos( $live, 'noteId' ) ) {
			return $incoming;
		}

		$old_blocks = parse_blocks( $live );
		$new_blocks = parse_blocks( $incoming );
		$shape      = Anchor::shape();
		$taken      = array();

		$wanted = array();
		Anchor::walk(
			$old_blocks,
			static function ( $block ) use ( &$wanted ) {
				$ids = Anchor::note_ids( $block );
				if ( $ids ) {
					$wanted[] = array(
						'key'   => (string) $block['blockName'] . '|' . Anchor::hash( $block ),
						'ids'   => $ids,
						'block' => $block,
					);
				}
			}
		);

		foreach ( $wanted as $entry ) {
			$path = null;
			Anchor::walk(
				$new_blocks,
				static function ( $block, $at ) use ( $entry, &$taken, &$path ) {
					if ( null === $path && ! isset( $taken[ $at ] ) && (string) $block['blockName'] . '|' . Anchor::hash( $block ) === $entry['key'] ) {
						$path         = $at;
						$taken[ $at ] = true;
					}
				}
			);

			if ( null === $path ) {
				continue;
			}

			foreach ( $entry['ids'] as $id ) {
				$next = Anchor::add_note_id( $new_blocks, $path, (int) $id, $shape );
				if ( null !== $next ) {
					$new_blocks = $next;
				}
			}

			$live = (array) $entry['block'];
			$next = Anchor::update_at( $new_blocks, $path, static fn( array $block ): array => self::with_note_markers( $live, $block ) );
			if ( null !== $next ) {
				$new_blocks = $next;
			}
		}

		return serialize_blocks( $new_blocks );
	}

	/**
	 * A block of the new content with the live block's markup, when the live
	 * markup only adds markers of notes on selected text. Otherwise the new
	 * block as it is: its notes stay on the block, without a text marker.
	 *
	 * @param array $live  Live block.
	 * @param array $block New block.
	 * @return array
	 */
	private static function with_note_markers( array $live, array $block ): array {
		$live_html = (string) ( $live['innerHTML'] ?? '' );
		if ( false === strpos( $live_html, 'wp-note' ) || Fingerprint::without_note_markers( $live_html ) !== (string) ( $block['innerHTML'] ?? '' ) ) {
			return $block;
		}

		$live_pieces = array_values( (array) ( $live['innerContent'] ?? array() ) );
		$new_pieces  = array_values( (array) ( $block['innerContent'] ?? array() ) );
		if ( count( $live_pieces ) !== count( $new_pieces ) ) {
			return $block;
		}
		foreach ( $live_pieces as $at => $piece ) {
			$same = is_string( $piece ) ? Fingerprint::without_note_markers( $piece ) === $new_pieces[ $at ] : $piece === $new_pieces[ $at ];
			if ( ! $same ) {
				return $block;
			}
		}

		$block['innerHTML']    = $live_html;
		$block['innerContent'] = $live_pieces;

		return $block;
	}

	/**
	 * Working copies whose live post is gone or no longer published, for Site Health.
	 *
	 * @return int[] Copy IDs.
	 */
	public static function stranded(): array {
		$copies = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => 'any',
				'meta_key'       => self::META_OF, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A rare meta key, read by Site Health only.
				'posts_per_page' => 100,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		$stranded = array();
		foreach ( $copies as $copy_id ) {
			$original_id = self::original_of( (int) $copy_id );
			$original    = $original_id ? get_post( $original_id ) : null;
			if ( ! $original instanceof \WP_Post || ! in_array( $original->post_status, self::source_statuses(), true ) ) {
				$stranded[] = (int) $copy_id;
			}
		}

		return $stranded;
	}
}
