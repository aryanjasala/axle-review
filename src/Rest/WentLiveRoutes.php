<?php
/**
 * The route for "what went live next to what was approved".
 *
 * @package AryanX\Axle\Review\Rest
 */

namespace AryanX\Axle\Review\Rest;

use AryanX\Axle\Review\Service;
use AryanX\Axle\Review\WentLive;

defined( 'ABSPATH' ) || exit;

/**
 * GET axle-review/v1/went-live?post=ID, for people who may edit that post.
 */
final class WentLiveRoutes implements Service {

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Registers the route.
	 */
	public function routes(): void {
		register_rest_route(
			GuestRoutes::NS,
			'/went-live',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'report' ),
				'permission_callback' => static fn( $request ): bool => current_user_can( 'edit_post', (int) $request->get_param( 'post' ) ),
				'args'                => array(
					'post' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
				),
			)
		);
	}

	/**
	 * The report for a post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function report( $request ) {
		$post = get_post( (int) $request->get_param( 'post' ) );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'axle_review_no_post', __( 'That post does not exist.', 'axle-review' ), array( 'status' => 404 ) );
		}

		return rest_ensure_response( WentLive::report( $post ) );
	}
}
