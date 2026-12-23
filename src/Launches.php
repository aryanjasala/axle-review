<?php
/**
 * One link for a whole launch.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review;

defined( 'ABSPATH' ) || exit;

/**
 * A launch is a named set of drafts that go out together. Making one gives
 * every post its own ordinary review link (so notes, approvals, the gate and
 * "edited since approval" work as they do for any post) and one launch
 * address that lists them all.
 *
 * The launch address is the only secret. Each post's own token is derived from
 * it, so the address opens every draft of the launch and nothing is stored in
 * the clear. Like any review link, the address is for people you trust with the
 * draft: it has no password or email code of its own.
 *
 * The launch counts as approved only when every post in it is approved and
 * unedited since. While it is not, the publish gate holds back each of its
 * posts (see Gate), and the hub shows what is missing. The set outlives its
 * first post going live: the hub then shows that post as live.
 */
final class Launches implements Service {

	public const QUERY_VAR = 'axle_review_launch';

	/**
	 * Links.
	 *
	 * @var Links
	 */
	private Links $links;

	/**
	 * Approvals.
	 *
	 * @var Approvals
	 */
	private Approvals $approvals;

	/**
	 * Sets up launches.
	 *
	 * @param Links     $links     Links.
	 * @param Approvals $approvals Approvals.
	 */
	public function __construct( Links $links, Approvals $approvals ) {
		$this->links     = $links;
		$this->approvals = $approvals;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'delete_user', array( $this, 'on_delete_user' ) );
	}

	/**
	 * The launch address for a token.
	 *
	 * @param string $token Launch token.
	 * @return string
	 */
	public static function url( string $token ): string {
		return add_query_arg( self::QUERY_VAR, rawurlencode( $token ), home_url( '/' ) );
	}

	/**
	 * The token of one post's link, from the launch token.
	 *
	 * @param string $token   Launch token.
	 * @param int    $post_id Post ID.
	 * @return string 43 URL-safe characters.
	 */
	public static function member_token( string $token, int $post_id ): string {
		$raw = hash_hmac( 'sha256', 'launch:' . $post_id . ':' . $token, wp_salt( 'auth' ), true );

		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe token, not obfuscation.
	}

	/**
	 * Makes a launch.
	 *
	 * @param array $args name, posts (IDs), expires, allow_notes, share_notes, created_by.
	 * @return array{id: int, token: string, url: string, launch: array}|\WP_Error
	 */
	public function create( array $args ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $args['posts'] ?? array() ) ) ) ) );

		/**
		 * Filters how many posts one launch may have.
		 *
		 * @param int $max Default 50.
		 */
		$max = max( 2, (int) apply_filters( 'axle_review_launch_max_posts', 50 ) );
		if ( count( $ids ) < 2 ) {
			return new \WP_Error( 'axle_review_launch_posts', __( 'Choose at least two posts for a launch. For one post, use its own review link.', 'axle-review' ), array( 'status' => 400 ) );
		}
		if ( count( $ids ) > $max ) {
			return new \WP_Error( 'axle_review_launch_posts', __( 'That is more posts than one launch can hold.', 'axle-review' ), array( 'status' => 400 ) );
		}

		foreach ( $ids as $id ) {
			if ( ! Settings::can_share( $id ) ) {
				return new \WP_Error( 'axle_review_launch_cap', __( 'You cannot share one of these posts.', 'axle-review' ), array( 'status' => 403 ) );
			}
		}

		$name    = mb_substr( sanitize_text_field( (string) ( $args['name'] ?? '' ) ), 0, 191 );
		$name    = '' === $name ? __( 'Launch', 'axle-review' ) : $name;
		$expires = max( MINUTE_IN_SECONDS, min( Settings::max_expiry(), (int) ( $args['expires'] ?? 0 ) > 0 ? (int) $args['expires'] : 7 * DAY_IN_SECONDS ) );
		$token   = Links::new_token();

		$members = array();
		foreach ( $ids as $id ) {
			$made = $this->links->create(
				array(
					'post_id'     => $id,
					'label'       => $name,
					'expires'     => $expires,
					'allow_notes' => ! isset( $args['allow_notes'] ) || $args['allow_notes'],
					'share_notes' => ! empty( $args['share_notes'] ),
					'created_by'  => (int) ( $args['created_by'] ?? get_current_user_id() ),
					'token'       => self::member_token( $token, $id ),
				)
			);
			if ( is_wp_error( $made ) ) {
				foreach ( $members as $member ) {
					$this->links->revoke( (int) $member['link'], 0 );
				}

				return $made;
			}
			$members[] = array(
				'post' => $id,
				'link' => (int) $made['id'],
			);
		}

		$row = array(
			'name'       => $name,
			'token_hash' => Links::hash( $token ),
			'members'    => (string) wp_json_encode( $members ),
			'created_by' => (int) ( $args['created_by'] ?? get_current_user_id() ),
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
			'expires_at' => gmdate( 'Y-m-d H:i:s', time() + $expires ),
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table.
		if ( ! $wpdb->insert( Schema::launches_table(), $row ) ) {
			foreach ( $members as $member ) {
				$this->links->revoke( (int) $member['link'], 0 );
			}

			return new \WP_Error( 'axle_review_db', __( 'The launch could not be saved.', 'axle-review' ), array( 'status' => 500 ) );
		}

		$launch = $this->get( (int) $wpdb->insert_id );
		$launch = $launch ? $launch : array();

		/**
		 * Fires after a launch was created.
		 *
		 * @param array  $launch The launch (no token).
		 * @param string $url    The launch address, shown once.
		 */
		do_action( 'axle_review_launch_created', $launch, self::url( $token ) );

		return array(
			'id'     => (int) $wpdb->insert_id,
			'token'  => $token,
			'url'    => self::url( $token ),
			'launch' => $launch,
		);
	}

	/**
	 * Reads a row into a launch.
	 *
	 * @param array $row Database row.
	 * @return array
	 */
	public static function normalize( array $row ): array {
		$members = json_decode( (string) ( $row['members'] ?? '' ), true );
		$members = is_array( $members ) ? $members : array();

		return array(
			'id'         => (int) $row['id'],
			'name'       => (string) $row['name'],
			'token_hash' => (string) $row['token_hash'],
			'members'    => array_values(
				array_map(
					static fn( $member ) => array(
						'post' => (int) ( $member['post'] ?? 0 ),
						'link' => (int) ( $member['link'] ?? 0 ),
					),
					array_filter( $members, 'is_array' )
				)
			),
			'created_by' => (int) $row['created_by'],
			'created_at' => (string) $row['created_at'],
			'expires_at' => (string) ( $row['expires_at'] ?? '' ),
			'revoked_at' => (string) ( $row['revoked_at'] ?? '' ),
		);
	}

	/**
	 * A launch by ID.
	 *
	 * @param int $id Launch ID.
	 * @return array|null
	 */
	public function get( int $id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Always the live row.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::launches_table(), $id ), ARRAY_A );

		return is_array( $row ) ? self::normalize( $row ) : null;
	}

	/**
	 * A launch by the token of its address.
	 *
	 * @param string $token Token from the address.
	 * @return array|null
	 */
	public function find_by_token( string $token ): ?array {
		global $wpdb;

		$token = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $token );
		$hash  = Links::hash( $token );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A security check: always the live row.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token_hash = %s', Schema::launches_table(), $hash ), ARRAY_A );
		if ( ! is_array( $row ) || strlen( $token ) < 40 || ! hash_equals( (string) $row['token_hash'], $hash ) ) {
			return null;
		}

		return self::normalize( $row );
	}

	/**
	 * Launches, newest first.
	 *
	 * @param int $limit How many.
	 * @return array[]
	 */
	public function all( int $limit = 100 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Always the live rows.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', Schema::launches_table(), max( 1, $limit ) ), ARRAY_A );

		return array_map( array( self::class, 'normalize' ), (array) $rows );
	}

	/**
	 * Whether a launch address still opens: not revoked, not expired.
	 *
	 * @param array    $launch Launch.
	 * @param int|null $now    Unix time, for tests.
	 * @return bool
	 */
	public static function open( array $launch, ?int $now = null ): bool {
		$now = null === $now ? time() : $now;

		return '' === $launch['revoked_at'] && ( '' === $launch['expires_at'] || (int) strtotime( $launch['expires_at'] . ' UTC' ) > $now );
	}

	/**
	 * Turns a launch off: its address stops opening, and so does each post's link.
	 *
	 * @param int $id Launch ID.
	 * @param int $by User ID, 0 for the system.
	 * @return bool
	 */
	public function revoke( int $id, int $by ): bool {
		global $wpdb;

		$launch = $this->get( $id );
		if ( ! $launch || '' !== $launch['revoked_at'] ) {
			return false;
		}

		foreach ( $launch['members'] as $member ) {
			$this->links->revoke( (int) $member['link'], $by );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$wpdb->update( Schema::launches_table(), array( 'revoked_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $id ) );

		/**
		 * Fires after a launch was revoked.
		 *
		 * @param array $launch The launch.
		 * @param int   $by     User ID, 0 for the system.
		 */
		do_action( 'axle_review_launch_revoked', $launch, $by );

		return true;
	}

	/**
	 * The state of a launch: each post and the roll-up.
	 *
	 * Each post is one of: approved, edited (approved, then edited), changes
	 * (a reviewer asked for changes), waiting (no answer yet) or live (published;
	 * its approval is judged as it stood when it went live). The launch is
	 * approved only when every post is approved or live-and-approved.
	 *
	 * @param array         $launch Launch.
	 * @param string        $token  The launch token, to tell whether each post's own link still opens from it. Empty skips that check.
	 * @param bool          $fresh  Compare each approval with the post as it is now, as the publish gate does. Screens read the mark a save leaves instead, which is much cheaper.
	 * @param \WP_Post|null $candidate One of the posts as it will be after a save, judged instead of the stored one.
	 * @return array{approved: bool, total: int, ready: int, posts: array<int, array>, text: string}
	 */
	public function state( array $launch, string $token = '', bool $fresh = false, ?\WP_Post $candidate = null ): array {
		$posts = array();
		$ready = 0;

		foreach ( $launch['members'] as $member ) {
			$link = $this->links->get( (int) $member['link'] );
			$post = get_post( (int) $member['post'] );
			$item = array(
				'post'   => (int) $member['post'],
				'link'   => (int) $member['link'],
				'title'  => $post instanceof \WP_Post ? get_the_title( $post ) : '',
				'state'  => 'waiting',
				'live'   => false,
				'hidden' => false,
				'status' => $post instanceof \WP_Post ? (string) $post->post_status : 'gone',
				'open'   => $link && 'active' === $link['status'] && ( '' === $token || hash_equals( (string) $link['token_hash'], Links::hash( self::member_token( $token, (int) $member['post'] ) ) ) ),
			);

			if ( ! $post instanceof \WP_Post ) {
				$item['state'] = 'gone';
			} elseif ( in_array( $post->post_status, array( 'trash', 'private' ), true ) ) {
				// Out of the reviewer's reach, but not published.
				$item['state'] = 'gone';
			} elseif ( $link ) {
				$item['live'] = in_array( $post->post_status, Links::dead_statuses(), true );
				$decision     = (string) $link['decision'];
				if ( Approvals::CHANGES_REQUESTED === $decision ) {
					$item['state'] = 'changes';
				} elseif ( Approvals::APPROVED === $decision && 'revoked' === $link['status'] && ! $item['live'] && '' === (string) ( $launch['revoked_at'] ?? '' ) ) {
					// Revoking a link takes its approval back, as the publish gate does. Publishing revokes links too, so live posts keep theirs.
					$item['state'] = 'waiting';
				} elseif ( Approvals::APPROVED === $decision ) {
					$edited = '' !== $link['outdated_at'];
					if ( $fresh && ! $item['live'] ) {
						$edited = $this->approvals->edited_since( $link, $candidate && $candidate->ID === $post->ID ? $candidate : $post );
					}
					$item['state'] = $edited ? 'edited' : 'approved';
				}
			}

			// The launch page shows a title only while the post is shared through it, or public.
			if ( '' !== $token && $post instanceof \WP_Post && 'publish' !== $post->post_status && ( 'gone' === $item['state'] || ! $link || 'active' !== $link['status'] ) ) {
				$item['title']  = '';
				$item['hidden'] = true;
			}

			if ( 'approved' === $item['state'] ) {
				++$ready;
			}
			$posts[] = $item;
		}

		$total = self::counted( $posts );

		return array(
			'approved' => $total > 0 && $ready === $total,
			'total'    => $total,
			'ready'    => $ready,
			'posts'    => $posts,
			'text'     => sprintf(
				/* translators: 1: posts approved, 2: posts in the launch. */
				__( '%1$d of %2$d approved', 'axle-review' ),
				$ready,
				$total
			),
		);
	}

	/**
	 * How many posts of a launch count toward it: every post still on the site.
	 * A deleted draft cannot be approved, so it does not hold the others back.
	 *
	 * @param array[] $posts Post items from state().
	 * @return int
	 */
	public static function counted( array $posts ): int {
		return count( array_filter( $posts, static fn( $item ): bool => 'gone' !== ( $item['state'] ?? '' ) ) );
	}

	/**
	 * The launch that holds a post back from publishing, if there is one.
	 *
	 * @param \WP_Post $post Post about to go live, with the fields the save changes.
	 * @return array{launch: array, ready: int, total: int}|null Null when no open launch with this post is waiting on anything.
	 */
	public function holding( \WP_Post $post ): ?array {
		/**
		 * Filters whether a post is held back until every post of its launch is approved.
		 *
		 * @param bool     $hold Default true.
		 * @param \WP_Post $post The post.
		 */
		if ( ! apply_filters( 'axle_review_launch_holds', true, $post ) ) {
			return null;
		}

		foreach ( $this->for_post( (int) $post->ID ) as $launch ) {
			// A revoked or expired launch is over: its links no longer open, so nobody can answer it.
			if ( ! self::open( $launch ) ) {
				continue;
			}
			$state = $this->state( $launch, '', true, $post );
			if ( ! $state['approved'] ) {
				return array(
					'launch' => $launch,
					'ready'  => $state['ready'],
					'total'  => $state['total'],
				);
			}
		}

		return null;
	}

	/**
	 * Launches that have a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array[]
	 */
	public function for_post( int $post_id ): array {
		global $wpdb;

		// Members are JSON, so ask for the rows that name the post instead of reading the newest few and filtering them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Always the live rows.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE members LIKE %s ORDER BY id DESC LIMIT 100', Schema::launches_table(), '%' . $wpdb->esc_like( '"post":' . $post_id . ',' ) . '%' ), ARRAY_A );
		$found = array();
		foreach ( array_map( array( self::class, 'normalize' ), (array) $rows ) as $launch ) {
			if ( in_array( $post_id, array_column( $launch['members'], 'post' ), true ) ) {
				$found[] = $launch;
			}
		}

		return $found;
	}

	/**
	 * Revokes the launches a deleted user made.
	 *
	 * @param int|string $user_id User ID.
	 */
	public function on_delete_user( $user_id ): void {
		foreach ( $this->all( 500 ) as $launch ) {
			if ( (int) $launch['created_by'] === (int) $user_id ) {
				$this->revoke( (int) $launch['id'], 0 );
			}
		}
	}
}
