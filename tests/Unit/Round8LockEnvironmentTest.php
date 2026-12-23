<?php
/**
 * A misspelled environment name changes nothing.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps\Tests\Unit;

use AryanX\Axle\BlockThemeOps\Cli\Command;
use AryanX\Axle\BlockThemeOps\Locks;

require_once dirname( __DIR__ ) . '/Stubs/round8-wpcli.php';

final class Round8LockEnvironmentTest extends TestCase {

	public function test_a_misspelled_environment_is_an_error_and_saves_nothing(): void {
		$locks = \Mockery::mock( Locks::class );
		$locks->shouldNotReceive( 'update' );
		$locks->shouldNotReceive( 'set_items' );
		$locks->shouldReceive( 'get' )->andReturn(
			array(
				'all'          => false,
				'items'        => array(),
				'environments' => array(),
			)
		);
		$locks->shouldReceive( 'environments' )->andReturn( array() );

		$class    = new \ReflectionClass( Command::class );
		$command  = $class->newInstanceWithoutConstructor();
		$property = $class->getProperty( 'locks' );
		$property->setAccessible( true );
		$property->setValue( $command, $locks );

		$this->expectExceptionMessage( 'Not an environment: prod.' );

		$command->lock( array( 'parts/header' ), array( 'environments' => 'prod' ) );
	}
}
