<?php
/**
 * Tests for the privacy export and erase of change requests.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps\Tests\Unit;

use AryanX\Axle\BlockThemeOps\Privacy;
use AryanX\Axle\BlockThemeOps\Requests;
use Brain\Monkey\Functions;

final class PrivacyTest extends PluginTestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'get_user_by' )->justReturn( (object) array( 'ID' => 9 ) );
		Functions\when( 'wp_generate_password' )->justReturn( 'abcdefghijkl' );
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'wp_reset_postdata' )->justReturn( null );
	}

	public function test_change_requests_are_exported_and_erased_for_the_person(): void {
		$requests = new Requests();
		$requests->add( 'parts/header', '<p>x</p>', 9 );

		$privacy = new Privacy( $requests );
		$export  = $privacy->export( 'a@example.com', 1 );

		$this->assertCount( 1, $export['data'] );
		$this->assertSame( 'parts/header', $export['data'][0]['data'][0]['value'] );

		$erased = $privacy->erase( 'a@example.com', 1 );

		$this->assertTrue( $erased['items_removed'] );
		$this->assertSame( 0, $requests->all()[0]['user'], 'The edit stays, the person is gone from it.' );
		$this->assertSame( array(), $requests->for_user( 9 ) );
	}
}
