<?php
/**
 * An undo that leaves items behind can be run again for them.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps\Tests\Unit;

use AryanX\Axle\BlockThemeOps\Alerts;
use AryanX\Axle\BlockThemeOps\AutoMerge;
use AryanX\Axle\BlockThemeOps\Backups;
use AryanX\Axle\BlockThemeOps\Drift;
use AryanX\Axle\BlockThemeOps\Importer;
use AryanX\Axle\BlockThemeOps\Merger;
use AryanX\Axle\BlockThemeOps\Settings;
use AryanX\Axle\BlockThemeOps\Themes;
use Brain\Monkey\Functions;

final class Round8PartialUndoTest extends PluginTestCase {

	protected function setUp(): void {
		parent::setUp();
		// Slashes as WordPress handles them: the caller adds them, post and meta writes take them off.
		Functions\when( 'wp_slash' )->alias( fn( $value ) => $this->slashes( $value, 'addslashes' ) );
		Functions\when( 'wp_insert_post' )->alias(
			function ( $post ) {
				$post             = $this->slashes( $post, 'stripslashes' );
				$this->meta[100]  = $post['meta_input'];
				$this->posts[100] = new FakePost(
					array(
						'ID'        => 100,
						'post_type' => $post['post_type'],
					)
				);
				return 100;
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ (int) $id ][ $key ] = $this->slashes( $value, 'stripslashes' );
				return true;
			}
		);
		Functions\when( 'wp_update_post' )->alias(
			function ( $post ) {
				$post = $this->slashes( $post, 'stripslashes' );
				$this->posts[ $post['ID'] ]->post_content = $post['post_content'];
				return $post['ID'];
			}
		);
		Functions\when( 'wp_delete_post' )->alias(
			function ( $id ) {
				unset( $this->posts[ (int) $id ] );
				return true;
			}
		);
	}

	private function slashes( $value, string $with ) {
		if ( is_array( $value ) ) {
			return array_map( fn( $one ) => $this->slashes( $one, $with ), $value );
		}
		return is_string( $value ) ? $with( $value ) : $value;
	}

	private function text( string $words ): string {
		return '<!-- wp:paragraph --><p>' . $words . '</p><!-- /wp:paragraph -->';
	}

	private function record( int $id, string $slug ): array {
		return array(
			'key'       => 'parts/' . $slug,
			'post_type' => Themes::TEMPLATE_PART,
			'post_id'   => $id,
			'action'    => 'updated',
			'before'    => $this->text( 'Before \\ ' . $slug ),
			'after'     => $this->text( 'Imported ' . $slug ),
		);
	}

	public function test_a_partly_undone_import_can_be_finished_later(): void {
		$backups  = new Backups();
		$importer = new Importer( new Drift( new Themes() ), $backups, new Alerts() );
		$this->add_post( 7, Themes::TEMPLATE_PART, 'header', $this->text( 'Imported header' ) );
		$this->add_post( 8, Themes::TEMPLATE_PART, 'footer', $this->text( 'Edited since' ) );
		$id    = $backups->create_import( 'corner-bakery', array( $this->record( 7, 'header' ), $this->record( 8, 'footer' ) ) );
		$until = $backups->get( $id )['undo_until'];

		$first = $importer->undo( $backups->get( $id ) );

		$this->assertSame( array( 'parts/header' ), $first['undone'] );
		$left = $backups->get( $id );
		$this->assertNotNull( $left, 'The backup stays.' );
		$this->assertSame( array( $this->record( 8, 'footer' ) ), $left['records'] );
		$this->assertSame( $until, $left['undo_until'] );

		// The header is not undone twice, even if it now reads as imported again.
		$this->posts[7]->post_content = $this->text( 'Imported header' );
		$this->posts[8]->post_content = $this->text( 'Imported footer' );
		$second                       = $importer->undo( $left );

		$this->assertSame( array( 'parts/footer' ), $second['undone'] );
		$this->assertSame( $this->text( 'Before \\ footer' ), $this->posts[8]->post_content );
		$this->assertSame( $this->text( 'Imported header' ), $this->posts[7]->post_content );
		$this->assertNull( $backups->get( $id ), 'Everything is back, so the backup goes.' );
	}

	public function test_a_partly_undone_theme_update_keeps_the_skipped_items(): void {
		$other                              = array(
			'id'     => 'rec0',
			'merged' => array(
				array(
					'key'    => 'parts/other',
					'backup' => 4,
				),
			),
		);
		$this->options[ AutoMerge::OPTION ] = array(
			$other,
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
		$live    = array( 4, 5, 6 );
		$backups = \Mockery::mock( Backups::class );
		$backups->shouldReceive( 'get' )->andReturnUsing(
			function ( $id ) use ( &$live ) {
				return in_array( $id, $live, true ) ? array( 'id' => $id ) : null;
			}
		);
		$changed = true;
		$merger  = \Mockery::mock( Merger::class );
		$merger->shouldReceive( 'undo' )->andReturnUsing(
			function ( array $backup ) use ( &$live, &$changed ) {
				if ( 6 === $backup['id'] && $changed ) {
					return new \WP_Error( 'x', 'Changed again.' );
				}
				$live = array_values( array_diff( $live, array( $backup['id'] ) ) );
				return 1;
			}
		);
		$auto = new AutoMerge( new Settings(), $merger, $backups, new Themes() );

		$auto->undo( 'rec1' );

		$this->assertSame( array( 'parts/footer' ), array_column( $auto->get( 'rec1' )['merged'], 'key' ) );
		$this->assertSame( array( 'parts/footer' ), array_column( $this->options[ AutoMerge::OPTION ][1]['merged'], 'key' ) );

		$changed = false;
		$second  = $auto->undo( 'rec1' );

		$this->assertSame( array( 'parts/footer' ), $second['undone'] );
		$this->assertNull( $auto->get( 'rec1' ) );
		$this->assertSame( array( 'rec0' ), array_column( $this->options[ AutoMerge::OPTION ], 'id' ) );
	}
}
