<?php
/**
 * Tests for previewing a theme update before it is applied.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps\Tests\Unit;

use AryanX\Axle\BlockThemeOps\Drift;
use AryanX\Axle\BlockThemeOps\Snapshots;
use AryanX\Axle\BlockThemeOps\Themes;
use AryanX\Axle\BlockThemeOps\UpdatePreview;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class UpdatePreviewTest extends PluginTestCase {

	/**
	 * Transients.
	 *
	 * @var array
	 */
	private $transients = array();

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		$this->transients = array();
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value ) {
				$this->transients[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias( fn( $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( $file ) {
				@unlink( $file ); // phpcs:ignore
			}
		);
	}

	private static function p( string $text ): string {
		return "<!-- wp:paragraph --><p>{$text}</p><!-- /wp:paragraph -->";
	}

	/**
	 * The header customized on the site, saved when the theme file was $base.
	 *
	 * @param string $base Theme file when the part was saved.
	 * @param string $ours Database copy.
	 * @return UpdatePreview
	 */
	private function preview_for( string $base, string $ours ): UpdatePreview {
		$themes = new Themes();
		$this->write( 'parts/header.html', $base );
		$post = $this->add_post( 7, Themes::TEMPLATE_PART, 'header', $ours );
		( new Snapshots( $themes ) )->record( $post, 'save' );
		\WP_Query::$queue[] = array( 'posts' => array( $post ) );

		return new UpdatePreview( new Drift( $themes ) );
	}

	/**
	 * Builds a package zip the way a theme zip is laid out.
	 *
	 * @param array<string, string> $files Path inside the theme => contents.
	 * @return string Path of the zip.
	 */
	private function package( array $files, string $folder = 'corner-bakery' ): string {
		$path = sys_get_temp_dir() . '/bto-pkg-' . uniqid() . '.zip';
		$zip  = new \ZipArchive();
		$zip->open( $path, \ZipArchive::CREATE );
		foreach ( $files as $name => $contents ) {
			$zip->addFromString( $folder . '/' . $name, $contents );
		}
		$zip->close();

		return $path;
	}

	public function test_the_package_is_read_for_templates_parts_and_theme_json_only(): void {
		$zip = $this->package(
			array(
				'parts/header.html'   => self::p( 'Hi' ),
				'templates/page.html' => self::p( 'Page' ),
				'theme.json'          => '{"version":3}',
				'functions.php'       => '<?php echo 1;',
				'assets/app.js'       => 'x',
				'parts/../evil.html'  => self::p( 'No' ),
				'parts/a/b.html'      => self::p( 'Nested' ),
			)
		);

		$files = ( new UpdatePreview( new Drift( new Themes() ) ) )->read_package( $zip );
		unlink( $zip );

		$this->assertSame( array( 'parts/header.html', 'templates/page.html', 'theme.json' ), array_keys( $files ) );
	}

	public function test_a_file_that_is_not_a_zip_is_an_error(): void {
		$path = sys_get_temp_dir() . '/bto-bad-' . uniqid() . '.zip';
		file_put_contents( $path, 'nope' );

		$result = ( new UpdatePreview( new Drift( new Themes() ) ) )->read_package( $path );
		unlink( $path );

		$this->assertSame( 'block_theme_ops_bad_zip', $result->get_error_code() );
	}

	public function test_an_update_that_the_site_would_hide_but_can_merge_cleanly(): void {
		$base    = self::p( 'One' ) . self::p( 'Two' );
		$preview = $this->preview_for( $base, self::p( 'One' ) . self::p( 'Two on site' ) );

		$result = $preview->analyse( 'corner-bakery', array( 'parts/header.html' => $base . '<!-- wp:site-title /-->' ) );

		$this->assertSame( 0, $result['unchanged'] );
		$this->assertCount( 1, $result['rows'] );
		$this->assertSame( 'parts/header', $result['rows'][0]['key'] );
		$this->assertSame( UpdatePreview::MERGES, $result['rows'][0]['outcome'] );
		$this->assertSame( 1, $result['rows'][0]['applied'] );
	}

	public function test_both_sides_changing_the_same_block_needs_a_choice(): void {
		$preview = $this->preview_for( self::p( 'One' ), self::p( 'One, site' ) );

		$rows = $preview->analyse( 'corner-bakery', array( 'parts/header.html' => self::p( 'One, theme' ) ) )['rows'];

		$this->assertSame( UpdatePreview::CONFLICTS, $rows[0]['outcome'] );
		$this->assertSame( 1, $rows[0]['conflicts'] );
	}

	public function test_a_file_the_update_leaves_as_it_is_is_only_counted(): void {
		$base    = self::p( 'One' );
		$preview = $this->preview_for( $base, self::p( 'One, site' ) );

		$result = $preview->analyse( 'corner-bakery', array( 'parts/header.html' => $base ) );

		$this->assertSame( array(), $result['rows'] );
		$this->assertSame( 1, $result['unchanged'] );
	}

	public function test_a_file_the_update_removes_is_listed_and_a_missing_snapshot_cannot_merge(): void {
		$preview = $this->preview_for( self::p( 'One' ), self::p( 'One, site' ) );
		$this->assertSame( UpdatePreview::REMOVED, $preview->analyse( 'corner-bakery', array() )['rows'][0]['outcome'] );

		unset( $this->meta[7][ Drift::SNAPSHOT_META ] );
		\WP_Query::$queue[] = array( 'posts' => array( $this->posts[7] ) );
		$rows               = $preview->analyse( 'corner-bakery', array( 'parts/header.html' => self::p( 'New' ) ) )['rows'];
		$this->assertSame( UpdatePreview::NO_BASE, $rows[0]['outcome'] );
	}

	public function test_a_package_for_another_theme_does_not_touch_the_item(): void {
		$preview = $this->preview_for( self::p( 'One' ), self::p( 'One, site' ) );

		$result = $preview->analyse( 'a-parent-theme', array( 'parts/header.html' => self::p( 'New' ) ) );

		$this->assertSame( array(), $result['rows'] );
	}

	public function test_updates_come_from_the_core_transient_for_the_active_theme_and_its_parent_only(): void {
		Functions\when( 'get_site_transient' )->justReturn(
			(object) array(
				'response' => array(
					'corner-bakery' => array(
						'new_version' => '2.0',
						'package'     => 'https://downloads.example/corner-bakery.2.0.zip',
					),
					'other-theme'   => array(
						'new_version' => '9.0',
						'package'     => 'https://downloads.example/other.zip',
					),
				),
			)
		);
		Functions\when( 'wp_get_theme' )->alias(
			static fn( $slug ) => new class( $slug ) {
				private $slug;
				public function __construct( $slug ) {
					$this->slug = $slug;
				}
				public function exists() {
					return true;
				}
				public function get( $key ) {
					return 'Name' === $key ? 'Corner Bakery' : '1.0';
				}
			}
		);

		$updates = ( new UpdatePreview( new Drift( new Themes() ) ) )->updates();

		$this->assertSame( array( 'corner-bakery' ), array_keys( $updates ) );
		$this->assertSame( '2.0', $updates['corner-bakery']['new_version'] );
	}

	public function test_preview_downloads_reads_and_deletes_the_package_and_fires_the_action(): void {
		$base    = self::p( 'One' );
		$preview = $this->preview_for( $base, self::p( 'One, site' ) );
		$zip     = $this->package( array( 'parts/header.html' => $base . self::p( 'Two' ) ) );
		$copy    = sys_get_temp_dir() . '/bto-dl-' . uniqid() . '.zip';
		copy( $zip, $copy );
		unlink( $zip );

		Functions\when( 'get_site_transient' )->justReturn( (object) array( 'response' => array( 'corner-bakery' => array( 'new_version' => '2.0', 'package' => 'https://downloads.example/x.zip' ) ) ) ); // phpcs:ignore
		Functions\when( 'wp_get_theme' )->alias(
			static fn( $slug ) => new class() {
				public function exists() {
					return false;
				}
			}
		);
		Functions\when( 'download_url' )->justReturn( $copy );
		Actions\expectDone( 'block_theme_ops_update_previewed' )->once();

		$result = $preview->preview( 'corner-bakery' );

		$this->assertSame( UpdatePreview::MERGES, $result['rows'][0]['outcome'] );
		$this->assertFileDoesNotExist( $copy, 'The download is deleted.' );
		$this->assertSame( $result['rows'], $preview->cached( 'corner-bakery', '2.0' )['rows'] );
	}

	public function test_a_theme_without_a_package_address_says_so(): void {
		Functions\when( 'get_site_transient' )->justReturn( (object) array( 'response' => array( 'corner-bakery' => array( 'new_version' => '2.0', 'package' => '' ) ) ) ); // phpcs:ignore
		Functions\when( 'wp_get_theme' )->alias( static fn() => new class() {
			public function exists() {
				return false;
			}
		} );

		$result = ( new UpdatePreview( new Drift( new Themes() ) ) )->preview( 'corner-bakery' );

		$this->assertSame( 'block_theme_ops_no_package', $result->get_error_code() );
		$this->assertSame( 'block_theme_ops_no_update', ( new UpdatePreview( new Drift( new Themes() ) ) )->preview( 'nothing' )->get_error_code() );
	}

	public function test_outcomes_have_labels_tones_and_sentences(): void {
		foreach ( array( UpdatePreview::MERGES, UpdatePreview::CONFLICTS, UpdatePreview::NO_BASE, UpdatePreview::OVERLAPS, UpdatePreview::APPLIES, UpdatePreview::REMOVED ) as $outcome ) {
			$this->assertNotSame( $outcome, UpdatePreview::label( $outcome ) );
			$this->assertContains( UpdatePreview::tone( $outcome ), array( 'good', 'warning', 'info', 'neutral' ) );
			$this->assertNotSame( '', UpdatePreview::explain( array( 'outcome' => $outcome, 'applied' => 2, 'conflicts' => 1 ) ) ); // phpcs:ignore
		}
	}
}
