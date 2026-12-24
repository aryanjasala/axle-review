<?php
/**
 * Plugin bootstrap.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review;

use AryanX\Axle\Review\Admin\EditorAssets;
use AryanX\Axle\Review\Admin\Inbox;
use AryanX\Axle\Review\Admin\LaunchesPanel;
use AryanX\Axle\Review\Admin\LinksPage;
use AryanX\Axle\Review\Admin\NetworkPause;
use AryanX\Axle\Review\Admin\PostColumns;
use AryanX\Axle\Review\Admin\Profile;
use AryanX\Axle\Review\Admin\SettingsSection;
use AryanX\Axle\Review\Cli\Command;
use AryanX\Axle\Review\Cli\LaunchCommand;
use AryanX\Axle\Review\Cli\LinkCommand;
use AryanX\Axle\Review\Cli\NotesCommand;
use AryanX\Axle\Review\Cli\ChangeCommand;
use AryanX\Axle\Review\Cli\PublishCommand;
use AryanX\Axle\Review\Cli\ReviewCommand;
use AryanX\Axle\Review\Frontend\LaunchView;
use AryanX\Axle\Review\Frontend\ReviewView;
use AryanX\Axle\Review\Health\SiteHealth;
use AryanX\Axle\Review\Rest\ChangeRoutes;
use AryanX\Axle\Review\Rest\EditorRoutes;
use AryanX\Axle\Review\Rest\GuestRoutes;
use AryanX\Axle\Review\Rest\PublishWhenApprovedRoutes;
use AryanX\Axle\Review\Rest\WentLiveRoutes;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the services once and registers their hooks.
 */
final class Plugin {

	/**
	 * The running instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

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
	 * Notes.
	 *
	 * @var Notes
	 */
	private Notes $notes;

	/**
	 * Attacher.
	 *
	 * @var Attacher
	 */
	private Attacher $attacher;

	/**
	 * Access.
	 *
	 * @var Access
	 */
	private Access $access;

	/**
	 * Gate.
	 *
	 * @var Gate
	 */
	private Gate $gate;

	/**
	 * Launches.
	 *
	 * @var Launches
	 */
	private Launches $launches;

	/**
	 * Alerts.
	 *
	 * @var Alerts
	 */
	private Alerts $alerts;

	/**
	 * Approvals.
	 *
	 * @var Approvals
	 */
	private Approvals $approvals;

	/**
	 * Working copies of live posts.
	 *
	 * @var Changes
	 */
	private Changes $changes;

	/**
	 * Posts that publish themselves once approved.
	 *
	 * @var PublishWhenApproved
	 */
	private PublishWhenApproved $publish_when_approved;

	/**
	 * Abilities.
	 *
	 * @var Abilities
	 */
	private Abilities $abilities;

	/**
	 * Starts the plugin. Runs on `plugins_loaded`.
	 */
	public static function boot(): void {
		if ( null !== self::$instance ) {
			return;
		}

		if ( ! Requirements::met() ) {
			Requirements::fail();
			return;
		}

		self::$instance = new self();
		self::$instance->register();
	}

	/**
	 * The running instance.
	 *
	 * @return Plugin|null
	 */
	public static function instance(): ?Plugin {
		return self::$instance;
	}

	/**
	 * Builds the shared objects.
	 */
	private function __construct() {
		$this->settings              = new Settings();
		$this->links                 = new Links();
		$this->events                = new Events();
		$this->notes                 = new Notes();
		$this->attacher              = new Attacher();
		$this->access                = new Access( $this->links, $this->events );
		$this->approvals             = new Approvals( $this->links, $this->notes, $this->events );
		$this->launches              = new Launches( $this->links, $this->approvals );
		$this->gate                  = new Gate( $this->settings, $this->notes, $this->approvals, $this->launches );
		$this->alerts                = new Alerts();
		$this->changes               = new Changes( $this->gate );
		$this->publish_when_approved = new PublishWhenApproved( $this->gate, $this->approvals );
		$this->abilities             = new Abilities( $this->notes, $this->gate );
	}

	/**
	 * Links, for other plugins.
	 *
	 * @return Links
	 */
	public function links(): Links {
		return $this->links;
	}

	/**
	 * Notes, for other plugins.
	 *
	 * @return Notes
	 */
	public function notes(): Notes {
		return $this->notes;
	}

	/**
	 * Approvals, for other plugins.
	 *
	 * @return Approvals
	 */
	public function approvals(): Approvals {
		return $this->approvals;
	}

	/**
	 * The publish gate, for other plugins.
	 *
	 * @return Gate
	 */
	public function gate(): Gate {
		return $this->gate;
	}

	/**
	 * Working copies, for other plugins.
	 *
	 * @return Changes
	 */
	public function changes(): Changes {
		return $this->changes;
	}

	/**
	 * Registers the services.
	 */
	private function register(): void {
		Schema::maybe_upgrade();
		SiteTables::register();

		$links_page = new LinksPage( $this->settings, $this->links, $this->events, $this->approvals );
		$services   = array(
			$this->attacher,
			$this->approvals,
			$this->gate,
			$this->launches,
			new LaunchView( $this->launches ),
			$this->changes,
			$this->alerts,
			$this->abilities,
			new Lifecycle( $this->links, $this->events ),
			new Reminders( $this->links, $this->events, $this->approvals, $this->gate ),
			new Privacy( $this->links, $this->events ),
			new ReviewView( $this->links, $this->events, $this->access, $this->approvals, new Visits( $this->links ) ),
			new GuestRoutes( $this->links, $this->events, $this->access, $this->notes, $this->attacher, $this->approvals ),
			new EditorRoutes( $this->settings, $this->links, $this->events, $this->attacher, $this->gate, $this->approvals ),
			new ChangeRoutes( $this->changes ),
			$this->publish_when_approved,
			new WentLive(),
			new WentLiveRoutes(),
			new PublishWhenApprovedRoutes( $this->publish_when_approved ),
			new Inbox( $this->notes, $links_page ),
			$links_page,
			new LaunchesPanel( $this->launches, $this->settings ),
			new SettingsSection( $this->settings ),
			new Profile(),
			new PostColumns( $this->notes, $this->links ),
			new EditorAssets(),
			new NetworkPause(),
			new SiteHealth( $this->settings, $this->links, $this->gate ),
		);

		foreach ( $services as $service ) {
			$service->register();
		}

		add_filter( 'comments_clauses', array( Notes::class, 'reader_clauses' ), 10, 2 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$command = new Command( $this->gate, $this->alerts, $this->events );
			\WP_CLI::add_command( 'axle-review link', new LinkCommand( $this->settings, $this->links, $this->events, $this->approvals ) );
			\WP_CLI::add_command( 'axle-review change', new ChangeCommand( $this->changes ) );
			\WP_CLI::add_command( 'axle-review launch', new LaunchCommand( $this->launches ) );
			\WP_CLI::add_command( 'axle-review review', new ReviewCommand( $this->approvals ) );
			\WP_CLI::add_command( 'axle-review publish', new PublishCommand( $this->publish_when_approved ) );
			\WP_CLI::add_command( 'axle-review notes', new NotesCommand( $this->notes, $this->attacher, $this->abilities ) );
			\WP_CLI::add_command( 'axle-review gate check', array( $command, 'gate_check' ) );
			\WP_CLI::add_command( 'axle-review digest send', array( $command, 'digest_send' ) );
			\WP_CLI::add_command( 'axle-review prune', array( $command, 'prune' ) );
		}
	}
}
