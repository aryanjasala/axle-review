<?php
/**
 * The changes command: working copies of live posts.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Cli;

use AryanX\Axle\Review\Changes;

defined( 'ABSPATH' ) || exit;

/**
 * Ask for review of a change to a live post, publish it, discard it, or undo
 * the last published change. WP-CLI is a trusted context: capabilities are not
 * checked, and the publish gate is.
 *
 * ## EXAMPLES
 *
 *     wp axle-review change request 42
 *     wp axle-review change list
 *     wp axle-review change publish 57 --user=maria
 *     wp axle-review change discard 57
 *     wp axle-review change undo 42
 */
final class ChangeCommand {

	/**
	 * Working copies.
	 *
	 * @var Changes
	 */
	private Changes $changes;

	/**
	 * Sets up the command.
	 *
	 * @param Changes $changes Working copies.
	 */
	public function __construct( Changes $changes ) {
		$this->changes = $changes;
	}

	/**
	 * Makes a working copy of a published post.
	 *
	 * ## OPTIONS
	 *
	 * <post>
	 * : ID of the live post.
	 *
	 * [--porcelain]
	 * : Print only the copy's ID.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function request( $args, $assoc_args ): void {
		$result = $this->changes->request( (int) ( $args[0] ?? 0 ), get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		if ( ! empty( $assoc_args['porcelain'] ) ) {
			\WP_CLI::line( (string) $result['copy'] );
			return;
		}

		\WP_CLI::success( sprintf( 'Working copy %d made for post %d. Create review links on it, then publish the change.', $result['copy'], $result['original'] ) );
	}

	/**
	 * Lists the working copies.
	 *
	 * ## OPTIONS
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
	 *   - ids
	 *   - count
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function list( $args, $assoc_args ): void {
		unset( $args );
		$copies = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => 'any',
				'meta_key'       => Changes::META_OF, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A rare meta key, on demand.
				'posts_per_page' => 100,
			)
		);

		$rows = array();
		foreach ( $copies as $copy ) {
			$original = Changes::original_of( (int) $copy->ID );
			$rows[]   = array(
				'copy'     => (int) $copy->ID,
				'original' => $original,
				'title'    => get_the_title( $copy ),
				'status'   => $copy->post_status,
				'live'     => $original ? get_post_status( $original ) : 'gone',
			);
		}

		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', array_column( $rows, 'copy' ) ) );
			return;
		}

		\WP_CLI\Utils\format_items( $format, $rows, array( 'copy', 'original', 'title', 'status', 'live' ) );
	}

	/**
	 * Publishes the change: merges a working copy into its live post.
	 *
	 * ## OPTIONS
	 *
	 * <copy>
	 * : ID of the working copy.
	 *
	 * [--overwrite]
	 * : Publish the copy as it is, replacing every edit made to the live post after the copy was made.
	 *
	 * [--keep-live=<ids>]
	 * : Comma separated conflict ids (see "change plan") where the live post's version stays, such as block:0,title.
	 *
	 * [--use-copy=<ids>]
	 * : Comma separated conflict ids where the copy's version wins, or "all".
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function publish( $args, $assoc_args ): void {
		$copy    = (int) ( $args[0] ?? 0 );
		$resolve = array();
		$ids     = static fn( $value ): array => array_filter( array_map( 'trim', explode( ',', (string) $value ) ) );
		foreach ( $ids( $assoc_args['use-copy'] ?? '' ) as $id ) {
			if ( 'all' === $id ) {
				foreach ( (array) ( $this->plan_of( $copy )['conflicts'] ?? array() ) as $conflict ) {
					$resolve[ (string) $conflict['id'] ] = 'copy';
				}
				continue;
			}
			$resolve[ $id ] = 'copy';
		}
		foreach ( $ids( $assoc_args['keep-live'] ?? '' ) as $id ) {
			$resolve[ $id ] = 'live';
		}

		$result = $this->changes->publish( $copy, get_current_user_id(), ! empty( $assoc_args['overwrite'] ), $resolve );
		if ( is_wp_error( $result ) ) {
			$data    = (array) $result->get_error_data();
			$message = $result->get_error_message();
			if ( ! empty( $data['conflicts'] ) ) {
				$message .= ' Conflicts: ' . implode( ', ', array_column( $data['conflicts'], 'id' ) ) . '. Use --keep-live or --use-copy with these ids, or --overwrite.';
			}
			\WP_CLI::error( $message );
		}

		\WP_CLI::success( sprintf( 'Published the change to post %d. %d live edits kept, %d notes moved. Undo it with: wp axle-review change undo %d', $result['original'], $result['kept'], $result['notes'], $result['original'] ) );
	}

	/**
	 * Shows what publishing would do about edits made to the live post since the copy was made.
	 *
	 * ## OPTIONS
	 *
	 * <copy>
	 * : ID of the working copy.
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml. Default table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function plan( $args, $assoc_args ): void {
		$plan = $this->plan_of( (int) ( $args[0] ?? 0 ) );
		if ( ! $plan ) {
			\WP_CLI::error( 'This is not a working copy of a live post.' );
		}

		$format = (string) ( $assoc_args['format'] ?? 'table' );
		// Other formats are read by scripts, so they get the list alone, empty or not.
		if ( 'table' === $format ) {
			\WP_CLI::log( sprintf( '%d live edits would be kept. %d parts were changed on both sides.', (int) $plan['kept'], count( $plan['conflicts'] ) ) );
		}
		if ( $plan['conflicts'] || 'table' !== $format ) {
			\WP_CLI\Utils\format_items( $format, $plan['conflicts'], array( 'id', 'label', 'live', 'copy' ) );
		}
	}

	/**
	 * The plan for a copy, or an empty array when the ID is not a copy.
	 *
	 * @param int $copy_id Copy ID.
	 * @return array
	 */
	private function plan_of( int $copy_id ): array {
		$copy     = get_post( $copy_id );
		$original = $copy instanceof \WP_Post ? get_post( Changes::original_of( $copy_id ) ) : null;

		return $copy instanceof \WP_Post && $original instanceof \WP_Post ? $this->changes->plan( $copy, $original ) : array();
	}

	/**
	 * Deletes a working copy and its links. The live post is not touched.
	 *
	 * ## OPTIONS
	 *
	 * <copy>
	 * : ID of the working copy.
	 *
	 * @param array $args Positional arguments.
	 */
	public function discard( $args ): void {
		$result = $this->changes->discard( (int) ( $args[0] ?? 0 ), get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		\WP_CLI::success( 'Working copy deleted.' );
	}

	/**
	 * Puts a live post back to how it was before its last published change.
	 *
	 * ## OPTIONS
	 *
	 * <post>
	 * : ID of the live post.
	 *
	 * [--overwrite]
	 * : Undo even though the post was edited after the change went live.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function undo( $args, $assoc_args ): void {
		$result = $this->changes->undo( (int) ( $args[0] ?? 0 ), get_current_user_id(), ! empty( $assoc_args['overwrite'] ) );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		\WP_CLI::success( 'The change was undone.' );
	}
}
