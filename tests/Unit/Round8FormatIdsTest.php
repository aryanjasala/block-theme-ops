<?php
/**
 * --format=ids prints something the next command can take.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps\Tests\Unit;

use AryanX\Axle\BlockThemeOps\Cli\Command;
use AryanX\Axle\BlockThemeOps\Locks;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/round8-wpcli.php';

final class Round8FormatIdsTest extends TestCase {

	public function test_locks_print_their_item_keys(): void {
		\WP_CLI::$out = array();
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		// As core's: rows without the field are left out.
		Functions\when( 'wp_list_pluck' )->alias( 'array_column' );
		$locks = \Mockery::mock( Locks::class );
		$locks->shouldReceive( 'theme_items' )->andReturn(
			array(
				array(
					'key'  => 'parts/header',
					'type' => 'wp_template_part',
					'slug' => 'header',
					'file' => 'parts/header.html',
				),
			)
		);
		$locks->shouldReceive( 'is_locked' )->andReturn( true );
		$locks->shouldReceive( 'enforced' )->andReturn( true );

		$class    = new \ReflectionClass( Command::class );
		$command  = $class->newInstanceWithoutConstructor();
		$property = $class->getProperty( 'locks' );
		$property->setAccessible( true );
		$property->setValue( $command, $locks );

		$command->locks( array(), array( 'format' => 'ids' ) );

		$this->assertSame( 'parts/header', end( \WP_CLI::$out ) );
	}
}
