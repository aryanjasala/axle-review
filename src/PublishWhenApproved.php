<?php
/**
 * Publish a post by itself once it is approved.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review;

defined( 'ABSPATH' ) || exit;

/**
 * Someone with the right to publish arms a draft for a time. At that time the
 * post goes live only if the same checks a manual publish faces pass: the
 * publish gate (open notes, approvals, teams, launch) and at least one fresh
 * approval. If anything fails, the post stays a draft, nothing is retried, and
 * the person who armed it gets an email with the reason.
 */
final class PublishWhenApproved implements Service {

	/**
	 * The cron event. One single event per armed post, with the post ID.
	 */
	public const HOOK = 'axle_review_publish_when_approved';

	/**
	 * Post meta: Unix time it is armed for.
	 */
	public const META_AT = '_axr_publish_at';

	/**
	 * Post meta: the user who armed it.
	 */
	public const META_BY = '_axr_publish_by';

	/**
	 * Gate.
	 *
	 * @var Gate
	 */
	private Gate $gate;

	/**
	 * Approvals.
	 *
	 * @var Approvals
	 */
	private Approvals $approvals;

	/**
	 * True while this service publishes a post itself.
	 *
	 * @var bool
	 */
	private bool $firing = false;

	/**
	 * Sets up the service.
	 *
	 * @param Gate      $gate      Gate.
	 * @param Approvals $approvals Approvals.
	 */
	public function __construct( Gate $gate, Approvals $approvals ) {
		$this->gate      = $gate;
		$this->approvals = $approvals;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'fire' ) );
		add_action( 'transition_post_status', array( $this, 'on_status' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'on_delete' ) );
	}

	/**
	 * The capability needed to arm a post and to have it publish.
	 *
	 * @return string A meta capability checked against the post.
	 */
	public static function capability(): string {
		$capability = (string) apply_filters( 'axle_review_publish_when_capability', 'publish_post' );

		return '' !== $capability ? $capability : 'publish_post';
	}

	/**
	 * The furthest ahead a post can be armed.
	 *
	 * @return int Seconds.
	 */
	public static function horizon(): int {
		/**
		 * Filters how far ahead a post can be armed to publish when approved.
		 *
		 * @param int $seconds Default 30 days, between 1 hour and 1 year.
		 */
		return max( HOUR_IN_SECONDS, min( 365 * DAY_IN_SECONDS, (int) apply_filters( 'axle_review_publish_when_horizon', 30 * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Reads a time typed in the site's time zone, or a Unix time.
	 *
	 * @param mixed $input Text such as "2027-01-05 09:00", or a number.
	 * @return int Unix time, 0 when unreadable.
	 */
	public static function parse_time( $input ): int {
		if ( is_int( $input ) || ( is_string( $input ) && ctype_digit( $input ) && strlen( $input ) >= 9 ) ) {
			return (int) $input;
		}

		try {
			$date = new \DateTimeImmutable( trim( (string) $input ), wp_timezone() );
		} catch ( \Exception $e ) {
			return 0;
		}

		return $date->getTimestamp();
	}

	/**
	 * What a post is armed for.
	 *
	 * @param int $post_id Post ID.
	 * @return array{at: int, by: int}|null
	 */
	public static function armed( int $post_id ): ?array {
		$at = (int) get_post_meta( $post_id, self::META_AT, true );
		if ( $at <= 0 ) {
			return null;
		}

		return array(
			'at' => $at,
			'by' => (int) get_post_meta( $post_id, self::META_BY, true ),
		);
	}

	/**
	 * Arms a post to publish itself at a time, once it is approved.
	 *
	 * @param int $post_id Post ID.
	 * @param int $at      Unix time.
	 * @param int $user_id The user arming it.
	 * @return array{at: int, by: int}|\WP_Error
	 */
	public function arm( int $post_id, int $at, int $user_id ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, Settings::post_types(), true ) ) {
			return new \WP_Error( 'axle_review_no_post', __( 'That post cannot be armed.', 'axle-review' ), array( 'status' => 404 ) );
		}

		if ( ! user_can( $user_id, self::capability(), $post_id ) ) {
			return new \WP_Error( 'axle_review_forbidden', __( 'You cannot publish this post.', 'axle-review' ), array( 'status' => 403 ) );
		}

		if ( ! in_array( $post->post_status, array( 'draft', 'pending' ), true ) ) {
			return new \WP_Error( 'axle_review_publish_status', __( 'Only a draft or a post pending review can be armed.', 'axle-review' ), array( 'status' => 409 ) );
		}

		if ( ! $this->gate->enabled_for( $post ) ) {
			return new \WP_Error( 'axle_review_publish_gate_off', __( 'Turn on the publish gate for this post type first, so there is something to wait for.', 'axle-review' ), array( 'status' => 409 ) );
		}

		$now = time();
		if ( $at < $now + MINUTE_IN_SECONDS || $at > $now + self::horizon() ) {
			return new \WP_Error( 'axle_review_publish_time', __( 'Choose a time in the future, within the next 30 days.', 'axle-review' ), array( 'status' => 400 ) );
		}

		$this->clear_event( $post_id );
		update_post_meta( $post_id, self::META_AT, $at );
		update_post_meta( $post_id, self::META_BY, $user_id );
		wp_schedule_single_event( $at, self::HOOK, array( $post_id ) );

		/**
		 * Fires after a post was armed to publish when approved.
		 *
		 * @param int $post_id Post ID.
		 * @param int $at      Unix time.
		 * @param int $user_id The user who armed it.
		 */
		do_action( 'axle_review_publish_armed', $post_id, $at, $user_id );

		return array(
			'at' => $at,
			'by' => $user_id,
		);
	}

	/**
	 * Takes the arming off a post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $reason  Why, for the action. "cancelled" when a person did it.
	 * @return bool Whether it was armed.
	 */
	public function disarm( int $post_id, string $reason = 'cancelled' ): bool {
		$armed = self::armed( $post_id );
		$this->clear_event( $post_id );
		delete_post_meta( $post_id, self::META_AT );
		delete_post_meta( $post_id, self::META_BY );

		if ( $armed ) {
			/**
			 * Fires after the arming of a post was taken off, whatever the reason.
			 *
			 * @param int    $post_id Post ID.
			 * @param string $reason  cancelled, published, status or blocked.
			 */
			do_action( 'axle_review_publish_disarmed', $post_id, $reason );
		}

		return null !== $armed;
	}

	/**
	 * Drops the scheduled event of a post.
	 *
	 * @param int $post_id Post ID.
	 */
	private function clear_event( int $post_id ): void {
		wp_clear_scheduled_hook( self::HOOK, array( $post_id ) );
	}

	/**
	 * Runs when the time comes: publishes the post if it is still approved, or says why not.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public function fire( $post_id ): void {
		$post_id = (int) $post_id;
		$armed   = self::armed( $post_id );
		$post    = get_post( $post_id );
		if ( ! $armed || ! $post instanceof \WP_Post ) {
			return;
		}

		if ( ! in_array( $post->post_status, array( 'draft', 'pending' ), true ) ) {
			$this->disarm( $post_id, 'status' );
			return;
		}

		$reason = $this->blocked_reason( $post, $armed['by'] );
		if ( '' !== $reason ) {
			$this->cancel( $post, $armed['by'], $reason );
			return;
		}

		$previous     = get_current_user_id();
		$this->firing = true;
		wp_set_current_user( $armed['by'] );
		// Only the status changes. Without this, someone who may not write unfiltered HTML would strip an embed from the approved text.
		$result = Changes::write_stored(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		wp_set_current_user( $previous );
		$this->firing = false;

		$published = get_post( $post_id );
		if ( is_wp_error( $result ) || ! $published instanceof \WP_Post || 'publish' !== $published->post_status ) {
			$this->cancel( $post, $armed['by'], __( 'WordPress did not publish it.', 'axle-review' ) );
			return;
		}

		$this->disarm( $post_id, 'published' );

		/**
		 * Fires after a post published itself because it was approved.
		 *
		 * @param \WP_Post $post    The post, now live.
		 * @param int      $user_id The user who armed it.
		 */
		do_action( 'axle_review_published_when_approved', $published, $armed['by'] );
	}

	/**
	 * Why a post cannot publish right now, empty when it can.
	 *
	 * @param \WP_Post $post    Post.
	 * @param int      $user_id The user who armed it.
	 * @return string
	 */
	public function blocked_reason( \WP_Post $post, int $user_id ): string {
		if ( ! user_can( $user_id, self::capability(), (int) $post->ID ) ) {
			return __( 'The person who armed it can no longer publish it.', 'axle-review' );
		}

		$error = $this->gate->check( $post, 'publish' );
		if ( $error ) {
			return $error->get_error_message();
		}

		$count = $this->approvals->gate_count( $post );
		if ( ! $count['met'] || $count['counted'] < 1 ) {
			return Gate::approvals_message( $count, $post );
		}

		return '';
	}

	/**
	 * Stops the arming, tells the person, and leaves the post as a draft.
	 *
	 * @param \WP_Post $post    Post.
	 * @param int      $user_id The user who armed it.
	 * @param string   $reason  Why it did not publish.
	 */
	private function cancel( \WP_Post $post, int $user_id, string $reason ): void {
		$this->disarm( (int) $post->ID, 'blocked' );

		/**
		 * Fires when an armed post did not publish because a check failed.
		 *
		 * @param \WP_Post $post    The post.
		 * @param string   $reason  Why.
		 * @param int      $user_id The user who armed it.
		 */
		do_action( 'axle_review_publish_cancelled', $post, $reason, $user_id );

		$user = get_userdata( $user_id );
		if ( ! $user || '' === (string) $user->user_email ) {
			return;
		}

		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$title   = wp_specialchars_decode( get_the_title( $post ), ENT_QUOTES );
		$subject = sprintf(
			/* translators: 1: site name, 2: post title. */
			__( '[%1$s] "%2$s" did not go live', 'axle-review' ),
			$site,
			$title
		);
		$message = sprintf(
			/* translators: 1: post title, 2: the reason, 3: edit link. */
			__( "\"%1\$s\" was set to go live when approved, but it did not.\n\n%2\$s\n\nIt is still a draft. Fix that and set the time again:\n%3\$s", 'axle-review' ),
			$title,
			$reason,
			// Not get_edit_post_link(): WP-Cron has no user, so it would be empty.
			admin_url( 'post.php?post=' . (int) $post->ID . '&action=edit' )
		);

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- One email to the person who armed the post.
		wp_mail( (string) $user->user_email, (string) apply_filters( 'axle_review_publish_cancelled_subject', $subject, $post, $reason ), (string) apply_filters( 'axle_review_publish_cancelled_message', $message, $post, $reason ) );
	}

	/**
	 * A post that is published, trashed or scheduled by hand is no longer armed.
	 *
	 * @param string $to   New status.
	 * @param string $from Old status.
	 * @param mixed  $post Post.
	 */
	public function on_status( $to, $from, $post ): void {
		if ( ! $this->firing && $post instanceof \WP_Post && $to !== $from && ! in_array( $to, array( 'draft', 'pending', 'auto-draft' ), true ) && self::armed( (int) $post->ID ) ) {
			$this->disarm( (int) $post->ID, 'status' );
		}
	}

	/**
	 * A deleted post has no event left to run.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public function on_delete( $post_id ): void {
		$this->clear_event( (int) $post_id );
	}
}
