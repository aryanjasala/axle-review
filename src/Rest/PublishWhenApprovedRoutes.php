<?php
/**
 * The routes to arm a post to publish itself once approved.
 *
 * @package AryanX\Axle\Review\Rest
 */

namespace AryanX\Axle\Review\Rest;

use AryanX\Axle\Review\PublishWhenApproved;
use AryanX\Axle\Review\Service;

defined( 'ABSPATH' ) || exit;

/**
 * GET and POST axle-review/v1/publish-when-approved, DELETE to cancel.
 */
final class PublishWhenApprovedRoutes implements Service {

	/**
	 * Publish when approved.
	 *
	 * @var PublishWhenApproved
	 */
	private PublishWhenApproved $service;

	/**
	 * Sets up the routes.
	 *
	 * @param PublishWhenApproved $service Service.
	 */
	public function __construct( PublishWhenApproved $service ) {
		$this->service = $service;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public function routes(): void {
		$post = array(
			'type'     => 'integer',
			'required' => true,
			'minimum'  => 1,
		);

		register_rest_route(
			GuestRoutes::NS,
			'/publish-when-approved',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'read' ),
					'permission_callback' => static fn( $request ): bool => current_user_can( 'edit_post', (int) $request->get_param( 'post' ) ),
					'args'                => array( 'post' => $post ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'arm' ),
					'permission_callback' => static fn( $request ): bool => current_user_can( PublishWhenApproved::capability(), (int) $request->get_param( 'post' ) ),
					'args'                => array(
						'post' => $post,
						'at'   => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'cancel' ),
					'permission_callback' => static fn( $request ): bool => current_user_can( 'edit_post', (int) $request->get_param( 'post' ) ),
					'args'                => array( 'post' => $post ),
				),
			)
		);
	}

	/**
	 * What a post is armed for.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function read( $request ) {
		return rest_ensure_response( self::shape( PublishWhenApproved::armed( (int) $request->get_param( 'post' ) ) ) );
	}

	/**
	 * Arms a post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function arm( $request ) {
		$at = PublishWhenApproved::parse_time( $request->get_param( 'at' ) );
		if ( $at <= 0 ) {
			return new \WP_Error( 'axle_review_publish_time', __( 'That time could not be read.', 'axle-review' ), array( 'status' => 400 ) );
		}

		$result = $this->service->arm( (int) $request->get_param( 'post' ), $at, get_current_user_id() );

		return is_wp_error( $result ) ? $result : rest_ensure_response( self::shape( $result ) );
	}

	/**
	 * Takes the arming off.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function cancel( $request ) {
		$this->service->disarm( (int) $request->get_param( 'post' ) );

		return rest_ensure_response( self::shape( null ) );
	}

	/**
	 * The response body.
	 *
	 * @param array|null $armed at and by, or null.
	 * @return array{armed: bool, at: string, by: int}
	 */
	private static function shape( ?array $armed ): array {
		return array(
			'armed' => null !== $armed,
			'at'    => $armed ? gmdate( 'c', (int) $armed['at'] ) : '',
			'by'    => $armed ? (int) $armed['by'] : 0,
		);
	}
}
