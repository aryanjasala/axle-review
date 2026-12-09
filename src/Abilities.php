<?php
/**
 * Abilities: read notes and check publish readiness.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Axle Review's abilities, for agents through the MCP adapter and
 * anything else through /wp-abilities/v1/. They only read: list-notes needs
 * the inbox capability and returns notes on posts the user may edit, and the
 * others check edit_post on the post they read. None returns review links or
 * a reviewer's email address. Notes, review links and changes to live pages
 * are worked in wp-admin and WP-CLI, and only a reviewer can approve, through
 * their own link.
 */
final class Abilities implements Service {

	public const CATEGORY = 'axle-review';

	/**
	 * Notes.
	 *
	 * @var Notes
	 */
	private Notes $notes;

	/**
	 * Gate.
	 *
	 * @var Gate
	 */
	private Gate $gate;

	/**
	 * Sets up the abilities.
	 *
	 * @param Notes $notes Notes.
	 * @param Gate  $gate  Gate.
	 */
	public function __construct( Notes $notes, Gate $gate ) {
		$this->notes = $notes;
		$this->gate  = $gate;
	}

	/**
	 * Hooks into the Abilities API when WordPress has it.
	 */
	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers the Axle Review category the abilities belong to.
	 */
	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Axle Review', 'axle-review' ),
				'description' => __( 'Read editorial notes and check whether posts are ready to publish.', 'axle-review' ),
			)
		);
	}

	/**
	 * Registers the read-only list-notes, get-note-thread and
	 * get-publish-readiness abilities.
	 */
	public function register_abilities(): void {
		$note_schema = self::note_schema();
		$inbox       = static fn(): bool => current_user_can( Settings::inbox_capability() );
		$note_id     = array(
			'type'                 => 'object',
			'properties'           => array(
				'id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);

		$this->ability(
			'list-notes',
			__( 'List notes', 'axle-review' ),
			__( 'Editorial notes (block Notes) across the site, newest first. Filter by status (unresolved, resolved, all), post, post type, a mentioned user, notes from reviewers, or a start date.', 'axle-review' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'status'    => array(
						'type'    => 'string',
						'enum'    => array( 'unresolved', 'resolved', 'all' ),
						'default' => 'unresolved',
					),
					'post'      => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'post_type' => array( 'type' => 'string' ),
					'mentions'  => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => __( 'User ID. Only notes that mention this user (WordPress 7.1+).', 'axle-review' ),
					),
					'guests'    => array(
						'type'        => 'boolean',
						'description' => __( 'Only notes left by reviewers through a link.', 'axle-review' ),
					),
					'since'     => array(
						'type'        => 'string',
						'description' => __( 'Only notes from this date and time on (anything strtotime() reads).', 'axle-review' ),
					),
					'page'      => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page'  => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
				),
				'additionalProperties' => false,
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'total' => array( 'type' => 'integer' ),
					'notes' => array(
						'type'  => 'array',
						'items' => $note_schema,
					),
				),
			),
			array( $this, 'list_notes' ),
			$inbox,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'get-note-thread',
			__( 'Get a note thread', 'axle-review' ),
			__( 'A note with its replies, the block it is on (name, path and text) and its status history.', 'axle-review' ),
			$note_id,
			array(
				'type'       => 'object',
				'properties' => array(
					'note'    => $note_schema,
					'replies' => array(
						'type'  => 'array',
						'items' => $note_schema,
					),
					'block'   => array( 'type' => array( 'object', 'null' ) ),
					'history' => array( 'type' => 'array' ),
				),
			),
			array( $this, 'get_thread' ),
			array( $this, 'can_edit_note' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'get-publish-readiness',
			__( 'Get publish readiness', 'axle-review' ),
			__( 'Open notes on a post and whether the publish gate would hold it back.', 'axle-review' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'post' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'required'             => array( 'post' ),
				'additionalProperties' => false,
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'post'         => array( 'type' => 'integer' ),
					'gate_enabled' => array( 'type' => 'boolean' ),
					'would_block'  => array( 'type' => 'boolean' ),
					'open_notes'   => array( 'type' => 'integer' ),
					'blocking'     => array(
						'type'  => 'array',
						'items' => $note_schema,
					),
					'approvals'    => array(
						'type'       => array( 'object', 'null' ),
						'properties' => array(
							'required' => array( 'type' => 'integer' ),
							'counted'  => array( 'type' => 'integer' ),
						),
					),
				),
			),
			array( $this, 'readiness' ),
			array( $this, 'can_edit_input_post' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);
	}

	/**
	 * Registers one ability.
	 *
	 * @param string   $name        Name without the category.
	 * @param string   $label       Label.
	 * @param string   $description Description.
	 * @param array    $input       Input schema.
	 * @param array    $output      Output schema.
	 * @param callable $execute     Execute callback.
	 * @param callable $permission  Permission callback.
	 * @param array    $annotations Annotations.
	 */
	private function ability( string $name, string $label, string $description, array $input, array $output, callable $execute, callable $permission, array $annotations ): void {
		wp_register_ability(
			self::CATEGORY . '/' . $name,
			array(
				'label'               => $label,
				'description'         => $description,
				'category'            => self::CATEGORY,
				'input_schema'        => $input,
				'output_schema'       => $output,
				'execute_callback'    => $execute,
				'permission_callback' => $permission,
				'meta'                => array(
					'annotations'  => $annotations,
					'show_in_rest' => true,
					'public'       => true,
					'mcp'          => array( 'public' => true ),
				),
			)
		);
	}

	/**
	 * JSON schema of one note, as the abilities return it.
	 *
	 * @return array
	 */
	public static function note_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'         => array( 'type' => 'integer' ),
				'post_id'    => array( 'type' => 'integer' ),
				'post_title' => array( 'type' => 'string' ),
				'parent'     => array( 'type' => 'integer' ),
				'author'     => array( 'type' => 'string' ),
				'user_id'    => array( 'type' => 'integer' ),
				'guest'      => array( 'type' => 'boolean' ),
				'status'     => array( 'type' => 'string' ),
				'content'    => array( 'type' => 'string' ),
				'text'       => array( 'type' => 'string' ),
				'date'       => array( 'type' => 'string' ),
				'block'      => array( 'type' => 'string' ),
				'mentions'   => array(
					'type'  => 'array',
					'items' => array( 'type' => 'integer' ),
				),
			),
		);
	}

	/**
	 * Permission: may edit the post in the input.
	 *
	 * @param array|null $input Input.
	 * @return bool
	 */
	public function can_edit_input_post( $input = null ): bool {
		$input = (array) $input;
		return current_user_can( 'edit_post', (int) ( $input['post'] ?? 0 ) );
	}

	/**
	 * Permission: may edit the post of the note.
	 *
	 * @param array|null $input Input.
	 * @return bool
	 */
	public function can_edit_note( $input = null ): bool {
		$input = (array) $input;
		$note  = Notes::get( (int) ( $input['id'] ?? 0 ) );
		return $note && current_user_can( 'edit_post', (int) $note->comment_post_ID );
	}

	/**
	 * Execute: list-notes.
	 *
	 * @param array|null $input Input.
	 * @return array
	 */
	public function list_notes( $input = null ): array {
		$input = (array) $input;
		$since = isset( $input['since'] ) ? strtotime( (string) $input['since'] ) : false;
		$args  = array(
			'status'    => (string) ( $input['status'] ?? 'unresolved' ),
			'post_id'   => (int) ( $input['post'] ?? 0 ),
			'post_type' => (string) ( $input['post_type'] ?? '' ),
			'mentions'  => Notes::has_mentions() ? (int) ( $input['mentions'] ?? 0 ) : 0,
			'guests'    => ! empty( $input['guests'] ),
			'since'     => false === $since ? 0 : $since,
			'page'      => (int) ( $input['page'] ?? 1 ),
			'per_page'  => (int) ( $input['per_page'] ?? 20 ),
		);
		// Neither the notes nor their number, for a post or post type this user cannot edit.
		if ( $args['post_id'] && ! current_user_can( 'edit_post', $args['post_id'] ) ) {
			return array(
				'total' => 0,
				'notes' => array(),
			);
		}
		$args['reader'] = Notes::reader();

		$found = $this->notes->query( $args );
		$notes = array();
		foreach ( $found['items'] as $note ) {
			if ( current_user_can( 'edit_post', (int) $note->comment_post_ID ) ) {
				$notes[] = Notes::to_array( $note );
			}
		}

		return array(
			'total' => $found['total'],
			'notes' => $notes,
		);
	}

	/**
	 * Execute: get-note-thread.
	 *
	 * @param array|null $input Input.
	 * @return array|\WP_Error
	 */
	public function get_thread( $input = null ) {
		$input = (array) $input;
		$note  = Notes::get( (int) ( $input['id'] ?? 0 ) );
		if ( ! $note ) {
			return new \WP_Error( 'axle_review_no_note', __( 'That note does not exist.', 'axle-review' ) );
		}

		if ( (int) $note->comment_parent ) {
			$root = Notes::get( (int) $note->comment_parent );
			$note = $root ? $root : $note;
		}

		$replies = array();
		$history = array();
		foreach ( $this->notes->replies( (int) $note->comment_ID ) as $reply ) {
			if ( Notes::is_activity( $reply ) ) {
				$history[] = array(
					'status' => (string) get_comment_meta( (int) $reply->comment_ID, '_wp_note_status', true ),
					'by'     => (string) $reply->comment_author,
					'date'   => mysql_to_rfc3339( (string) $reply->comment_date_gmt ),
				);
				continue;
			}
			$replies[] = Notes::to_array( $reply );
		}

		$block = null;
		$post  = get_post( (int) $note->comment_post_ID );
		if ( $post ) {
			$blocks = parse_blocks( (string) $post->post_content );
			$path   = Anchor::find_note( $blocks, (int) $note->comment_ID );
			$found  = null === $path ? null : Anchor::at( $blocks, $path );
			if ( $found ) {
				$block = array(
					'name' => (string) $found['blockName'],
					'path' => (string) $path,
					'text' => mb_substr( Anchor::text( $found ), 0, 300 ),
				);
			}
		}

		return array(
			'note'    => Notes::to_array( $note ),
			'replies' => $replies,
			'block'   => $block,
			'history' => $history,
		);
	}

	/**
	 * Execute: get-publish-readiness.
	 *
	 * @param array|null $input Input.
	 * @return array|\WP_Error
	 */
	public function readiness( $input = null ) {
		$input = (array) $input;
		$post  = get_post( (int) ( $input['post'] ?? 0 ) );
		if ( ! $post ) {
			return new \WP_Error( 'axle_review_no_post', __( 'That post does not exist.', 'axle-review' ) );
		}

		$ready = $this->gate->readiness( $post );

		return array(
			'post'         => (int) $post->ID,
			'gate_enabled' => $ready['enabled'],
			'would_block'  => $ready['blocks'],
			'open_notes'   => $ready['open'],
			'blocking'     => array_map( array( Notes::class, 'to_array' ), $ready['notes'] ),
			'approvals'    => $ready['approvals'],
		);
	}
}
