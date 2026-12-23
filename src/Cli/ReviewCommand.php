<?php
/**
 * The review state command.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Cli;

use AryanX\Axle\Review\Approvals;
use AryanX\Axle\Review\WentLive;

defined( 'ABSPATH' ) || exit;

/**
 * Shows who approved a draft, who asked for changes, and whether an approval
 * is out of date because the post was edited afterwards. Reviewers decide
 * from their own link: there is no command that approves for them.
 *
 * ## EXAMPLES
 *
 *     wp axle-review review status 42
 *     wp axle-review review status 42 --format=json
 */
final class ReviewCommand {

	/**
	 * Approvals.
	 *
	 * @var Approvals
	 */
	private Approvals $approvals;

	/**
	 * Sets up the command.
	 *
	 * @param Approvals $approvals Approvals.
	 */
	public function __construct( Approvals $approvals ) {
		$this->approvals = $approvals;
	}

	/**
	 * Shows or sets the teams that must each approve one post.
	 *
	 * ## OPTIONS
	 *
	 * <post>
	 * : Post ID.
	 *
	 * [<team>...]
	 * : The post's own list. Leave out to print the list in force.
	 *
	 * [--clear]
	 * : Remove the post's own list, so it follows its post type or the site.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-review review teams 42 Legal Client
	 *     wp axle-review review teams 42 --clear
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function teams( $args, $assoc_args ): void {
		$post = get_post( (int) ( $args[0] ?? 0 ) );
		if ( ! $post ) {
			\WP_CLI::error( 'That post does not exist.' );
		}

		$teams = array_slice( $args, 1 );
		if ( $teams || ! empty( $assoc_args['clear'] ) ) {
			Approvals::save_post_teams( (int) $post->ID, $teams );
		}

		$teams = Approvals::required_teams( $post );
		\WP_CLI::line( $teams ? implode( ', ', $teams ) : 'No team has to approve this post.' );
	}

	/**
	 * Shows the review state of a post, one row per reviewer.
	 *
	 * ## OPTIONS
	 *
	 * <post>
	 * : Post ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function status( $args, $assoc_args ): void {
		$post = get_post( (int) ( $args[0] ?? 0 ) );
		if ( ! $post ) {
			\WP_CLI::error( 'That post does not exist.' );
		}

		$state  = $this->approvals->post_state( $post );
		$format = (string) ( $assoc_args['format'] ?? 'table' );

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $state ) );
			return;
		}

		if ( 'table' === $format ) {
			\WP_CLI::line( '' === $state['text'] ? 'Nobody was asked to review this post.' : $state['text'] );
			if ( ! $state['revisions'] ) {
				\WP_CLI::line( 'Revisions are off for this post, so reviewers see which blocks changed but not the earlier text.' );
			}
		}

		$rows = array_map(
			static fn( $item ) => array(
				'link'     => $item['link'],
				'label'    => $item['label'],
				'reviewer' => $item['reviewer'],
				'decision' => '' === $item['decision'] ? 'none' : $item['decision'],
				'decided'  => $item['decided'],
				'edited'   => $item['edited'] ? 'yes' : 'no',
				'comment'  => $item['comment'],
			),
			$state['decisions']
		);

		\WP_CLI\Utils\format_items( $format, $rows, array( 'link', 'label', 'reviewer', 'decision', 'decided', 'edited', 'comment' ) );
	}

	/**
	 * Compares each approval of a post with the text that went live.
	 *
	 * @subcommand went-live
	 *
	 * ## OPTIONS
	 *
	 * <post>
	 * : Post ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function went_live( $args, $assoc_args ): void {
		$post = get_post( (int) ( $args[0] ?? 0 ) );
		if ( ! $post ) {
			\WP_CLI::error( 'That post does not exist.' );
		}

		$report = WentLive::report( $post );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $report ) );
			return;
		}

		if ( 'table' === $format ) {
			if ( ! $report['approvals'] ) {
				\WP_CLI::line( 'No approval of this post kept its text.' );
				return;
			}
			\WP_CLI::line( 'recorded' === $report['live']['source'] ? 'Compared with the text kept when the post went live.' : 'No live text was kept for this post: compared with the post as it is now.' );
		}

		$rows = array();
		foreach ( $report['approvals'] as $approval ) {
			if ( $approval['same'] ) {
				$rows[] = array(
					'reviewer'      => $approval['reviewer'],
					'approved'      => $approval['at'],
					'state'         => 'same',
					'block'         => '',
					'approved_text' => '',
					'live_text'     => '',
				);
			}
			foreach ( $approval['rows'] as $row ) {
				$rows[] = array(
					'reviewer'      => $approval['reviewer'],
					'approved'      => $approval['at'],
					'state'         => $row['state'],
					'block'         => $row['label'],
					'approved_text' => $row['approved'],
					'live_text'     => $row['live'],
				);
			}
		}

		\WP_CLI\Utils\format_items( $format, $rows, array( 'reviewer', 'approved', 'state', 'block', 'approved_text', 'live_text' ) );
	}
}
