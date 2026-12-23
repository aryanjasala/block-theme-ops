<?php
/**
 * Reset, undo and keep.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps;

defined( 'ABSPATH' ) || exit;

/**
 * Changes database items: back to the theme file (with a backup), back
 * from the backup, or marked as kept on purpose.
 */
class Operations {

	/**
	 * Undo is blocked because the same database copy is back already.
	 */
	public const RESTORED = 'restored';

	/**
	 * Undo is blocked because the item was customized again since the reset.
	 */
	public const CUSTOMIZED = 'customized';

	/**
	 * Inventory.
	 *
	 * @var Drift
	 */
	private Drift $drift;

	/**
	 * Backups.
	 *
	 * @var Backups
	 */
	private Backups $backups;

	/**
	 * Snapshots.
	 *
	 * @var Snapshots
	 */
	private Snapshots $snapshots;

	/**
	 * Pending alerts.
	 *
	 * @var Alerts
	 */
	private Alerts $alerts;

	/**
	 * Imports, which Undo also brings back.
	 *
	 * @var Importer|null
	 */
	private ?Importer $importer;

	/**
	 * Merges, which Undo also brings back.
	 *
	 * @var Merger|null
	 */
	private ?Merger $merger;

	/**
	 * Sets up the operations.
	 *
	 * @param Drift         $drift     Inventory.
	 * @param Backups       $backups   Backups.
	 * @param Snapshots     $snapshots Snapshots.
	 * @param Alerts        $alerts    Pending alerts.
	 * @param Importer|null $importer  Imports.
	 * @param Merger|null   $merger    Merges.
	 */
	public function __construct( Drift $drift, Backups $backups, Snapshots $snapshots, Alerts $alerts, ?Importer $importer = null, ?Merger $merger = null ) {
		$this->drift     = $drift;
		$this->backups   = $backups;
		$this->snapshots = $snapshots;
		$this->alerts    = $alerts;
		$this->importer  = $importer;
		$this->merger    = $merger;
	}

	/**
	 * Undoes a reset or an import, whichever the backup is for.
	 *
	 * @param int  $backup_id  Backup ID.
	 * @param bool $check_caps Whether to check `edit_post` on each post the undo touches (admin and ability callers do; WP-CLI runs as the shell user).
	 * @return array{kind: string, post_id: int, undone: string[], skipped: array<string, string>}|\WP_Error
	 */
	public function undo_change( int $backup_id, bool $check_caps = false ) {
		$backup = $this->backups->get( $backup_id );
		if ( null === $backup ) {
			return new \WP_Error( 'block_theme_ops_no_backup', __( 'That backup no longer exists.', 'block-theme-ops' ) );
		}

		if ( 'import' === ( $backup['kind'] ?? '' ) ) {
			if ( null === $this->importer ) {
				return new \WP_Error( 'block_theme_ops_no_importer', __( 'Imports are not available.', 'block-theme-ops' ) );
			}
			$result = $this->importer->undo( $backup, $check_caps );

			return is_wp_error( $result ) ? $result : array(
				'kind'    => 'import',
				'post_id' => 0,
				'undone'  => $result['undone'],
				'skipped' => $result['skipped'],
			);
		}

		if ( Merger::KIND === ( $backup['kind'] ?? '' ) ) {
			if ( null === $this->merger ) {
				return new \WP_Error( 'block_theme_ops_no_merger', __( 'Merges are not available.', 'block-theme-ops' ) );
			}
			$merged = $this->merger->undo( $backup, $check_caps );

			return is_wp_error( $merged ) ? $merged : array(
				'kind'    => 'merge',
				'post_id' => $merged,
				'undone'  => array( (string) ( $backup['item']['key'] ?? $backup['slug'] ) ),
				'skipped' => array(),
			);
		}

		$post_id = $this->undo( $backup_id, $check_caps );

		return is_wp_error( $post_id ) ? $post_id : array(
			'kind'    => 'reset',
			'post_id' => (int) $post_id,
			'undone'  => array( (string) ( $backup['item']['key'] ?? $backup['slug'] ) ),
			'skipped' => array(),
		);
	}

	/**
	 * Throws away the database copy so the site uses the theme file again.
	 * Templates and parts are deleted; global styles are emptied. A backup
	 * is kept first, so this can be undone.
	 *
	 * @param array $item Item.
	 * @return array{item: array, backup: int}|\WP_Error
	 */
	public function reset( array $item ) {
		return Locks::internal( fn() => $this->reset_now( $item ) );
	}

	/**
	 * The work of reset(), run with the template locks set aside: this plugin's own writes are not what locks stop.
	 *
	 * @see self::reset()
	 * @param array $item Passed through.
	 * @return mixed
	 */
	private function reset_now( array $item ) {
		if ( '' === $item['file'] ) {
			return new \WP_Error( 'block_theme_ops_no_file', __( 'This item has no theme file to go back to. Export it instead.', 'block-theme-ops' ) );
		}

		$post = get_post( (int) $item['id'] );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'block_theme_ops_not_found', __( 'That item no longer exists.', 'block-theme-ops' ) );
		}

		$backup = $this->backups->create( $item, $post );
		if ( is_wp_error( $backup ) ) {
			return $backup;
		}

		if ( Themes::GLOBAL_STYLES === $post->post_type ) {
			// Gone before the write, so the save records afresh. Held on to in case the write fails.
			$held = array();
			foreach ( array( Drift::SNAPSHOT_META, Drift::KEPT_META, Drift::NOTIFIED_META ) as $key ) {
				$held[ $key ] = get_post_meta( $post->ID, $key, true );
				delete_post_meta( $post->ID, $key );
			}
			$updated = wp_update_post(
				wp_slash(
					array(
						'ID'           => $post->ID,
						'post_content' => StylesJson::empty_layer( StylesJson::decode( (string) $post->post_content ) ),
					)
				),
				true
			);
			$done    = ! is_wp_error( $updated );
			if ( ! $done ) {
				foreach ( array_filter( $held ) as $key => $value ) {
					update_post_meta( $post->ID, $key, wp_slash( $value ) );
				}
			}
			self::clean_styles_cache();
		} else {
			$done = (bool) wp_delete_post( $post->ID, true );
		}

		if ( ! $done ) {
			$this->backups->delete( $backup );
			return new \WP_Error( 'block_theme_ops_reset_failed', __( 'WordPress could not reset this item. Nothing was changed.', 'block-theme-ops' ) );
		}

		$this->alerts->remove( (int) $item['id'] );
		$this->drift->flush();

		/**
		 * Fires after a database item is reset to the theme file.
		 *
		 * @param array $item      The item as it was before the reset.
		 * @param int   $backup_id Backup that Undo restores from.
		 */
		do_action( 'block_theme_ops_reset', $item, $backup );

		return array(
			'item'   => $item,
			'backup' => $backup,
		);
	}

	/**
	 * Resets every item whose database copy matches its theme file.
	 *
	 * @param callable|null $allowed Called with each item. Return false to leave an item alone, for a capability check on the post.
	 * @return array{reset: array[], failed: array[]}
	 */
	public function reset_identical( ?callable $allowed = null ): array {
		$result = array(
			'reset'  => array(),
			'failed' => array(),
		);

		foreach ( $this->drift->items( array( 'status' => Drift::IDENTICAL ) ) as $item ) {
			if ( null !== $allowed && ! $allowed( $item ) ) {
				continue;
			}
			$done = $this->reset( $item );
			if ( is_wp_error( $done ) ) {
				$result['failed'][] = $item;
			} else {
				$result['reset'][] = $done;
			}
		}

		return $result;
	}

	/**
	 * Brings a reset item back from its backup.
	 *
	 * @param int  $backup_id  Backup ID.
	 * @param bool $check_caps Whether to check `edit_post` on the item first.
	 * @return int|\WP_Error The restored post ID.
	 */
	public function undo( int $backup_id, bool $check_caps = false ) {
		return Locks::internal( fn() => $this->undo_now( $backup_id, $check_caps ) );
	}

	/**
	 * The work of undo(), run with the template locks set aside: this plugin's own writes are not what locks stop.
	 *
	 * @see self::undo()
	 * @param int  $backup_id Passed through.
	 * @param bool $check_caps Passed through.
	 * @return mixed
	 */
	private function undo_now( int $backup_id, bool $check_caps = false ) {
		$backup = $this->backups->get( $backup_id );
		if ( null === $backup ) {
			return new \WP_Error( 'block_theme_ops_no_backup', __( 'That backup no longer exists.', 'block-theme-ops' ) );
		}
		if ( 'import' === ( $backup['kind'] ?? '' ) ) {
			return new \WP_Error( 'block_theme_ops_is_import', __( 'That backup is an import, not a reset. Use Undo on the Block Theme Ops screen.', 'block-theme-ops' ) );
		}
		if ( Merger::KIND === ( $backup['kind'] ?? '' ) ) {
			return new \WP_Error( 'block_theme_ops_is_merge', __( 'That backup is a merge, not a reset. Use Undo on the Block Theme Ops screen.', 'block-theme-ops' ) );
		}
		if ( $backup['undo_until'] <= time() ) {
			return new \WP_Error( 'block_theme_ops_expired', __( 'This reset is too old to undo.', 'block-theme-ops' ) );
		}

		// The capability of the screen is not enough: each post has its own, as it does for the reset.
		if ( $check_caps ) {
			$existing = get_post( (int) $backup['original_id'] );
			if ( $existing instanceof \WP_Post && ! current_user_can( 'edit_post', $existing->ID ) ) {
				return new \WP_Error( 'block_theme_ops_forbidden', __( 'You are not allowed to change this item.', 'block-theme-ops' ) );
			}
		}

		$blocker = $this->undo_blocker( $backup );
		if ( '' !== $blocker ) {
			return new \WP_Error( self::RESTORED === $blocker ? 'block_theme_ops_already_back' : 'block_theme_ops_exists', self::blocked_message( $blocker, $backup ) );
		}

		$post_id = Themes::GLOBAL_STYLES === $backup['post_type'] ? $this->restore_styles( $backup ) : $this->restore_template( $backup );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		if ( ! empty( $backup['snapshot'] ) && is_array( $backup['snapshot'] ) ) {
			$this->snapshots->store( $post_id, $backup['snapshot'] );
		}
		if ( ! empty( $backup['editor'] ) ) {
			update_post_meta( $post_id, Drift::EDITOR_META, (int) $backup['editor'] );
		}

		$this->backups->delete( $backup_id );
		$this->drift->flush();

		/**
		 * Fires after a reset is undone and the database copy is back.
		 *
		 * @param array $backup  The backup it came from.
		 * @param int   $post_id The restored post.
		 */
		do_action( 'block_theme_ops_reset_undone', $backup, $post_id );

		return $post_id;
	}

	/**
	 * Why a reset cannot be undone right now.
	 *
	 * @param array $backup Backup.
	 * @return string '' when it can, `restored` when the same database copy is back already (say an
	 *                undo in an activity log recreated it), `customized` when someone customized the item again.
	 */
	public function undo_blocker( array $backup ): string {
		if ( Merger::KIND === ( $backup['kind'] ?? '' ) ) {
			$post = get_post( (int) $backup['original_id'] );

			return $post instanceof \WP_Post && Markup::same( (string) $post->post_content, (string) ( $backup['merged'] ?? '' ) ) ? '' : self::CUSTOMIZED;
		}

		if ( Themes::GLOBAL_STYLES === $backup['post_type'] ) {
			$post = get_post( (int) $backup['original_id'] );
			if ( ! $post instanceof \WP_Post || Themes::GLOBAL_STYLES !== $post->post_type ) {
				return '';
			}
			$now = StylesJson::changes( StylesJson::decode( (string) $post->post_content ) );
			if ( ! $now ) {
				return '';
			}

			return StylesJson::changes( StylesJson::decode( (string) $backup['content'] ) ) == $now ? self::RESTORED : self::CUSTOMIZED; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Same values, in any key order.
		}

		$existing = $this->existing_copy( $backup );
		if ( ! $existing ) {
			return '';
		}
		$post = get_post( $existing );

		return $post instanceof \WP_Post && Markup::same( (string) $post->post_content, (string) $backup['content'] ) ? self::RESTORED : self::CUSTOMIZED;
	}

	/**
	 * What to tell people when a reset cannot be undone.
	 *
	 * @param string $reason `restored` or `customized`, from undo_blocker().
	 * @param array  $backup Backup.
	 * @return string
	 */
	public static function blocked_message( string $reason, array $backup ): string {
		if ( self::RESTORED === $reason ) {
			$message = __( 'This database copy is back already, for example through an undo in an activity log. There is nothing to undo.', 'block-theme-ops' );
		} elseif ( Merger::KIND === ( $backup['kind'] ?? '' ) ) {
			$message = __( 'Someone customized this item again since the merge. Undo would lose that work.', 'block-theme-ops' );
		} elseif ( Themes::GLOBAL_STYLES === ( $backup['post_type'] ?? '' ) ) {
			$message = __( 'Someone changed the global styles again since the reset. Reset them first, then undo.', 'block-theme-ops' );
		} else {
			$message = __( 'Someone customized this item again since the reset. Reset that copy first, then undo.', 'block-theme-ops' );
		}

		/**
		 * Filters the message shown when a reset cannot be undone, on the Block Theme Ops screen and from Undo.
		 *
		 * @param string $message Plain text.
		 * @param string $reason  `restored` (the same copy is back already) or `customized` (customized again since the reset).
		 * @param array  $backup  The backup.
		 */
		return Drift::text_or( apply_filters( 'block_theme_ops_undo_blocked_message', $message, $reason, $backup ), $message );
	}

	/**
	 * Marks an item as kept on purpose. It drops out of the list, the notice
	 * and the email until its theme file changes again.
	 *
	 * @param array $item Item.
	 * @return bool
	 */
	public function keep( array $item ): bool {
		update_post_meta( (int) $item['id'], Drift::KEPT_META, Drift::keep_marker( $item ) );
		$this->alerts->remove( (int) $item['id'] );
		$this->drift->flush();

		/**
		 * Fires after someone chooses to keep a database copy as it is.
		 *
		 * @param array $item The item.
		 */
		do_action( 'block_theme_ops_acknowledged', $item );

		return true;
	}

	/**
	 * Lists a kept item again.
	 *
	 * @param array $item Item.
	 * @return bool
	 */
	public function unkeep( array $item ): bool {
		delete_post_meta( (int) $item['id'], Drift::KEPT_META );
		$this->drift->flush();

		return true;
	}

	/**
	 * Puts a template or template part back as a database post.
	 *
	 * @param array $backup Backup.
	 * @return int|\WP_Error
	 */
	private function restore_template( array $backup ) {
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'import_id'    => (int) $backup['original_id'],
					'post_type'    => $backup['post_type'],
					'post_status'  => 'publish',
					'post_name'    => $backup['slug'],
					'post_title'   => $backup['title'],
					'post_excerpt' => $backup['excerpt'],
					'post_content' => $backup['content'],
					'post_author'  => (int) $backup['author'],
				)
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$post_id = (int) $post_id;
		wp_set_object_terms( $post_id, (string) $backup['theme'], 'wp_theme' );
		if ( '' !== (string) $backup['area'] ) {
			wp_set_object_terms( $post_id, (string) $backup['area'], 'wp_template_part_area' );
		}
		foreach ( array( 'origin', 'is_wp_suggestion' ) as $key ) {
			if ( '' !== (string) ( $backup[ $key ] ?? '' ) ) {
				update_post_meta( $post_id, $key, (string) $backup[ $key ] );
			}
		}
		// Bump the cache so core sees the template's terms straight away.
		clean_post_cache( $post_id );

		return $post_id;
	}

	/**
	 * The database copy of a backed-up template or part, made since the reset.
	 *
	 * @param array $backup Backup.
	 * @return int Post ID, or 0.
	 */
	private function existing_copy( array $backup ): int {
		$existing = new \WP_Query(
			array(
				'post_type'              => $backup['post_type'],
				'post_status'            => array( 'publish', 'draft', 'auto-draft' ),
				'name'                   => $backup['slug'],
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Core keeps the theme of a template only in this taxonomy.
				'tax_query'              => array(
					array(
						'taxonomy' => 'wp_theme',
						'field'    => 'name',
						'terms'    => $backup['theme'],
					),
				),
				'update_post_term_cache' => false,
			)
		);

		return $existing->posts ? (int) reset( $existing->posts ) : 0;
	}

	/**
	 * Puts global styles changes back into the theme's global styles post.
	 *
	 * @param array $backup Backup.
	 * @return int|\WP_Error
	 */
	private function restore_styles( array $backup ) {
		$post = get_post( (int) $backup['original_id'] );
		if ( $post instanceof \WP_Post && Themes::GLOBAL_STYLES === $post->post_type ) {
			$done = wp_update_post(
				wp_slash(
					array(
						'ID'           => $post->ID,
						'post_content' => $backup['content'],
					)
				),
				true
			);
		} else {
			$done = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => Themes::GLOBAL_STYLES,
						'post_status'  => 'publish',
						'post_name'    => $backup['slug'],
						'post_title'   => $backup['title'],
						'post_content' => $backup['content'],
					)
				),
				true
			);
			if ( ! is_wp_error( $done ) ) {
				wp_set_object_terms( (int) $done, (string) $backup['theme'], 'wp_theme' );
			}
		}

		if ( is_wp_error( $done ) ) {
			return $done;
		}

		self::clean_styles_cache();

		return (int) $done;
	}

	/**
	 * Clears core's cached global styles after they change.
	 */
	public static function clean_styles_cache(): void {
		if ( class_exists( 'WP_Theme_JSON_Resolver' ) ) {
			\WP_Theme_JSON_Resolver::clean_cached_data();
		}
		if ( function_exists( 'wp_clean_theme_json_cache' ) ) {
			wp_clean_theme_json_cache();
		}
	}
}
