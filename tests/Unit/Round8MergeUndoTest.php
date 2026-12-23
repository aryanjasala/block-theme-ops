<?php
/**
 * Undoing a merge from WP-CLI, where nobody is signed in.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps\Tests\Unit;

use AryanX\Axle\BlockThemeOps\Alerts;
use AryanX\Axle\BlockThemeOps\Backups;
use AryanX\Axle\BlockThemeOps\Drift;
use AryanX\Axle\BlockThemeOps\Merger;
use AryanX\Axle\BlockThemeOps\Operations;
use AryanX\Axle\BlockThemeOps\Snapshots;
use AryanX\Axle\BlockThemeOps\Themes;
use Brain\Monkey\Functions;

final class Round8MergeUndoTest extends PluginTestCase {

	private const OURS = '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Mine</p><!-- /wp:paragraph -->';

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'wp_insert_post' )->alias(
			function ( $post ) {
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
		Functions\when( 'wp_update_post' )->alias(
			function ( $post ) {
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

		// What WordPress answers when nobody is signed in.
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'current_user_can' )->justReturn( false );
	}

	private function merged_header(): Operations {
		$themes = new Themes();
		$this->write( 'parts/header.html', '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph -->' );
		$post = $this->add_post( 7, Themes::TEMPLATE_PART, 'header', self::OURS );
		( new Snapshots( $themes ) )->record( $post, 'save' );
		$this->write( 'parts/header.html', '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph --><!-- wp:site-title /-->' );

		$drift     = new Drift( $themes );
		$backups   = new Backups();
		$snapshots = new Snapshots( $themes );
		$alerts    = new Alerts();
		$merger    = new Merger( $drift, $backups, $snapshots, $alerts );
		$merger->apply( $drift->item_for_post( $post ), array() );

		return new Operations( $drift, $backups, $snapshots, $alerts, null, $merger );
	}

	public function test_a_merge_can_be_undone_from_the_command_line(): void {
		$result = $this->merged_header()->undo_change( 100 );

		$this->assertIsArray( $result );
		$this->assertSame( self::OURS, $this->posts[7]->post_content );
	}

	public function test_the_screen_still_asks_for_the_capability_of_the_post(): void {
		$result = $this->merged_header()->undo_change( 100, true );

		$this->assertSame( 'block_theme_ops_forbidden', $result->get_error_code() );
	}
}
