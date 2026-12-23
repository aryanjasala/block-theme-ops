<?php
/**
 * Writes made with nobody signed in keep the block markup as it is.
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

final class Round8KsesTest extends PluginTestCase {

	private const MARKUP = '<!-- wp:html --><iframe src="https://example.com/map"></iframe><!-- /wp:html -->';

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'wp_set_object_terms' )->justReturn( array() );
		Functions\when( 'clean_post_cache' )->justReturn( null );
		Functions\when( 'kses_remove_filters' )->alias(
			static function () {
				remove_filter( 'content_save_pre', 'wp_filter_post_kses' );
			}
		);
		Functions\when( 'kses_init_filters' )->alias(
			static function () {
				add_filter( 'content_save_pre', 'wp_filter_post_kses' );
			}
		);
		Functions\when( 'wp_insert_post' )->alias(
			function ( $post ) {
				$id      = isset( $post['meta_input'] ) ? 100 : 101;
				$content = (string) ( $post['post_content'] ?? '' );
				// What core does to content while its filters are on.
				if ( false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' ) ) {
					$content = preg_replace( '#<iframe.*?</iframe>#s', '', $content );
				}
				if ( isset( $post['meta_input'] ) ) {
					$this->meta[ $id ] = $post['meta_input'];
				}
				$this->posts[ $id ] = new FakePost(
					array(
						'ID'           => $id,
						'post_type'    => $post['post_type'],
						'post_content' => $content,
					)
				);
				return $id;
			}
		);
		Functions\when( 'wp_delete_post' )->alias(
			function ( $id ) {
				unset( $this->posts[ (int) $id ] );
				return true;
			}
		);
		// kses_init() adds this for anyone without unfiltered_html, which includes no user at all.
		add_filter( 'content_save_pre', 'wp_filter_post_kses' );
	}

	/**
	 * Resets a customized header and takes the reset back.
	 *
	 * @return string What the restored copy holds.
	 */
	private function reset_and_undo(): string {
		$themes = new Themes();
		$this->write( 'parts/header.html', '<!-- wp:site-title /-->' );
		$post = $this->add_post( 7, Themes::TEMPLATE_PART, 'header', self::MARKUP );

		$drift      = new Drift( $themes );
		$operations = new Operations( $drift, new Backups(), new Snapshots( $themes ), new Alerts() );
		$operations->reset( $drift->item_for_post( $post ) );
		\WP_Query::$queue[] = array( 'posts' => array() );
		$id                 = $operations->undo( 100 );

		return $this->posts[ $id ]->post_content;
	}

	public function test_undo_without_a_user_puts_back_the_markup_unchanged(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );

		$this->assertSame( self::MARKUP, $this->reset_and_undo() );
		$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'The filters are back on afterwards.' );
	}

	public function test_a_signed_in_user_keeps_the_filters_core_gave_them(): void {
		$this->assertStringNotContainsString( '<iframe', $this->reset_and_undo() );
	}
}
