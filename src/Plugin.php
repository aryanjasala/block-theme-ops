<?php
/**
 * Plugin bootstrap.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps;

use AryanX\Axle\BlockThemeOps\Admin\DriftPage;
use AryanX\Axle\BlockThemeOps\Admin\Notice;
use AryanX\Axle\BlockThemeOps\Cli\Command;
use AryanX\Axle\BlockThemeOps\Health\SiteHealth;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the shared objects once and registers every service.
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
	 * Inventory.
	 *
	 * @var Drift
	 */
	private Drift $drift;

	/**
	 * Snapshots.
	 *
	 * @var Snapshots
	 */
	private Snapshots $snapshots;

	/**
	 * Backups.
	 *
	 * @var Backups
	 */
	private Backups $backups;

	/**
	 * Pending alerts.
	 *
	 * @var Alerts
	 */
	private Alerts $alerts;

	/**
	 * Reset, undo and keep.
	 *
	 * @var Operations
	 */
	private Operations $operations;

	/**
	 * Export.
	 *
	 * @var Exporter
	 */
	private Exporter $exporter;

	/**
	 * Import.
	 *
	 * @var Importer
	 */
	private Importer $importer;

	/**
	 * Locks.
	 *
	 * @var Locks
	 */
	private Locks $locks;

	/**
	 * Change requests.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * Merges after a theme update.
	 *
	 * @var AutoMerge
	 */
	private AutoMerge $auto_merge;

	/**
	 * Drift checks.
	 *
	 * @var Checker
	 */
	private Checker $checker;

	/**
	 * Theme update merges.
	 *
	 * @var Merger
	 */
	private Merger $merger;

	/**
	 * Preview of a waiting theme update.
	 *
	 * @var UpdatePreview
	 */
	private UpdatePreview $updates;

	/**
	 * Starts the plugin. Runs on `plugins_loaded`.
	 */
	public static function boot(): void {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->register();
		}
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
		$themes           = new Themes();
		$this->settings   = new Settings();
		$this->drift      = new Drift( $themes );
		$this->snapshots  = new Snapshots( $themes );
		$this->backups    = new Backups();
		$this->alerts     = new Alerts();
		$this->importer   = new Importer( $this->drift, $this->backups, $this->alerts );
		$this->locks      = new Locks( $themes, $this->settings );
		$this->requests   = new Requests();
		$this->merger     = new Merger( $this->drift, $this->backups, $this->snapshots, $this->alerts );
		$this->updates    = new UpdatePreview( $this->drift );
		$this->auto_merge = new AutoMerge( $this->settings, $this->merger, $this->backups, $themes );
		$this->operations = new Operations( $this->drift, $this->backups, $this->snapshots, $this->alerts, $this->importer, $this->merger );
		$this->exporter   = new Exporter( $this->drift, $this->settings );
		$this->checker    = new Checker( $this->drift, $this->snapshots, $this->backups, $this->alerts, $this->settings );
	}

	/**
	 * The inventory, for other plugins and deploy tooling.
	 *
	 * @return Drift
	 */
	public function drift(): Drift {
		return $this->drift;
	}

	/**
	 * Reset, undo and keep, for other plugins.
	 *
	 * @return Operations
	 */
	public function operations(): Operations {
		return $this->operations;
	}

	/**
	 * Export to files, zip or pull request, for other plugins.
	 *
	 * @return Exporter
	 */
	public function exporter(): Exporter {
		return $this->exporter;
	}

	/**
	 * Import from a zip, for other plugins.
	 *
	 * @return Importer
	 */
	public function importer(): Importer {
		return $this->importer;
	}

	/**
	 * Merge of a theme update into a customized template, for other plugins.
	 *
	 * @return Merger
	 */
	public function merger(): Merger {
		return $this->merger;
	}

	/**
	 * Preview of a waiting theme update, for other plugins.
	 *
	 * @return UpdatePreview
	 */
	public function updates(): UpdatePreview {
		return $this->updates;
	}

	/**
	 * Locks, for other plugins.
	 *
	 * @return Locks
	 */
	public function locks(): Locks {
		return $this->locks;
	}

	/**
	 * Drift checks, for other plugins.
	 *
	 * @return Checker
	 */
	public function checker(): Checker {
		return $this->checker;
	}

	/**
	 * Registers the services.
	 */
	private function register(): void {
		$services = array(
			$this->snapshots,
			$this->backups,
			$this->checker,
			$this->locks,
			$this->auto_merge,
			$this->requests,
			new DriftPage( $this->drift, $this->operations, $this->exporter, $this->backups, $this->settings, $this->alerts, $this->importer, $this->locks, $this->merger, $this->requests, $this->updates, $this->auto_merge ),
			new Rest( $this->drift, $this->merger ),
			new Notice( $this->drift, $this->alerts ),
			new SiteHealth( $this->drift, $this->locks ),
			new Privacy( $this->requests ),
			new Abilities( $this->drift, $this->operations, $this->exporter, $this->importer, $this->locks, $this->merger, $this->updates ),
		);

		add_action( 'admin_init', array( $this->settings, 'protect_token' ) );

		foreach ( $services as $service ) {
			$service->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'block-theme-ops', new Command( $this->drift, $this->operations, $this->exporter, $this->backups, $this->checker, $this->importer, $this->locks, $this->merger, $this->requests, $this->updates, $this->auto_merge ) );
		}
	}
}
