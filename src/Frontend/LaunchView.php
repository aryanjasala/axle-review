<?php
/**
 * The launch address on the front end: one page that lists every draft of a launch.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Frontend;

use AryanX\Axle\Review\Admin\AxleUi;
use AryanX\Axle\Review\Launches;
use AryanX\Axle\Review\Links;
use AryanX\Axle\Review\Request;
use AryanX\Axle\Review\Service;

defined( 'ABSPATH' ) || exit;

/**
 * ?axle_review_launch=<token>. The page shows each draft with where it stands
 * and a button to open it on its own review link. It has no forms and sets no
 * cookies; a wrong or dead address looks the same as any refused review link.
 */
final class LaunchView implements Service {

	/**
	 * Launches.
	 *
	 * @var Launches
	 */
	private Launches $launches;

	/**
	 * Sets up the view.
	 *
	 * @param Launches $launches Launches.
	 */
	public function __construct( Launches $launches ) {
		$this->launches = $launches;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_action( 'template_redirect', array( $this, 'template_redirect' ), 0 );
		add_filter( 'wp_robots', array( $this, 'robots' ), 99 );
	}

	/**
	 * Registers the query variable.
	 *
	 * @param mixed $vars Query variables.
	 * @return array
	 */
	public function query_vars( $vars ): array {
		$vars   = (array) $vars;
		$vars[] = Launches::QUERY_VAR;
		return $vars;
	}

	/**
	 * Keeps the launch address out of search engines.
	 *
	 * @param mixed $robots Robots directives.
	 * @return array
	 */
	public function robots( $robots ): array {
		$robots = (array) $robots;
		if ( Request::has( Launches::QUERY_VAR ) ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}

		return $robots;
	}

	/**
	 * Prints the launch page, or the refused page, and stops.
	 */
	public function template_redirect(): void {
		if ( ! Request::has( Launches::QUERY_VAR ) ) {
			return;
		}

		$launch = $this->launches->find_by_token( Request::text( Launches::QUERY_VAR ) );
		if ( ! $launch || ! Launches::open( $launch ) || \AryanX\Axle\Review\Settings::paused() ) {
			AxleUi::guest_page(
				array(
					'title'  => __( 'This link does not open', 'axle-review' ),
					'error'  => esc_html__( 'This link has expired, been turned off, or is not right. Ask the person who sent it for a new one.', 'axle-review' ),
					'status' => 404,
				)
			);
			exit;
		}

		AxleUi::guest_page(
			array(
				'title' => (string) $launch['name'],
				'body'  => $this->body( $launch, Request::text( Launches::QUERY_VAR ) ),
			)
		);
		exit;
	}

	/**
	 * The page's content: the roll-up and one row per draft.
	 *
	 * @param array  $launch Launch.
	 * @param string $token  Launch token from the address.
	 * @return string HTML.
	 */
	private function body( array $launch, string $token ): string {
		$state  = $this->launches->state( $launch, $token );
		$labels = array(
			'approved' => __( 'Approved', 'axle-review' ),
			'edited'   => __( 'Edited since approval', 'axle-review' ),
			'changes'  => __( 'Changes requested', 'axle-review' ),
			'waiting'  => __( 'Waiting for your answer', 'axle-review' ),
			'gone'     => __( 'No longer available', 'axle-review' ),
		);

		$html  = '<h2 style="margin-top:0">' . esc_html( (string) $launch['name'] ) . '</h2>';
		$html .= '<p>' . esc_html( $state['approved'] ? __( 'Everything in this launch is approved.', 'axle-review' ) : $state['text'] ) . '</p>';
		$html .= '<ul class="axle-launch">';
		foreach ( $state['posts'] as $item ) {
			$label = $item['live'] ? __( 'Already live', 'axle-review' ) : ( $labels[ $item['state'] ] ?? '' );
			$title = '' === $item['title'] ? __( '(no title)', 'axle-review' ) : $item['title'];
			$title = empty( $item['hidden'] ) ? $title : __( 'Draft no longer shared', 'axle-review' );
			$html .= '<li><strong>' . esc_html( $title ) . '</strong><br>' . esc_html( $label );
			if ( ! $item['live'] && 'gone' !== $item['state'] && $item['open'] ) {
				$html .= ' <a class="button" href="' . esc_url( Links::url( Launches::member_token( $token, (int) $item['post'] ) ) ) . '">' . esc_html__( 'Open', 'axle-review' ) . '</a>';
			}
			$html .= '</li>';
		}

		return $html . '</ul>';
	}
}
