<?php
/**
 * Preview of what a waiting theme update would hide, before it is applied.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the template files out of the update package that WordPress offers for
 * the active theme (or its parent), without installing it, and runs the same
 * three-way logic as the merge against them.
 *
 * The package is downloaded only when someone asks for the preview, into the
 * temporary folder WordPress uses for its own updates, and deleted right after.
 */
class UpdatePreview {

	/**
	 * The update leaves the item alone: the package file is the same as the theme file now.
	 */
	public const UNCHANGED = 'unchanged';

	/**
	 * The update changes the file and the site's copy would keep hiding the change, but a merge has no conflicts.
	 */
	public const MERGES = 'merges';

	/**
	 * The update changes the file and the merge would ask for a choice.
	 */
	public const CONFLICTS = 'conflicts';

	/**
	 * The update changes the file and there is no copy from the time of the edit, so the two sides cannot be told apart.
	 */
	public const NO_BASE = 'no-base';

	/**
	 * Global styles: the update changes a value that the site changed too, so the site's value keeps winning.
	 */
	public const OVERLAPS = 'overlaps';

	/**
	 * Global styles: the update changes only values the site left alone, so they come through.
	 */
	public const APPLIES = 'applies';

	/**
	 * The update removes the theme file. The site's copy keeps being used.
	 */
	public const REMOVED = 'removed';

	/**
	 * Inventory.
	 *
	 * @var Drift
	 */
	private Drift $drift;

	/**
	 * Sets up the preview.
	 *
	 * @param Drift $drift Inventory.
	 */
	public function __construct( Drift $drift ) {
		$this->drift = $drift;
	}

	/**
	 * Updates that WordPress knows about for the active theme and its parent.
	 *
	 * @return array<string, array{theme: string, name: string, version: string, new_version: string, package: string}> Theme folder name => update.
	 */
	public function updates(): array {
		$found = array();
		$state = function_exists( 'get_site_transient' ) ? get_site_transient( 'update_themes' ) : false;

		if ( is_object( $state ) && ! empty( $state->response ) && is_array( $state->response ) ) {
			$themes = $this->drift->themes();
			foreach ( array_unique( array( $themes->stylesheet(), $themes->template() ) ) as $slug ) {
				if ( empty( $state->response[ $slug ] ) ) {
					continue;
				}
				$update = (array) $state->response[ $slug ];
				$theme  = wp_get_theme( $slug );

				$found[ $slug ] = array(
					'theme'       => $slug,
					'name'        => $theme->exists() ? (string) $theme->get( 'Name' ) : $slug,
					'version'     => $theme->exists() ? (string) $theme->get( 'Version' ) : '',
					'new_version' => (string) ( $update['new_version'] ?? '' ),
					'package'     => (string) ( $update['package'] ?? '' ),
				);
			}
		}

		/**
		 * Filters the theme updates that can be previewed, such as to add one that a custom updater knows about.
		 *
		 * @param array $found Theme folder name => `theme`, `name`, `version`, `new_version` and `package` (a download address, empty when the update needs a licence).
		 */
		$filtered = apply_filters( 'block_theme_ops_update_preview_updates', $found );

		return (array) $filtered;
	}

	/**
	 * Downloads the package of an update, reads it and works out what it would change.
	 *
	 * @param string $theme Theme folder name, one of updates().
	 * @return array{theme: string, name: string, version: string, new_version: string, time: int, rows: array[], unchanged: int}|\WP_Error
	 */
	public function preview( string $theme ) {
		$updates = $this->updates();
		if ( ! isset( $updates[ $theme ] ) ) {
			return new \WP_Error( 'block_theme_ops_no_update', __( 'There is no update waiting for that theme.', 'block-theme-ops' ) );
		}
		$update = $updates[ $theme ];

		/**
		 * Filters the address the update package is downloaded from for the preview.
		 *
		 * @param string $package Default the package of the update WordPress knows about.
		 * @param string $theme   Theme folder name.
		 * @param array  $update  The update.
		 */
		$package = (string) apply_filters( 'block_theme_ops_update_preview_package', $update['package'], $theme, $update );
		if ( '' === $package || ! preg_match( '#^https?://#i', $package ) ) {
			return new \WP_Error( 'block_theme_ops_no_package', __( 'This update has no download address, so it cannot be previewed. Some themes need a licence before WordPress gets the package.', 'block-theme-ops' ) );
		}

		$files = $this->fetch( $package, $theme );
		if ( is_wp_error( $files ) ) {
			return $files;
		}

		$analysis = $this->analyse( $theme, $files );
		$result   = array(
			'theme'       => $theme,
			'name'        => $update['name'],
			'version'     => $update['version'],
			'new_version' => $update['new_version'],
			'time'        => time(),
			'rows'        => $analysis['rows'],
			'unchanged'   => $analysis['unchanged'],
		);

		set_transient( self::cache_key( $theme, $update['new_version'] ), $result, self::cache_ttl() );

		/**
		 * Fires after an update was previewed.
		 *
		 * @param array $result `theme`, `new_version`, `rows` (one per item the update changes) and `unchanged` (how many items it leaves alone).
		 */
		do_action( 'block_theme_ops_update_previewed', $result );

		return $result;
	}

	/**
	 * A preview made earlier.
	 *
	 * @param string $theme       Theme folder name.
	 * @param string $new_version Version of the update.
	 * @return array|null
	 */
	public function cached( string $theme, string $new_version ): ?array {
		$result = get_transient( self::cache_key( $theme, $new_version ) );

		return is_array( $result ) && isset( $result['rows'] ) ? $result : null;
	}

	/**
	 * The templates, parts and theme.json of a package.
	 *
	 * @param string $path Path of a zip on disk.
	 * @return array<string, string>|\WP_Error Normalised path (`parts/header.html`) => contents.
	 */
	public function read_package( string $path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'block_theme_ops_no_zip', __( 'This server\'s PHP has no zip support (the ZipArchive class). Ask your host to enable the zip extension.', 'block-theme-ops' ) );
		}

		$limits = Importer::limits();
		$zip    = new \ZipArchive();
		if ( true !== $zip->open( $path, \ZipArchive::CHECKCONS ) ) {
			return new \WP_Error( 'block_theme_ops_bad_zip', __( 'The update package is not a zip file, or it is damaged.', 'block-theme-ops' ) );
		}

		$wanted = array();
		$count  = min( $zip->count(), 50000 );
		for ( $i = 0; $i < $count; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! is_array( $stat ) ) {
				continue;
			}
			$name = str_replace( '\\', '/', (string) $stat['name'] );
			if ( '' === $name || '/' === substr( $name, -1 ) || '' !== Importer::path_problem( $name ) ) {
				continue;
			}

			// Themes zip as <folder>/<files>. Only the files at the top of that folder matter.
			$bits = explode( '/', $name, 2 );
			if ( 2 !== count( $bits ) ) {
				continue;
			}
			$target = Importer::target( $bits[1] );
			if ( '' === $target || Importer::MANIFEST === $target ) {
				continue;
			}

			$opsys = 0;
			$attr  = 0;
			if ( $zip->getExternalAttributesIndex( $i, $opsys, $attr ) && \ZipArchive::OPSYS_UNIX === $opsys && 0120000 === ( ( $attr >> 16 ) & 0170000 ) ) {
				continue;
			}
			if ( (int) $stat['size'] > $limits['file'] || ( (int) $stat['comp_size'] > 0 && (int) $stat['size'] / (int) $stat['comp_size'] > $limits['ratio'] ) ) {
				continue;
			}

			$wanted[ $target ] = $i;
		}

		$files = array();
		$total = 0;
		foreach ( $wanted as $target => $index ) {
			$contents = $zip->getFromIndex( $index );
			if ( ! is_string( $contents ) || '' !== Importer::contents_problem( $target, $contents ) ) {
				continue;
			}
			$total += strlen( $contents );
			if ( $total > max( $limits['total'], 16 * MB_IN_BYTES ) ) {
				break;
			}
			$files[ $target ] = $contents;
		}
		$zip->close();

		return $files;
	}

	/**
	 * What an update would do to each item that the site has its own copy of.
	 *
	 * @param string                $theme Theme folder name the package is for.
	 * @param array<string, string> $files Normalised path => contents, from read_package().
	 * @return array{rows: array[], unchanged: int}
	 */
	public function analyse( string $theme, array $files ): array {
		$rows      = array();
		$unchanged = 0;

		foreach ( $this->drift->items( array( 'kept' => false ) ) as $item ) {
			// Only the files that this package supplies: an item whose file comes from another theme is not touched.
			if ( '' === $item['file'] || $item['file_theme'] !== $theme || Drift::IDENTICAL === $item['status'] || Drift::DB_ONLY === $item['status'] ) {
				continue;
			}

			$target = Importer::target( (string) $item['file'] );
			if ( '' === $target ) {
				continue;
			}

			if ( ! isset( $files[ $target ] ) ) {
				$rows[] = $this->row( $item, self::REMOVED );
				continue;
			}

			$packaged = $files[ $target ];
			if ( Themes::hash( (string) $item['type'], $packaged ) === (string) $item['file_hash'] ) {
				++$unchanged;
				continue;
			}

			$rows[] = $this->classify( $item, $packaged );
		}

		/**
		 * Filters the rows of an update preview.
		 *
		 * @param array[] $rows  One per item the update changes: `key`, `id`, `title`, `type`, `outcome`, `conflicts`, `applied`.
		 * @param string  $theme Theme folder name.
		 */
		$filtered = apply_filters( 'block_theme_ops_update_preview_rows', $rows, $theme );

		return array(
			'rows'      => array_values( (array) $filtered ),
			'unchanged' => $unchanged,
		);
	}

	/**
	 * Outcome of the update for one item whose package file differs from the theme file now.
	 *
	 * @param array  $item     Item.
	 * @param string $packaged The file in the package.
	 * @return array
	 */
	private function classify( array $item, string $packaged ): array {
		$post     = get_post( (int) $item['id'] );
		$snapshot = Drift::snapshot( (int) $item['id'] );
		$base     = (string) ( $snapshot['content'] ?? '' );

		if ( ! $post instanceof \WP_Post || '' === $base ) {
			return $this->row( $item, self::NO_BASE );
		}

		if ( Themes::GLOBAL_STYLES === $item['type'] ) {
			$overlaps = StylesJson::overlaps( StylesJson::decode( $base ), StylesJson::decode( $packaged ), StylesJson::decode( (string) $post->post_content ) );

			return $this->row( $item, $overlaps ? self::OVERLAPS : self::APPLIES );
		}

		$result = BlockMerge::merge( parse_blocks( $base ), parse_blocks( (string) $post->post_content ), parse_blocks( $packaged ) );

		return $this->row( $item, $result['conflicts'] ? self::CONFLICTS : self::MERGES, count( $result['conflicts'] ), count( $result['applied'] ) );
	}

	/**
	 * One row of the preview.
	 *
	 * @param array  $item      Item.
	 * @param string $outcome   One of the outcome constants.
	 * @param int    $conflicts Blocks that both sides changed.
	 * @param int    $applied   Changes of the update that a merge would bring in.
	 * @return array{key: string, id: int, title: string, type: string, outcome: string, conflicts: int, applied: int}
	 */
	private function row( array $item, string $outcome, int $conflicts = 0, int $applied = 0 ): array {
		return array(
			'key'       => (string) $item['key'],
			'id'        => (int) $item['id'],
			'title'     => (string) $item['title'],
			'type'      => (string) $item['type'],
			'outcome'   => $outcome,
			'conflicts' => $conflicts,
			'applied'   => $applied,
		);
	}

	/**
	 * Downloads a package, reads what matters and deletes the download.
	 *
	 * @param string $package Download address.
	 * @param string $theme   Theme folder name, for the filters.
	 * @return array<string, string>|\WP_Error
	 */
	private function fetch( string $package, string $theme ) {
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		/**
		 * Filters how long the preview waits for the update package, in seconds.
		 *
		 * @param int    $seconds Default 60. Kept between 10 and 300.
		 * @param string $theme   Theme folder name.
		 */
		$timeout = max( 10, min( 300, (int) apply_filters( 'block_theme_ops_update_preview_timeout', 60, $theme ) ) );
		/**
		 * Filters the largest update package the preview reads, in bytes.
		 *
		 * @param int    $bytes Default 64 MiB. Kept between 1 MiB and 512 MiB.
		 * @param string $theme Theme folder name.
		 */
		$max = max( MB_IN_BYTES, min( 512 * MB_IN_BYTES, (int) apply_filters( 'block_theme_ops_update_preview_max_size', 64 * MB_IN_BYTES, $theme ) ) );

		$file = download_url( $package, $timeout );
		if ( is_wp_error( $file ) ) {
			/* translators: %s: error message. */
			return new \WP_Error( 'block_theme_ops_download_failed', sprintf( __( 'The update package could not be downloaded: %s', 'block-theme-ops' ), $file->get_error_message() ) );
		}

		try {
			if ( (int) filesize( $file ) > $max ) {
				return new \WP_Error( 'block_theme_ops_package_too_large', __( 'The update package is larger than the size limit for a preview.', 'block-theme-ops' ) );
			}

			return $this->read_package( $file );
		} finally {
			wp_delete_file( $file );
		}
	}

	/**
	 * How long a preview is kept.
	 *
	 * @return int Seconds.
	 */
	private static function cache_ttl(): int {
		/**
		 * Filters how long an update preview is kept, in seconds.
		 *
		 * @param int $seconds Default 30 minutes. Kept between one minute and one day.
		 */
		return max( MINUTE_IN_SECONDS, min( DAY_IN_SECONDS, (int) apply_filters( 'block_theme_ops_update_preview_ttl', 30 * MINUTE_IN_SECONDS ) ) );
	}

	/**
	 * Transient name of a preview.
	 *
	 * @param string $theme       Theme folder name.
	 * @param string $new_version Version of the update.
	 * @return string
	 */
	private static function cache_key( string $theme, string $new_version ): string {
		return 'block_theme_ops_update_' . substr( md5( $theme . '|' . $new_version ), 0, 20 );
	}

	/**
	 * Label of an outcome.
	 *
	 * @param string $outcome Outcome.
	 * @return string
	 */
	public static function label( string $outcome ): string {
		$labels = array(
			self::MERGES    => __( 'Merges cleanly', 'block-theme-ops' ),
			self::CONFLICTS => __( 'Needs your choice', 'block-theme-ops' ),
			self::NO_BASE   => __( 'Hidden, cannot merge', 'block-theme-ops' ),
			self::OVERLAPS  => __( 'Your value wins', 'block-theme-ops' ),
			self::APPLIES   => __( 'Comes through', 'block-theme-ops' ),
			self::REMOVED   => __( 'File removed', 'block-theme-ops' ),
			self::UNCHANGED => __( 'Not changed', 'block-theme-ops' ),
		);

		return $labels[ $outcome ] ?? $outcome;
	}

	/**
	 * Sentence that says what an outcome means.
	 *
	 * @param array $row Row.
	 * @return string
	 */
	public static function explain( array $row ): string {
		switch ( $row['outcome'] ) {
			case self::MERGES:
				/* translators: %d: number of changes. */
				return sprintf( _n( 'The site ignores the new file until you merge. The merge brings in %d change and has no conflicts.', 'The site ignores the new file until you merge. The merge brings in %d changes and has no conflicts.', max( 1, (int) $row['applied'] ), 'block-theme-ops' ), (int) $row['applied'] );
			case self::CONFLICTS:
				/* translators: %d: number of conflicts. */
				return sprintf( _n( 'The site ignores the new file until you merge. %d block was changed by the update and by you, so the merge asks you to choose.', 'The site ignores the new file until you merge. %d blocks were changed by the update and by you, so the merge asks you to choose.', max( 1, (int) $row['conflicts'] ), 'block-theme-ops' ), (int) $row['conflicts'] );
			case self::NO_BASE:
				return __( 'The site ignores the new file. There is no copy from the time of your edit, so a merge is not possible. Reset or keep the item.', 'block-theme-ops' );
			case self::OVERLAPS:
				return __( 'The update changes a style value that you changed too. Your value keeps winning.', 'block-theme-ops' );
			case self::APPLIES:
				return __( 'The update changes only styles you left alone, so they come through.', 'block-theme-ops' );
			case self::REMOVED:
				return __( 'The update takes this file out of the theme. Your copy keeps being used.', 'block-theme-ops' );
			default:
				return '';
		}
	}

	/**
	 * Tone of an outcome for badges.
	 *
	 * @param string $outcome Outcome.
	 * @return string good, warning, error, info or neutral.
	 */
	public static function tone( string $outcome ): string {
		switch ( $outcome ) {
			case self::MERGES:
			case self::APPLIES:
				return 'good';
			case self::CONFLICTS:
			case self::NO_BASE:
				return 'warning';
			case self::OVERLAPS:
				return 'info';
			default:
				return 'neutral';
		}
	}
}
