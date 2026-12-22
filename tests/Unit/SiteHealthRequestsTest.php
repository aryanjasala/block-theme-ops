<?php
/**
 * Tests for the Site Health test of change requests.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps\Tests\Unit;

use AryanX\Axle\BlockThemeOps\Drift;
use AryanX\Axle\BlockThemeOps\Health\SiteHealth;
use AryanX\Axle\BlockThemeOps\Requests;
use AryanX\Axle\BlockThemeOps\Themes;
use Brain\Monkey\Functions;

final class SiteHealthRequestsTest extends PluginTestCase {

	private function health(): SiteHealth {
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( fn( $args, $url ) => $url . '?' . http_build_query( $args ) );

		return new SiteHealth( new Drift( new Themes() ), null, new Requests() );
	}

	public function test_the_test_is_added_only_with_requests(): void {
		$tests = $this->health()->add_test( array() );
		$this->assertArrayHasKey( SiteHealth::REQUESTS_TEST, $tests['direct'] );

		$without = ( new SiteHealth( new Drift( new Themes() ) ) )->add_test( array() );
		$this->assertArrayNotHasKey( SiteHealth::REQUESTS_TEST, $without['direct'] );
	}

	public function test_no_request_is_good(): void {
		$result = $this->health()->run_requests();

		$this->assertSame( 'good', $result['status'] );
		$this->assertSame( SiteHealth::REQUESTS_TEST, $result['test'] );
	}

	public function test_waiting_requests_are_recommended_with_the_count(): void {
		$this->options['block_theme_ops_requests'] = array(
			array(
				'id'      => 'a1',
				'key'     => 'parts/header',
				'user'    => 5,
				'time'    => 1,
				'content' => '<p>x</p>',
			),
		);
		Functions\when( '_n' )->alias( fn( $single, $plural, $number ) => 1 === $number ? $single : $plural );

		$result = $this->health()->run_requests();

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( '1 template change request is waiting', $result['label'] );
		$this->assertStringContainsString( 'tab=locks', $result['actions'] );
	}
}
