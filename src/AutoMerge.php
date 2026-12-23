<?php
/**
 * Merging a theme update into customized templates by itself, with one Undo.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps;

defined( 'ABSPATH' ) || exit;

/**
 * After a theme update, when the setting is on, every template and part that the update left behind is merged
 * if the merge has no conflict. Items with a conflict are left alone and listed. Each merge keeps its own backup,
 * and one record per update lets a single Undo put every merged item back.
 */
final class AutoMerge implements Service {

	public const OPTION = 'block_theme_ops_auto_merges';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Merges.
	 *
	 * @var Merger
	 */
	private Merger $merger;

	/**
	 * Backups.
	 *
	 * @var Backups
	 */
	private Backups $backups;

	/**
	 * Themes.
	 *
	 * @var Themes
	 */
	private Themes $themes;

	/**
	 * Sets up the service.
	 *
	 * @param Settings $settings Settings.
	 * @param Merger   $merger   Merges.
	 * @param Backups  $backups  Backups.
	 * @param Themes   $themes   Themes.
	 */
	public function __construct( Settings $settings, Merger $merger, Backups $backups, Themes $themes ) {
		$this->settings = $settings;
		$this->merger   = $merger;
		$this->backups  = $backups;
		$this->themes   = $themes;
	}

	/**
	 * Hooks the merge that follows a theme update.
	 */
	public function register(): void {
		add_action( 'block_theme_ops_upgrade_checked', array( $this, 'on_upgrade' ) );
	}

	/**
	 * Merges after the check that follows a theme update.
	 *
	 * @param mixed $items Items the check found theme-changed.
	 */
	public function on_upgrade( $items ): void {
		$this->run( $items );
	}

	/**
	 * Whether updates are merged by themselves.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		/**
		 * Filters whether a theme update is merged into customized templates by itself.
		 *
		 * @param bool $enabled Default the setting on the Settings tab, off until turned on.
		 */
		return (bool) apply_filters( 'block_theme_ops_auto_merge', (bool) $this->settings->get( 'auto_merge' ) );
	}

	/**
	 * Merges what an update left behind, and keeps a record for one Undo.
	 *
	 * @param mixed $items Items the check found theme-changed.
	 * @return array|null The record, or null when nothing was merged or looked at.
	 */
	public function run( $items ): ?array {
		if ( ! is_array( $items ) || ! $items || ! $this->enabled() ) {
			return null;
		}

		/**
		 * Filters how many items one update merges by itself. The rest wait for you.
		 *
		 * @param int $limit Default 100. Kept between 1 and 500.
		 */
		$limit  = max( 1, min( 500, (int) apply_filters( 'block_theme_ops_auto_merge_limit', 100 ) ) );
		$merged = array();
		$left   = array();

		foreach ( array_slice( $items, 0, $limit ) as $item ) {
			$plan = $this->merger->plan( $item );
			if ( is_wp_error( $plan ) ) {
				$left[] = $this->entry( $item, $plan->get_error_message() );
				continue;
			}
			if ( ! $plan['resolved'] ) {
				$left[] = $this->entry( $item, __( 'Both the theme and you changed the same block.', 'block-theme-ops' ) );
				continue;
			}

			$result = $this->merger->apply( $item, array(), $plan['key'] );
			if ( is_wp_error( $result ) ) {
				$left[] = $this->entry( $item, $result->get_error_message() );
				continue;
			}

			$merged[] = $this->entry( $item, '' ) + array( 'backup' => (int) $result['backup'] );
		}

		foreach ( array_slice( $items, $limit ) as $item ) {
			$left[] = $this->entry( $item, __( 'Over the limit for one update.', 'block-theme-ops' ) );
		}

		if ( ! $merged && ! $left ) {
			return null;
		}

		$record = array(
			'id'        => strtolower( wp_generate_password( 12, false, false ) ),
			'time'      => time(),
			'theme'     => $this->themes->stylesheet(),
			// What the update installed. Undo does not put the theme back, and the screen names what stays.
			'installed' => $this->themes->installed(),
			'merged'    => $merged,
			'left'      => $left,
		);

		$all   = $this->records( false );
		$all[] = $record;
		/**
		 * Filters how many automatic merge records are kept. The oldest go first.
		 *
		 * @param int $limit Default 10. Kept between 1 and 100.
		 */
		$keep = max( 1, min( 100, (int) apply_filters( 'block_theme_ops_auto_merge_records', 10 ) ) );
		update_option( self::OPTION, array_slice( $all, -$keep ), false );

		/**
		 * Fires after a theme update was merged into customized templates by itself.
		 *
		 * @param array $record id, time, theme, installed, `merged` (key, title, backup) and `left` (key, title, reason).
		 */
		do_action( 'block_theme_ops_auto_merged', $record );

		return $record;
	}

	/**
	 * Records that still have something to undo, newest first.
	 *
	 * @param bool $live Only records with a backup that can still be used.
	 * @return array[]
	 */
	public function records( bool $live = true ): array {
		$saved = get_option( self::OPTION, array() );
		$out   = array();
		foreach ( is_array( $saved ) ? $saved : array() as $record ) {
			if ( ! is_array( $record ) || empty( $record['id'] ) ) {
				continue;
			}
			$record = array(
				'installed' => (string) ( $record['installed'] ?? '' ),
				'id'        => (string) $record['id'],
				'time'      => (int) ( $record['time'] ?? 0 ),
				'theme'     => (string) ( $record['theme'] ?? '' ),
				'merged'    => array_values( array_filter( (array) ( $record['merged'] ?? array() ), 'is_array' ) ),
				'left'      => array_values( array_filter( (array) ( $record['left'] ?? array() ), 'is_array' ) ),
			);
			if ( $live ) {
				$record['merged'] = array_values(
					array_filter(
						$record['merged'],
						function ( array $entry ): bool {
							return null !== $this->backups->get( (int) ( $entry['backup'] ?? 0 ) );
						}
					)
				);
				if ( ! $record['merged'] ) {
					continue;
				}
			}
			$out[] = $record;
		}

		return $live ? array_reverse( $out ) : $out;
	}

	/**
	 * One record.
	 *
	 * @param string $id Record ID.
	 * @return array|null
	 */
	public function get( string $id ): ?array {
		foreach ( $this->records() as $record ) {
			if ( $record['id'] === $id ) {
				return $record;
			}
		}

		return null;
	}

	/**
	 * Puts every item of one update back as it was before its merge. An item changed again since is left alone and listed.
	 *
	 * @param string $id Record ID.
	 * @param bool   $check_caps Ask for the capability of each post, for a signed-in user.
	 * @return array{undone: string[], skipped: array<string, string>}|\WP_Error
	 */
	public function undo( string $id, bool $check_caps = false ) {
		$record = $this->get( $id );
		if ( null === $record ) {
			return new \WP_Error( 'block_theme_ops_not_found', __( 'There is nothing left to undo for that update.', 'block-theme-ops' ) );
		}

		$undone  = array();
		$skipped = array();
		foreach ( array_reverse( $record['merged'] ) as $entry ) {
			$backup = $this->backups->get( (int) $entry['backup'] );
			if ( null === $backup ) {
				$skipped[ $entry['key'] ] = __( 'Its backup is gone.', 'block-theme-ops' );
				continue;
			}
			$result = $this->merger->undo( $backup, $check_caps );
			if ( is_wp_error( $result ) ) {
				$skipped[ $entry['key'] ] = $result->get_error_message();
				continue;
			}
			$undone[] = $entry['key'];
		}

		if ( ! $undone ) {
			return new \WP_Error( 'block_theme_ops_cannot_undo', __( 'Nothing could be undone: every item was changed again since the merge, or you may not change it.', 'block-theme-ops' ) );
		}

		$result = array(
			'undone'  => array_reverse( $undone ),
			'skipped' => $skipped,
		);

		$this->keep_skipped( $id, $skipped );

		/**
		 * Fires after the merges of one theme update are undone.
		 *
		 * @param array $result `undone` (item keys) and `skipped` (key => reason).
		 * @param array $record The record it came from.
		 */
		do_action( 'block_theme_ops_auto_merge_undone', $result, $record );

		return $result;
	}

	/**
	 * Narrows a record to the items an undo left alone, and forgets it when there are none.
	 *
	 * @param string                $id      Record ID.
	 * @param array<string, string> $skipped Item key => reason.
	 */
	private function keep_skipped( string $id, array $skipped ): void {
		$records = array();
		foreach ( $this->records( false ) as $record ) {
			if ( $record['id'] === $id ) {
				$record['merged'] = array_values(
					array_filter(
						$record['merged'],
						function ( array $entry ) use ( $skipped ): bool {
							return isset( $skipped[ $entry['key'] ] ) && null !== $this->backups->get( (int) ( $entry['backup'] ?? 0 ) );
						}
					)
				);
				if ( ! $record['merged'] ) {
					continue;
				}
			}
			$records[] = $record;
		}
		update_option( self::OPTION, $records, false );
	}

	/**
	 * What a record keeps about an item.
	 *
	 * @param array  $item   Item.
	 * @param string $reason Why it was left alone, empty when it was merged.
	 * @return array
	 */
	private function entry( array $item, string $reason ): array {
		$entry = array(
			'key'   => (string) $item['key'],
			'title' => (string) $item['title'],
		);

		return '' === $reason ? $entry : $entry + array( 'reason' => $reason );
	}
}
