<?php
/**
 * The launch commands.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Cli;

use AryanX\Axle\Review\Launches;

defined( 'ABSPATH' ) || exit;

/**
 * One review link for drafts that go out together.
 *
 * ## EXAMPLES
 *
 *     wp axle-review launch create "Spring launch" 12 15 18 --expires=7d
 *     wp axle-review launch list
 *     wp axle-review launch status 3
 *     wp axle-review launch revoke 3
 */
final class LaunchCommand {

	/**
	 * Launches.
	 *
	 * @var Launches
	 */
	private Launches $launches;

	/**
	 * Sets up the command.
	 *
	 * @param Launches $launches Launches.
	 */
	public function __construct( Launches $launches ) {
		$this->launches = $launches;
	}

	/**
	 * Makes a launch and prints its address once.
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : Name of the launch.
	 *
	 * <post>...
	 * : Two or more post IDs.
	 *
	 * [--expires=<days>]
	 * : Days the link works. Default 7.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function create( $args, $assoc_args ): void {
		$name    = (string) array_shift( $args );
		$created = $this->launches->create(
			array(
				'name'    => $name,
				'posts'   => $args,
				'expires' => (int) ( $assoc_args['expires'] ?? 7 ) * DAY_IN_SECONDS,
			)
		);
		if ( is_wp_error( $created ) ) {
			\WP_CLI::error( $created->get_error_message() );
		}

		\WP_CLI::success( 'Launch ' . $created['id'] . ' made. The address is not shown again:' );
		\WP_CLI::line( $created['url'] );
	}

	/**
	 * Lists launches.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml. Default table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function list( $args, $assoc_args ): void {
		unset( $args );
		$rows = array();
		foreach ( $this->launches->all( 5000 ) as $launch ) {
			$state  = $this->launches->state( $launch );
			$rows[] = array(
				'id'       => $launch['id'],
				'name'     => $launch['name'],
				'posts'    => count( $launch['members'] ),
				'approved' => $state['ready'] . '/' . $state['total'],
				'status'   => '' !== $launch['revoked_at'] ? 'revoked' : ( Launches::open( $launch ) ? 'open' : 'expired' ),
			);
		}

		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'id', 'name', 'posts', 'approved', 'status' ) );
	}

	/**
	 * Shows where each post of a launch stands.
	 *
	 * ## OPTIONS
	 *
	 * <launch>
	 * : Launch ID.
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml. Default table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function status( $args, $assoc_args ): void {
		$launch = $this->launches->get( (int) ( $args[0] ?? 0 ) );
		if ( ! $launch ) {
			\WP_CLI::error( 'That launch does not exist.' );
		}

		$state  = $this->launches->state( $launch );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'table' === $format ) {
			\WP_CLI::log( $state['approved'] ? 'Every post is approved.' : $state['text'] );
		}
		\WP_CLI\Utils\format_items( $format, $state['posts'], array( 'post', 'title', 'state', 'status' ) );
	}

	/**
	 * Turns a launch off, with the link of each of its posts.
	 *
	 * ## OPTIONS
	 *
	 * <launch>
	 * : Launch ID.
	 *
	 * @param array $args Positional arguments.
	 */
	public function revoke( $args ): void {
		if ( ! $this->launches->revoke( (int) ( $args[0] ?? 0 ), 0 ) ) {
			\WP_CLI::error( 'That launch does not exist or is already revoked.' );
		}

		\WP_CLI::success( 'Launch revoked.' );
	}
}
