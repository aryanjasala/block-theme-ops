<?php
/**
 * Tests for merging a theme update by itself, with one Undo.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps\Tests\Unit;

use AryanX\Axle\BlockThemeOps\AutoMerge;
use AryanX\Axle\BlockThemeOps\Backups;
use AryanX\Axle\BlockThemeOps\Merger;
use AryanX\Axle\BlockThemeOps\Settings;
use AryanX\Axle\BlockThemeOps\Themes;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;

final class AutoMergeTest extends PluginTestCase {

	/**
	 * Merger.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $merger;

	/**
	 * Backups.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $backups;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_generate_password' )->justReturn( 'abcdefghijkl' );
		$this->merger  = Mockery::mock( Merger::class );
		$this->backups = Mockery::mock( Backups::class );
		Functions\when( 'wp_get_theme' )->justReturn(
			new class() {
				public function get( string $header ): string {
					return 'Name' === $header ? 'Corner Bakery' : '1.2';
				}
			}
		);
	}

	protected function tearDown(): void {
		Mockery::close();
		parent::tearDown();
	}

	private function auto( bool $on = true ): AutoMerge {
		$this->options[ Settings::OPTION ] = array( 'auto_merge' => $on );

		return new AutoMerge( new Settings(), $this->merger, $this->backups, new Themes() );
	}

	private static function item( string $slug ): array {
		return array(
			'key'   => 'parts/' . $slug,
			'title' => ucfirst( $slug ),
		);
	}

	public function test_it_does_nothing_until_it_is_turned_on(): void {
		$this->merger->shouldNotReceive( 'plan' );

		$this->assertNull( $this->auto( false )->run( array( self::item( 'header' ) ) ) );
		$this->assertSame( array(), $this->auto( false )->records() );
	}

	public function test_clean_merges_are_applied_and_conflicts_are_left_for_the_person(): void {
		$this->merger->shouldReceive( 'plan' )->with( self::item( 'header' ) )->andReturn( array( 'resolved' => true, 'key' => 'k1' ) ); // phpcs:ignore
		$this->merger->shouldReceive( 'plan' )->with( self::item( 'footer' ) )->andReturn( array( 'resolved' => false, 'key' => 'k2' ) ); // phpcs:ignore
		$this->merger->shouldReceive( 'plan' )->with( self::item( 'sidebar' ) )->andReturn( new \WP_Error( 'x', 'No copy from the time of the edit.' ) );
		$this->merger->shouldReceive( 'apply' )->once()->with( self::item( 'header' ), array(), 'k1' )->andReturn( array( 'backup' => 55 ) );
		$this->backups->shouldReceive( 'get' )->with( 55 )->andReturn( array( 'id' => 55 ) );
		Actions\expectDone( 'block_theme_ops_auto_merged' )->once();

		$auto   = $this->auto();
		$record = $auto->run( array( self::item( 'header' ), self::item( 'footer' ), self::item( 'sidebar' ) ) );

		$this->assertSame( array( 'parts/header' ), array_column( $record['merged'], 'key' ) );
		$this->assertSame( 55, $record['merged'][0]['backup'] );
		$this->assertSame( array( 'parts/footer', 'parts/sidebar' ), array_column( $record['left'], 'key' ) );
		$this->assertSame( 'No copy from the time of the edit.', $record['left'][1]['reason'] );
		$this->assertCount( 1, $auto->records() );
	}

	public function test_the_limit_leaves_the_rest_for_the_person(): void {
		Filters\expectApplied( 'block_theme_ops_auto_merge_limit' )->andReturn( 1 );
		$this->merger->shouldReceive( 'plan' )->once()->andReturn( array( 'resolved' => true, 'key' => 'k' ) ); // phpcs:ignore
		$this->merger->shouldReceive( 'apply' )->once()->andReturn( array( 'backup' => 1 ) );

		$record = $this->auto()->run( array( self::item( 'a' ), self::item( 'b' ) ) );

		$this->assertCount( 1, $record['merged'] );
		$this->assertSame( 'parts/b', $record['left'][0]['key'] );
	}

	public function test_the_filter_can_turn_it_off(): void {
		Filters\expectApplied( 'block_theme_ops_auto_merge' )->andReturn( false );
		$this->merger->shouldNotReceive( 'plan' );

		$this->assertNull( $this->auto()->run( array( self::item( 'header' ) ) ) );
	}

	public function test_one_undo_puts_every_merged_item_back_and_lists_what_it_could_not(): void {
		$this->options[ AutoMerge::OPTION ] = array(
			array(
				'id'     => 'rec1',
				'time'   => 1,
				'theme'  => 'x',
				'merged' => array(
					array( 'key' => 'parts/header', 'title' => 'Header', 'backup' => 5 ), // phpcs:ignore
					array( 'key' => 'parts/footer', 'title' => 'Footer', 'backup' => 6 ), // phpcs:ignore
				),
				'left'   => array(),
			),
		);
		$this->backups->shouldReceive( 'get' )->with( 5 )->andReturn( array( 'id' => 5 ) );
		$this->backups->shouldReceive( 'get' )->with( 6 )->andReturn( array( 'id' => 6 ) );
		$this->merger->shouldReceive( 'undo' )->with( array( 'id' => 5 ), false )->andReturn( 11 );
		$this->merger->shouldReceive( 'undo' )->with( array( 'id' => 6 ), false )->andReturn( new \WP_Error( 'x', 'Someone customized this item again.' ) );
		Actions\expectDone( 'block_theme_ops_auto_merge_undone' )->once();

		$result = $this->auto()->undo( 'rec1' );

		$this->assertSame( array( 'parts/header' ), $result['undone'] );
		$this->assertSame( array( 'parts/footer' => 'Someone customized this item again.' ), $result['skipped'] );
		$this->assertSame( array( 'parts/footer' ), array_column( $this->options[ AutoMerge::OPTION ][0]['merged'], 'key' ), 'The record keeps what was left.' );
	}

	public function test_the_record_keeps_the_theme_that_undo_leaves_installed(): void {
		$this->merger->shouldReceive( 'plan' )->andReturn( array( 'resolved' => true, 'key' => 'k1' ) ); // phpcs:ignore
		$this->merger->shouldReceive( 'apply' )->andReturn( array( 'backup' => 55 ) );
		$this->backups->shouldReceive( 'get' )->andReturn( array( 'id' => 55 ) );

		$auto = $this->auto();
		$auto->run( array( self::item( 'header' ) ) );

		$this->assertSame( 'Corner Bakery 1.2', $auto->records()[0]['installed'] );
	}

	public function test_undo_that_changes_nothing_keeps_the_record_and_says_why(): void {
		$this->options[ AutoMerge::OPTION ] = array(
			array( 'id' => 'rec1', 'time' => 1, 'theme' => 'x', 'merged' => array( array( 'key' => 'parts/header', 'title' => 'Header', 'backup' => 5 ) ), 'left' => array() ), // phpcs:ignore
		);
		$this->backups->shouldReceive( 'get' )->with( 5 )->andReturn( array( 'id' => 5 ) );
		$this->merger->shouldReceive( 'undo' )->andReturn( new \WP_Error( 'x', 'Nope.' ) );

		$result = $this->auto()->undo( 'rec1' );

		$this->assertSame( 'block_theme_ops_cannot_undo', $result->get_error_code() );
		$this->assertCount( 1, $this->options[ AutoMerge::OPTION ] );
	}

	public function test_a_record_whose_backups_are_gone_is_not_listed_and_cannot_be_undone(): void {
		$this->options[ AutoMerge::OPTION ] = array(
			array( 'id' => 'rec1', 'time' => 1, 'theme' => 'x', 'merged' => array( array( 'key' => 'parts/header', 'title' => 'Header', 'backup' => 5 ) ), 'left' => array() ), // phpcs:ignore
		);
		$this->backups->shouldReceive( 'get' )->with( 5 )->andReturn( null );

		$auto = $this->auto();

		$this->assertSame( array(), $auto->records() );
		$this->assertSame( 'block_theme_ops_not_found', $auto->undo( 'rec1' )->get_error_code() );
	}
}
