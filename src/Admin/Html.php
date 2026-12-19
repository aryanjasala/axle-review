<?php
/**
 * The markup the screen helpers may print.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * A short allowed list for wp_kses(), used where helper output is printed:
 * AxleUi::relative_time() and the counts in the views.
 */
final class Html {

	/**
	 * Tags and attributes the helpers build.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed(): array {
		return array(
			'time' => array(
				'class'    => true,
				'datetime' => true,
				'title'    => true,
			),
			'span' => array(
				'class' => true,
			),
		);
	}
}
