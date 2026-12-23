<?php
/**
 * One reminder for a review link with a review-by date.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review;

defined( 'ABSPATH' ) || exit;

/**
 * A link can carry a review-by date. When the reviewer has not answered a
 * day before it (axle_review_reminder_lead), they get one reminder, if the
 * link has an email address: the plugin keeps no other way to reach them.
 *
 * Only a hash of each link is stored, so the reminder carries a new link, as
 * Ask again does, and the earlier link stops working. A link is reminded at
 * most once: the reminder time is claimed before the email goes out, so two
 * cron runs at once cannot both send it.
 */
final class Reminders implements Service {

	/**
	 * Links.
	 *
	 * @var Links
	 */
	private Links $links;

	/**
	 * Events.
	 *
	 * @var Events
	 */
	private Events $events;

	/**
	 * Approvals, to know which teams have not answered.
	 *
	 * @var Approvals|null
	 */
	private ?Approvals $approvals;

	/**
	 * The gate, to know whether a post waits for its teams at all.
	 *
	 * @var Gate|null
	 */
	private ?Gate $gate;

	/**
	 * Sets up the reminders.
	 *
	 * @param Links          $links     Links.
	 * @param Events         $events    Events.
	 * @param Approvals|null $approvals Approvals.
	 * @param Gate|null      $gate      Gate.
	 */
	public function __construct( Links $links, Events $events, ?Approvals $approvals = null, ?Gate $gate = null ) {
		$this->gate      = $gate;
		$this->links     = $links;
		$this->events    = $events;
		$this->approvals = $approvals;
	}

	/**
	 * Hooks the hourly run.
	 */
	public function register(): void {
		add_action( Schema::REMIND_HOOK, array( $this, 'run' ) );
	}

	/**
	 * The hourly run.
	 */
	public function run(): void {
		$this->send_due();
	}

	/**
	 * How long before the review-by time the reminder goes out.
	 *
	 * @return int Seconds.
	 */
	public static function lead(): int {
		/**
		 * Filters how long before a link's review-by time its one reminder goes
		 * out, when the reviewer has not answered.
		 *
		 * @param int $seconds Default 1 day, between 1 hour and 7 days.
		 */
		return max( HOUR_IN_SECONDS, min( WEEK_IN_SECONDS, (int) apply_filters( 'axle_review_reminder_lead', DAY_IN_SECONDS ) ) );
	}

	/**
	 * Sends every reminder that is due.
	 *
	 * @param int|null $now Unix time, for tests.
	 * @return int Reminders sent.
	 */
	public function send_due( ?int $now = null ): int {
		$now  = null === $now ? time() : $now;
		$sent = 0;
		foreach ( $this->links->due_reminders( $now, self::lead() ) as $link ) {
			if ( $this->links->claim_reminder( (int) $link['id'], $now ) && $this->remind( $link ) ) {
				++$sent;
			}
		}

		return $sent + $this->send_to_missing_teams( $now );
	}

	/**
	 * A team link without a date of its own is reminded when the post's
	 * review-by date comes up and its team has still not approved.
	 *
	 * @param int $now Unix time.
	 * @return int Reminders sent.
	 */
	private function send_to_missing_teams( int $now ): int {
		if ( ! $this->approvals ) {
			return 0;
		}

		$sent = 0;
		foreach ( $this->links->posts_due( $now, self::lead() ) as $post_id => $review_by ) {
			$post = get_post( (int) $post_id );
			if ( ! $post || in_array( $post->post_status, Links::dead_statuses(), true ) ) {
				continue;
			}

			$missing = $this->missing_teams( $post );
			if ( ! $missing ) {
				continue;
			}

			foreach ( $this->links->for_post( (int) $post->ID ) as $link ) {
				if ( 'active' !== $link['status'] || '' !== $link['decision'] || '' === $link['email'] || '' !== (string) $link['review_by'] || '' !== (string) $link['reminded_at'] ) {
					continue;
				}
				// As for dated links: none straight after the link was sent.
				if ( (int) strtotime( (string) $link['created_at'] . ' UTC' ) > $now - HOUR_IN_SECONDS || ! isset( $missing[ Approvals::team_key( (string) $link['label'] ) ] ) ) {
					continue;
				}

				$link['review_by'] = (string) $review_by;
				if ( $this->links->claim_reminder( (int) $link['id'], $now ) && $this->remind( $link ) ) {
					++$sent;
				}
			}
		}

		return $sent;
	}

	/**
	 * The teams a post still waits for.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string, string> Key => name.
	 */
	private function missing_teams( \WP_Post $post ): array {
		if ( ! $this->approvals || ! $this->gate || ! $this->gate->enabled_for( $post ) || ! Approvals::required_teams( $post ) ) {
			return array();
		}

		$missing = array();
		foreach ( $this->approvals->gate_count( $post )['missing'] as $team ) {
			$missing[ Approvals::team_key( $team ) ] = $team;
		}

		return $missing;
	}

	/**
	 * Sends one reminder, with a new link.
	 *
	 * @param array $link Link.
	 * @return bool Whether the email went out.
	 */
	public function remind( array $link ): bool {
		$to = (string) $link['email'];
		if ( '' === $to || ! is_email( $to ) ) {
			return false;
		}

		$current = $this->links->get( (int) $link['id'] );
		if ( ! $current || 'active' !== $current['status'] ) {
			return false;
		}

		// The new token only replaces the old one once the email is out, so a failed send never leaves the reviewer without a working link.
		$token = Links::new_token();
		$url   = Links::url( $token );

		$post    = get_post( (int) $link['post_id'] );
		$creator = (int) $link['created_by'] ? get_userdata( (int) $link['created_by'] ) : false;
		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$title   = $post ? wp_specialchars_decode( get_the_title( $post ), ENT_QUOTES ) : '';
		$by      = Links::review_by_label( $link );
		$until   = (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( (string) $link['expires_at'] . ' UTC' ) );
		$asker   = $creator && '' !== (string) $creator->display_name ? (string) $creator->display_name : $site;

		/* translators: 1: site name, 2: post title, 3: review-by date. */
		$subject = sprintf( __( '[%1$s] Reminder: please review "%2$s" by %3$s', 'axle-review' ), $site, $title, $by );
		$message = sprintf(
			/* translators: 1: who asked, 2: post title, 3: review-by date, 4: new link, 5: the date the link stops working. */
			__( "%1\$s asked you to review \"%2\$s\" by %3\$s, and you have not answered yet.\n\nOpen it here:\n%4\$s\n\nThis link replaces the one in the earlier email. It works until %5\$s.", 'axle-review' ),
			$asker,
			$title,
			$by,
			$url,
			$until
		);

		$waiting = $post ? $this->missing_teams( $post ) : array();
		$team    = $waiting[ Approvals::team_key( (string) $link['label'] ) ] ?? '';
		if ( '' !== $team ) {
			/* translators: %s: team name, such as "Legal". */
			$message .= "\n\n" . sprintf( __( 'This post cannot be published until %s approves it.', 'axle-review' ), $team );
		}

		$context = array( 'link' => $link );
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- One reminder per link, to its reviewer.
		$mailed = (bool) wp_mail( $to, Alerts::subject( $subject, 'reminder', $context ), Alerts::message( $message, 'reminder', $context ) );
		if ( $mailed ) {
			$this->links->set_token( (int) $link['id'], $token );
			$this->events->add( (int) $link['id'], 'reminder' );
		} else {
			$this->links->release_reminder( (int) $link['id'] );
		}

		/**
		 * Fires after a link's one reminder was sent.
		 *
		 * @param array $link    The link, before its new token.
		 * @param bool  $emailed Whether the email went out.
		 */
		do_action( 'axle_review_reminder_sent', $link, $mailed );

		return $mailed;
	}
}
