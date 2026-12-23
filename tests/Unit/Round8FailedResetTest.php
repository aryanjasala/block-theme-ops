<?php
/**
 * A reset that WordPress refuses leaves the item as it was.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps\Tests\Unit;

use AryanX\Axle\BlockThemeOps\Alerts;
use AryanX\Axle\BlockThemeOps\Backups;
use AryanX\Axle\BlockThemeOps\Drift;
use AryanX\Axle\BlockThemeOps\Operations;
use AryanX\Axle\BlockThemeOps\Snapshots;
use AryanX\Axle\BlockThemeOps\Themes;
use Brain\Monkey\Functions;

final class Round8FailedResetTest extends PluginTestCase {

	public function test_a_failed_global_styles_reset_keeps_the_snapshot_and_the_kept_mark(): void {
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
		Functions\when( 'wp_delete_post' )->justReturn( true );
		Functions\when( 'wp_update_post' )->justReturn( new \WP_Error( 'db_update_error', 'Could not update post in the database.' ) );
		$post = $this->add_post( 9, Themes::GLOBAL_STYLES, 'wp-global-styles-corner-bakery', '{"isGlobalStylesUserThemeJSON":true,"version":3}' );

		$snapshot      = array( 'hash' => 'abc' );
		$this->meta[9] = array(
			Drift::SNAPSHOT_META => $snapshot,
			Drift::KEPT_META     => 'abc',
		);

		$themes     = new Themes();
		$drift      = new Drift( $themes );
		$operations = new Operations( $drift, new Backups(), new Snapshots( $themes ), new Alerts() );
		$item       = array(
			'id'     => 9,
			'key'    => 'styles',
			'title'  => 'Global styles',
			'status' => Drift::CUSTOMIZED,
			'file'   => 'theme.json',
			'theme'  => 'corner-bakery',
			'author' => 1,
		);

		$result = $operations->reset( $item );

		$this->assertSame( 'block_theme_ops_reset_failed', $result->get_error_code() );
		$this->assertSame( $snapshot, $this->meta[9][ Drift::SNAPSHOT_META ] ?? null );
		$this->assertSame( 'abc', $this->meta[9][ Drift::KEPT_META ] ?? null );
	}
}
