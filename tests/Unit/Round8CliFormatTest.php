<?php
/**
 * With --format=json a command prints the data and nothing else.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps\Tests\Unit;

use AryanX\Axle\BlockThemeOps\Cli\Command;
use AryanX\Axle\BlockThemeOps\Drift;
use AryanX\Axle\BlockThemeOps\Importer;
use AryanX\Axle\BlockThemeOps\Locks;
use AryanX\Axle\BlockThemeOps\UpdatePreview;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/round8-wpcli.php';

final class Round8CliFormatTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::$out = array();
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
	}

	private function command( array $parts ): Command {
		$class   = new \ReflectionClass( Command::class );
		$command = $class->newInstanceWithoutConstructor();
		foreach ( $parts as $name => $part ) {
			$property = $class->getProperty( $name );
			$property->setAccessible( true );
			$property->setValue( $command, $part );
		}
		return $command;
	}

	private function assert_only_json(): void {
		$this->assertCount( 1, \WP_CLI::$out, implode( "\n", \WP_CLI::$out ) );
		$this->assertNotNull( json_decode( \WP_CLI::$out[0] ) );
	}

	public function test_locks(): void {
		$locks = \Mockery::mock( Locks::class );
		$locks->shouldReceive( 'theme_items' )->andReturn( array() );
		$locks->shouldReceive( 'enforced' )->andReturn( true );

		$this->command( array( 'locks' => $locks ) )->locks( array(), array( 'format' => 'json' ) );

		$this->assert_only_json();
	}

	public function test_preview_update(): void {
		$updates = \Mockery::mock( UpdatePreview::class );
		$updates->shouldReceive( 'updates' )->andReturn( array( 'corner-bakery' => array() ) );
		$updates->shouldReceive( 'preview' )->andReturn(
			array(
				'name'        => 'Corner Bakery',
				'version'     => '1.0',
				'new_version' => '1.1',
				'unchanged'   => 2,
				'rows'        => array(),
			)
		);

		$this->command( array( 'updates' => $updates ) )->preview_update( array(), array( 'format' => 'json' ) );

		$this->assert_only_json();
	}

	public function test_import_dry_run(): void {
		$importer = \Mockery::mock( Importer::class );
		$importer->shouldReceive( 'read_zip' )->andReturn( array() );
		$importer->shouldReceive( 'plan' )->andReturn(
			array(
				'rejected' => array(),
				'entries'  => array(),
				'notes'    => array(
					'navigation' => array(),
					'media'      => array(),
					'site_url'   => array( 'https://old.test', 'https://new.test' ),
				),
			)
		);

		$this->command( array( 'importer' => $importer ) )->import(
			array( 'theme.zip' ),
			array(
				'format'  => 'json',
				'dry-run' => true,
			)
		);

		$this->assert_only_json();
	}

	public function test_export_with_nothing_to_export(): void {
		$drift = \Mockery::mock( Drift::class );
		$drift->shouldReceive( 'items' )->andReturn( array() );

		$this->command( array( 'drift' => $drift ) )->export( array(), array( 'format' => 'json' ) );

		$this->assert_only_json();
	}
}
