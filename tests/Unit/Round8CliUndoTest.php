<?php
/**
 * Undo from WP-CLI fails when an item stayed as it was.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps\Tests\Unit;

use AryanX\Axle\BlockThemeOps\Cli\Command;
use AryanX\Axle\BlockThemeOps\AutoMerge;
use AryanX\Axle\BlockThemeOps\Backups;
use AryanX\Axle\BlockThemeOps\Merger;
use AryanX\Axle\BlockThemeOps\Operations;
use AryanX\Axle\BlockThemeOps\Settings;
use AryanX\Axle\BlockThemeOps\Themes;

require_once dirname( __DIR__ ) . '/Stubs/round8-wpcli.php';

final class Round8CliUndoTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::$out = array();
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

	public function test_a_partly_undone_import_is_an_error(): void {
		$operations = \Mockery::mock( Operations::class );
		$operations->shouldReceive( 'undo_change' )->andReturn(
			array(
				'kind'    => 'import',
				'post_id' => 0,
				'undone'  => array( 'parts/header' ),
				'skipped' => array( 'parts/footer' => 'Changed again.' ),
			)
		);
		$this->expectExceptionMessage( '1 item(s) could not be put back. The rest can still be undone with: wp block-theme-ops undo 5' );

		$this->command( array( 'operations' => $operations ) )->undo( array( '5' ) );
	}

	public function test_a_partly_undone_theme_update_is_an_error(): void {
		$this->options[ AutoMerge::OPTION ] = array(
			array(
				'id'     => 'rec1',
				'merged' => array(
					array(
						'key'    => 'parts/header',
						'backup' => 5,
					),
					array(
						'key'    => 'parts/footer',
						'backup' => 6,
					),
				),
			),
		);
		$backups = \Mockery::mock( Backups::class );
		$backups->shouldReceive( 'get' )->with( 5 )->andReturn( array( 'id' => 5 ) );
		$backups->shouldReceive( 'get' )->with( 6 )->andReturn( array( 'id' => 6 ) );
		$merger = \Mockery::mock( Merger::class );
		$merger->shouldReceive( 'undo' )->andReturn( new \WP_Error( 'x', 'Changed again.' ), 11 );
		$auto = new AutoMerge( new Settings(), $merger, $backups, new Themes() );

		$this->expectExceptionMessage( '1 item(s) could not be put back. The rest can still be undone with: wp block-theme-ops undo-auto-merge rec1' );

		$this->command( array( 'auto_merge' => $auto ) )->undo_auto_merge( array( 'rec1' ) );
	}
}
