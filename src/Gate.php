<?php
/**
 * The resolve-before-publish gate.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review;

defined( 'ABSPATH' ) || exit;

/**
 * When the gate is on, a post with open top-level notes cannot move to
 * publish or future. REST saves (the block editor) get the error
 * axle_review_unresolved_notes; other saves (classic editor, code) keep their
 * old status and the user sees a notice.
 *
 * A post sent as published in its very first save, by an app or over REST, has
 * no notes yet but no approvals either. It is held back when approvals are
 * needed.
 *
 * Someone with the override capability can publish anyway after giving a
 * reason, which is stored as a reply on every open note. Scheduled posts are
 * checked when they are scheduled, not again when cron publishes them.
 */
final class Gate implements Service {

	public const ERROR_CODE      = 'axle_review_unresolved_notes';
	public const ERROR_APPROVALS = 'axle_review_approvals_missing';
	public const ERROR_LAUNCH    = 'axle_review_launch_waiting';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Notes.
	 *
	 * @var Notes
	 */
	private Notes $notes;

	/**
	 * Approvals, when the gate asks for them.
	 *
	 * @var Approvals|null
	 */
	private ?Approvals $approvals;

	/**
	 * Launches.
	 *
	 * @var Launches|null
	 */
	private ?Launches $launches;

	/**
	 * Sets up the gate.
	 *
	 * @param Settings       $settings  Settings.
	 * @param Notes          $notes     Notes.
	 * @param Approvals|null $approvals Approvals.
	 * @param Launches|null  $launches  Launches.
	 */
	public function __construct( Settings $settings, Notes $notes, ?Approvals $approvals = null, ?Launches $launches = null ) {
		$this->settings  = $settings;
		$this->notes     = $notes;
		$this->approvals = $approvals;
		$this->launches  = $launches;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'wp_insert_post_data', array( $this, 'hold_status' ), 20, 2 );
		add_action( 'init', array( $this, 'rest_hooks' ), 99 );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'transition_post_status', array( $this, 'clear_override' ), 10, 3 );
	}

	/**
	 * Hooks the REST check for every post type the gate can cover.
	 */
	public function rest_hooks(): void {
		foreach ( Settings::post_types() as $type ) {
			add_filter( 'rest_pre_insert_' . $type, array( $this, 'rest_check' ), 10, 2 );
		}
	}

	/**
	 * Whether the gate applies to a post.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public function enabled_for( \WP_Post $post ): bool {
		$settings = $this->settings->all();
		$types    = $settings['gate_post_types'] ? $settings['gate_post_types'] : Settings::post_types();
		$enabled  = $settings['gate_enabled'] && in_array( $post->post_type, $types, true ) && in_array( $post->post_type, Settings::post_types(), true );

		/**
		 * Filters whether the publish gate applies to a post.
		 *
		 * @param bool     $enabled From the settings.
		 * @param \WP_Post $post    The post.
		 */
		return (bool) apply_filters( 'axle_review_gate_enabled', $enabled, $post );
	}

	/**
	 * The open notes that block a post.
	 *
	 * @param \WP_Post $post Post.
	 * @return \WP_Comment[]
	 */
	public function blocking( \WP_Post $post ): array {
		$settings = $this->settings->all();
		$open     = $this->notes->unresolved( (int) $post->ID );
		if ( ! $open ) {
			return array();
		}

		$linked = Anchor::all_note_ids( parse_blocks( (string) $post->post_content ) );
		$found  = array();
		foreach ( $open as $note ) {
			$counts = true;
			if ( ! $settings['gate_guest_notes'] && Notes::is_guest( $note ) ) {
				$counts = false;
			}
			if ( ! $settings['gate_orphans'] && ! in_array( (int) $note->comment_ID, $linked, true ) ) {
				$counts = false;
			}

			/**
			 * Filters whether one open note holds back publishing.
			 *
			 * @param bool        $counts From the settings (guest notes, notes whose block is gone).
			 * @param \WP_Comment $note   The note.
			 * @param \WP_Post    $post   The post.
			 */
			if ( apply_filters( 'axle_review_gate_counts_note', $counts, $note, $post ) ) {
				$found[] = $note;
			}
		}

		return $found;
	}

	/**
	 * Whether publishing a post is held back, and why.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{enabled: bool, blocks: bool, notes: \WP_Comment[], open: int, approvals: array|null, launch: array|null}
	 */
	public function readiness( \WP_Post $post ): array {
		$enabled   = $this->enabled_for( $post );
		$notes     = $this->blocking( $post );
		$approvals = $enabled ? $this->approvals_missing( $post ) : null;
		$launch    = $enabled && $this->launches ? $this->launches->holding( $post ) : null;

		return array(
			'enabled'   => $enabled,
			'blocks'    => $enabled && ( count( $notes ) > 0 || null !== $approvals || null !== $launch ),
			'notes'     => $notes,
			'open'      => $this->notes->unresolved_count( (int) $post->ID ),
			'approvals' => $approvals,
			'launch'    => $launch,
		);
	}

	/**
	 * The approval count when the gate wants more approvals than the post has.
	 *
	 * @param \WP_Post $post     Post, as it will be after the save.
	 * @return array|null Null when no approvals are required or enough are there.
	 */
	public function approvals_missing( \WP_Post $post ): ?array {
		if ( ! $this->approvals || ( Approvals::required_approvals() <= 0 && ! Approvals::required_teams( $post ) ) ) {
			return null;
		}

		$count = $this->approvals->gate_count( $post );

		return $count['met'] ? null : $count;
	}

	/**
	 * The message shown when a launch that is not fully approved holds back a post.
	 *
	 * @param array    $launch launch, ready and total from Launches::holding().
	 * @param \WP_Post $post   Post.
	 * @return string
	 */
	public static function launch_message( array $launch, \WP_Post $post ): string {
		$message = sprintf(
			/* translators: 1: launch name, 2: posts approved, 3: posts in the launch. */
			__( 'This post is part of the launch "%1$s", and only %2$d of its %3$d posts are approved. Publish it once the whole launch is approved, or revoke the launch to publish this post on its own.', 'axle-review' ),
			(string) $launch['launch']['name'],
			(int) $launch['ready'],
			(int) $launch['total']
		);

		/**
		 * Filters the message shown when a launch holds back a post.
		 *
		 * @param string   $message Message.
		 * @param array    $launch  launch, ready and total.
		 * @param \WP_Post $post    The post.
		 */
		$filtered = (string) apply_filters( 'axle_review_gate_launch_message', $message, $launch, $post );

		return '' !== trim( $filtered ) ? $filtered : $message;
	}

	/**
	 * The message shown when too few approvals hold back publishing.
	 *
	 * @param array    $count Result of Approvals::gate_count().
	 * @param \WP_Post $post  Post.
	 * @return string
	 */
	public static function approvals_message( array $count, \WP_Post $post ): string {
		$message = sprintf(
			/* translators: 1: approvals the post has, 2: approvals needed. */
			__( 'This post has %1$d of %2$d approvals it needs before publishing.', 'axle-review' ),
			(int) $count['counted'],
			(int) $count['required']
		);
		if ( ! empty( $count['missing'] ) ) {
			$message = sprintf(
				/* translators: %s: team names, such as "Legal, Client". */
				__( 'Waiting for approval from: %s.', 'axle-review' ),
				implode( ', ', (array) $count['missing'] )
			);
			if ( (int) $count['required'] > (int) $count['counted'] ) {
				$message .= ' ' . sprintf(
					/* translators: 1: approvals the post has, 2: approvals needed. */
					__( 'It also has %1$d of %2$d approvals it needs.', 'axle-review' ),
					(int) $count['counted'],
					(int) $count['required']
				);
			}
		}
		if ( ! empty( $count['repeats'] ) && (int) $count['required'] > (int) $count['counted'] ) {
			$message .= ' ' . __( 'Approvals from the same person count once.', 'axle-review' );
		}
		if ( (int) $count['outdated'] > 0 && ! empty( $count['fresh_only'] ) ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of approvals that were given to an older version. */
				_n( '%d approval was given to an older version and does not count.', '%d approvals were given to an older version and do not count.', (int) $count['outdated'], 'axle-review' ),
				(int) $count['outdated']
			);
		}

		/**
		 * Filters the message shown when too few approvals hold back publishing.
		 *
		 * @param string   $message Message.
		 * @param array    $count   required, counted, approved, outdated, repeats, fresh_only, teams, missing.
		 * @param \WP_Post $post    The post.
		 */
		$filtered = (string) apply_filters( 'axle_review_gate_approvals_message', $message, $count, $post );

		return '' !== trim( $filtered ) ? $filtered : $message;
	}

	/**
	 * The message shown when publishing is held back.
	 *
	 * @param int      $count Open notes.
	 * @param \WP_Post $post  Post.
	 * @return string
	 */
	public static function message( int $count, \WP_Post $post ): string {
		$message = sprintf(
			/* translators: %d: number of open notes. */
			_n( 'This post has %d open note. Resolve it before publishing.', 'This post has %d open notes. Resolve them before publishing.', $count, 'axle-review' ),
			$count
		);

		/**
		 * Filters the message shown when open notes hold back publishing.
		 *
		 * @param string   $message Message.
		 * @param int      $count   Open notes.
		 * @param \WP_Post $post    The post.
		 */
		$filtered = (string) apply_filters( 'axle_review_gate_message', $message, $count, $post );

		return '' !== trim( $filtered ) ? $filtered : $message;
	}

	/**
	 * Whether a status change publishes.
	 *
	 * @param string $from Old status.
	 * @param string $to   New status.
	 * @return bool
	 */
	public static function publishes( string $from, string $to ): bool {
		$live = array( 'publish', 'future' );
		return in_array( $to, $live, true ) && ! in_array( $from, $live, true );
	}

	/**
	 * The REST check: refuses a save that would publish with open notes.
	 *
	 * @param \stdClass|\WP_Error $prepared Prepared post.
	 * @param \WP_REST_Request    $request  Request.
	 * @return \stdClass|\WP_Error
	 */
	public function rest_check( $prepared, $request ) {
		unset( $request );
		if ( is_wp_error( $prepared ) || empty( $prepared->post_status ) ) {
			return $prepared;
		}

		if ( empty( $prepared->ID ) ) {
			$error = $this->check_new( get_object_vars( $prepared ), 'rest' );

			return $error ? $error : $prepared;
		}

		$post = get_post( (int) $prepared->ID );
		if ( ! $post ) {
			return $prepared;
		}

		$error = $this->check( $post, (string) $prepared->post_status, get_object_vars( $prepared ) );

		return $error ? $error : $prepared;
	}

	/**
	 * The check itself.
	 *
	 * @param \WP_Post $post     Post as stored.
	 * @param string   $to       Status it moves to.
	 * @param array    $incoming The fields the save changes (post_title, post_content, post_excerpt), so approvals are judged on what would be published.
	 * @return \WP_Error|null An error when held back.
	 */
	public function check( \WP_Post $post, string $to, array $incoming = array() ): ?\WP_Error {
		if ( ! self::publishes( (string) $post->post_status, $to ) || ! $this->enabled_for( $post ) ) {
			return null;
		}

		$blocking  = $this->blocking( $post );
		$candidate = self::candidate( $post, $incoming );
		$approvals = $this->approvals_missing( $candidate );
		$launch    = $this->launches ? $this->launches->holding( $candidate ) : null;
		if ( ! $blocking && ! $approvals && ! $launch ) {
			return null;
		}

		if ( $this->has_override( (int) $post->ID ) ) {
			return null;
		}

		if ( ! $blocking && ! $approvals && $launch ) {
			/**
			 * Fires when a launch that is not fully approved held back one of its posts.
			 *
			 * @param \WP_Post $post   The post.
			 * @param array    $launch launch, ready and total.
			 * @param string   $to     The status it was moving to.
			 */
			do_action( 'axle_review_gate_launch_blocked', $post, $launch, $to );

			return new \WP_Error(
				self::ERROR_LAUNCH,
				self::launch_message( $launch, $post ),
				array(
					'status' => 409,
					'launch' => array(
						'id'    => (int) $launch['launch']['id'],
						'ready' => (int) $launch['ready'],
						'total' => (int) $launch['total'],
					),
				)
			);
		}

		if ( ! $blocking ) {
			/**
			 * Fires when too few approvals held back publishing a post.
			 *
			 * @param \WP_Post $post      The post.
			 * @param array    $approvals required, counted, approved, outdated, fresh_only.
			 * @param string   $to        The status it was moving to.
			 */
			do_action( 'axle_review_gate_approvals_blocked', $post, $approvals, $to );

			return new \WP_Error(
				self::ERROR_APPROVALS,
				self::approvals_message( $approvals, $post ),
				array(
					'status'    => 409,
					'approvals' => $approvals,
				)
			);
		}

		/**
		 * Fires when open notes held back publishing a post.
		 *
		 * @param \WP_Post      $post  The post.
		 * @param \WP_Comment[] $notes The open notes.
		 * @param string        $to    The status it was moving to.
		 */
		do_action( 'axle_review_gate_blocked', $post, $blocking, $to );

		return new \WP_Error(
			self::ERROR_CODE,
			self::message( count( $blocking ), $post ),
			array(
				'status' => 409,
				'notes'  => array_map( static fn( $note ) => (int) $note->comment_ID, $blocking ),
			)
		);
	}

	/**
	 * The check for a post that is published in its first save, so it was never a
	 * draft anyone could review. Only approvals can be missing: a new post has no
	 * notes and is in no launch.
	 *
	 * @param array  $incoming The fields of the save, unslashed.
	 * @param string $source   Where the save comes from: rest, xmlrpc or code.
	 * @return \WP_Error|null An error when held back.
	 */
	public function check_new( array $incoming, string $source ): ?\WP_Error {
		$to = (string) ( $incoming['post_status'] ?? '' );
		if ( ! self::publishes( 'new', $to ) ) {
			return null;
		}

		$post = new \WP_Post(
			(object) array(
				'ID'          => 0,
				'post_type'   => (string) ( $incoming['post_type'] ?? 'post' ),
				'post_status' => 'draft',
				'post_author' => (int) ( $incoming['post_author'] ?? 0 ),
			)
		);
		$post = self::candidate( $post, $incoming );

		/**
		 * Filters whether the gate checks a post that is published in its first save.
		 *
		 * @param bool     $check  Default true for apps and services (REST and XML-RPC), false for code such as importers, WP-CLI, cron and other plugins.
		 * @param \WP_Post $post   The post as it would be saved. Its ID is 0.
		 * @param string   $source rest, xmlrpc or code.
		 */
		if ( ! apply_filters( 'axle_review_gate_new_posts', 'code' !== $source, $post, $source ) || ! $this->enabled_for( $post ) ) {
			return null;
		}

		$approvals = $this->approvals_missing( $post );
		if ( ! $approvals ) {
			return null;
		}

		/** This action is documented in src/Gate.php */
		do_action( 'axle_review_gate_approvals_blocked', $post, $approvals, $to );

		return new \WP_Error(
			self::ERROR_APPROVALS,
			self::approvals_message( $approvals, $post ) . ' ' . __( 'Save it as a draft first, then ask for approval.', 'axle-review' ),
			array(
				'status'    => 409,
				'approvals' => $approvals,
			)
		);
	}

	/**
	 * The post as it would be after a save: stored values, with the fields the save sets.
	 *
	 * @param \WP_Post $post     Post as stored.
	 * @param array    $incoming Fields of the save.
	 * @return \WP_Post
	 */
	public static function candidate( \WP_Post $post, array $incoming ): \WP_Post {
		$copy = clone $post;
		foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
			if ( isset( $incoming[ $field ] ) && is_string( $incoming[ $field ] ) ) {
				$copy->$field = $incoming[ $field ];
			}
		}

		return $copy;
	}

	/**
	 * Non-REST saves: keeps the old status when the gate holds the post back.
	 *
	 * @param array $data    Slashed post data.
	 * @param array $postarr Raw post array.
	 * @return array
	 */
	public function hold_status( $data, $postarr ): array {
		$data = (array) $data;
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return $data;
		}

		$post_id = (int) ( $postarr['ID'] ?? 0 );
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post ) {
			$source = defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ? 'xmlrpc' : 'code';
			if ( ! $post_id && $this->check_new( wp_unslash( $data ), $source ) ) {
				$data['post_status'] = 'draft';
			}

			return $data;
		}

		$error = $this->check( $post, (string) ( $data['post_status'] ?? '' ), wp_unslash( $data ) );
		if ( ! $error ) {
			return $data;
		}

		$data['post_status'] = in_array( $post->post_status, array( 'auto-draft', 'inherit' ), true ) ? 'draft' : $post->post_status;
		if ( get_current_user_id() ) {
			set_transient(
				'axle_review_gate_notice_' . get_current_user_id(),
				array(
					'message' => $error->get_error_message(),
					'post'    => $post_id,
				),
				MINUTE_IN_SECONDS
			);
		}

		return $data;
	}

	/**
	 * Tells a classic-editor, Quick Edit or Bulk Edit user why the post was not published.
	 */
	public function notice(): void {
		self::held_notice( 'axle_review_gate_notice_' . get_current_user_id(), 'axle-rv-gate-notice' );
	}

	/**
	 * Prints a "not published" notice saved by a save that was held back, on
	 * the screen that save came from only: the post's edit screen, or the list
	 * of its post type for Quick Edit and Bulk Edit. On any other screen it
	 * waits, and it expires a minute after the save.
	 *
	 * @param string $key       Transient: an array with the message and the post ID.
	 * @param string $css_class Extra class for the notice.
	 */
	public static function held_notice( string $key, string $css_class = '' ): void {
		$held = get_transient( $key );
		if ( ! is_array( $held ) || '' === (string) ( $held['message'] ?? '' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post( (int) ( $held['post'] ?? 0 ) );
		if ( ! $screen || ! $post || (string) $screen->post_type !== $post->post_type ) {
			return;
		}
		if ( 'edit' !== $screen->base && ( 'post' !== $screen->base || Request::int( 'post' ) !== (int) $post->ID ) ) {
			return;
		}

		delete_transient( $key );
		printf( '<div class="notice notice-error is-dismissible %1$s"><p>%2$s</p></div>', esc_attr( $css_class ), esc_html( (string) $held['message'] ) );
	}

	/**
	 * Lets a user publish past the gate for 10 minutes, storing the reason as a
	 * reply on every open note.
	 *
	 * @param \WP_Post $post    Post.
	 * @param int      $user_id User.
	 * @param string   $reason  Why.
	 * @return true|\WP_Error
	 */
	public function override( \WP_Post $post, int $user_id, string $reason ) {
		// What holds the post back is only told to someone who may edit it.
		$may_edit = user_can( $user_id, 'edit_post', (int) $post->ID );
		if ( ! $may_edit || ! user_can( $user_id, Settings::gate_override_capability() ) ) {
			$message = $may_edit
				? self::cannot_override_message( (bool) $this->blocking( $post ), null !== $this->approvals_missing( $post ) )
				: self::cannot_override_message( false, false );

			return new \WP_Error( 'axle_review_cannot_override', $message, array( 'status' => 403 ) );
		}

		$notes     = $this->blocking( $post );
		$approvals = $this->approvals_missing( $post );
		$reason    = trim( sanitize_textarea_field( $reason ) );
		if ( '' === $reason ) {
			return new \WP_Error( 'axle_review_reason_required', self::reason_required_message( (bool) $notes, null !== $approvals ), array( 'status' => 400 ) );
		}

		if ( $approvals ) {
			$this->log_approval_override( $post, $user_id, $reason, $approvals );
		}

		foreach ( $notes as $note ) {
			$this->notes->add_user_note(
				(int) $post->ID,
				$user_id,
				esc_html(
					sprintf(
						/* translators: %s: reason. */
						__( 'Published with this note open. Reason: %s', 'axle-review' ),
						$reason
					)
				),
				(int) $note->comment_ID
			);
		}

		set_transient( 'axle_review_override_' . (int) $post->ID, $user_id, 10 * MINUTE_IN_SECONDS );

		/**
		 * Fires after someone chose to publish past the gate.
		 *
		 * @param \WP_Post      $post    The post.
		 * @param int           $user_id Who.
		 * @param string        $reason  Why.
		 * @param \WP_Comment[] $notes   The open notes the reason went on.
		 * @param array|null    $approvals The missing approvals, or null when none were missing.
		 */
		do_action( 'axle_review_gate_overridden', $post, $user_id, $reason, $notes, $approvals );

		return true;
	}

	/**
	 * The refusal for someone who may not publish past the gate.
	 *
	 * @param bool $notes     Open notes hold the post back.
	 * @param bool $approvals Approvals are missing.
	 * @return string
	 */
	private static function cannot_override_message( bool $notes, bool $approvals ): string {
		if ( $notes && $approvals ) {
			return __( 'You cannot publish with open notes and without enough approvals.', 'axle-review' );
		}
		if ( $notes ) {
			return __( 'You cannot publish past open notes.', 'axle-review' );
		}

		return $approvals
			? __( 'You cannot publish without enough approvals.', 'axle-review' )
			: __( 'You cannot publish past the publish gate.', 'axle-review' );
	}

	/**
	 * Asks for the reason to publish past the gate.
	 *
	 * @param bool $notes     Open notes hold the post back.
	 * @param bool $approvals Approvals are missing.
	 * @return string
	 */
	private static function reason_required_message( bool $notes, bool $approvals ): string {
		if ( $notes && $approvals ) {
			return __( 'Give a reason for publishing with open notes and without enough approvals.', 'axle-review' );
		}
		if ( $notes ) {
			return __( 'Give a reason for publishing with open notes.', 'axle-review' );
		}

		return $approvals
			? __( 'Give a reason for publishing without enough approvals.', 'axle-review' )
			: __( 'Give a reason for publishing past the publish gate.', 'axle-review' );
	}

	/**
	 * Records that someone published without enough approvals, as a resolved note on the post.
	 *
	 * @param \WP_Post $post      Post.
	 * @param int      $user_id   Who.
	 * @param string   $reason    Why.
	 * @param array    $approvals required, counted, approved, outdated, fresh_only.
	 */
	private function log_approval_override( \WP_Post $post, int $user_id, string $reason, array $approvals ): void {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$id = wp_insert_comment(
			wp_slash(
				array(
					'comment_post_ID'      => (int) $post->ID,
					'comment_type'         => 'note',
					'comment_approved'     => 1,
					'comment_parent'       => 0,
					'user_id'              => $user_id,
					'comment_author'       => $user->display_name,
					'comment_author_email' => $user->user_email,
					'comment_content'      => esc_html(
						! empty( $approvals['missing'] )
							? sprintf(
								/* translators: 1: team names, such as "Legal, Client", 2: reason. */
								__( 'Published without approval from: %1$s. Reason: %2$s', 'axle-review' ),
								implode( ', ', (array) $approvals['missing'] ),
								$reason
							)
							: sprintf(
								/* translators: 1: approvals counted, 2: approvals needed, 3: reason. */
								__( 'Published with %1$d of %2$d approvals. Reason: %3$s', 'axle-review' ),
								(int) $approvals['counted'],
								(int) $approvals['required'],
								$reason
							)
					),
				)
			)
		);
		if ( $id ) {
			Notes::flush();
		}
	}

	/**
	 * Whether an override is active for the post and the current user.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function has_override( int $post_id ): bool {
		$user = (int) get_transient( 'axle_review_override_' . $post_id );
		return $user > 0 && get_current_user_id() === $user;
	}

	/**
	 * Ends the override once the post is published.
	 *
	 * @param string $to   New status.
	 * @param string $from Old status.
	 * @param mixed  $post Post.
	 */
	public function clear_override( $to, $from, $post ): void {
		if ( $post instanceof \WP_Post && in_array( $to, array( 'publish', 'future' ), true ) ) {
			delete_transient( 'axle_review_override_' . (int) $post->ID );
		}
	}
}
