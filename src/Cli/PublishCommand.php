<?php
/**
 * Arm a post to publish itself once approved.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Cli;

use AryanX\Axle\Review\PublishWhenApproved;

defined( 'ABSPATH' ) || exit;

/**
 * Sets a draft to go live at a time, but only if it is approved and the
 * publish gate passes then. Run as a user who can publish the post.
 *
 * ## EXAMPLES
 *
 *     wp axle-review publish arm 42 --at="2027-01-05 09:00" --user=maria
 *     wp axle-review publish status 42
 *     wp axle-review publish cancel 42
 */
final class PublishCommand {

	/**
	 * Publish when approved.
	 *
	 * @var PublishWhenApproved
	 */
	private PublishWhenApproved $service;

	/**
	 * Sets up the command.
	 *
	 * @param PublishWhenApproved $service Service.
	 */
	public function __construct( PublishWhenApproved $service ) {
		$this->service = $service;
	}

	/**
	 * Arms a post to go live at a time, once it is approved.
	 *
	 * ## OPTIONS
	 *
	 * <post>
	 * : Post ID.
	 *
	 * --at=<time>
	 * : When, in the site's time zone, such as "2027-01-05 09:00", or a Unix time.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function arm( $args, $assoc_args ): void {
		$at = PublishWhenApproved::parse_time( $assoc_args['at'] ?? '' );
		if ( $at <= 0 ) {
			\WP_CLI::error( 'That time could not be read.' );
		}

		$result = $this->service->arm( (int) ( $args[0] ?? 0 ), $at, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		\WP_CLI::success( sprintf( 'Armed. It goes live at %s if it is approved and the gate passes then.', wp_date( 'Y-m-d H:i', $at ) ) );
	}

	/**
	 * Shows what a post is armed for.
	 *
	 * ## OPTIONS
	 *
	 * <post>
	 * : Post ID.
	 *
	 * @param array $args Positional arguments.
	 */
	public function status( $args ): void {
		$armed = PublishWhenApproved::armed( (int) ( $args[0] ?? 0 ) );
		\WP_CLI::line( $armed ? sprintf( 'Armed for %s by user %d.', wp_date( 'Y-m-d H:i', $armed['at'] ), $armed['by'] ) : 'Not armed.' );
	}

	/**
	 * Takes the arming off a post.
	 *
	 * ## OPTIONS
	 *
	 * <post>
	 * : Post ID.
	 *
	 * @param array $args Positional arguments.
	 */
	public function cancel( $args ): void {
		$post_id = (int) ( $args[0] ?? 0 );
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			\WP_CLI::error( 'You cannot edit this post.' );
		}

		\WP_CLI::success( $this->service->disarm( $post_id ) ? 'Cancelled.' : 'It was not armed.' );
	}
}
