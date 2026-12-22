<?php
/**
 * Tests for reset, undo, keep and backups.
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
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class OperationsTest extends PluginTestCase {

	/**
	 * Posts passed to wp_insert_post(), by the ID they got.
	 *
	 * @var array<int, array>
	 */
	private $inserted = array();

	/**
	 * Post IDs deleted.
	 *
	 * @var int[]
	 */
	private $deleted = array();

	protected function setUp(): void {
		parent::setUp();

		$this->inserted = array();
		$this->deleted  = array();
		Functions\when( 'wp_insert_post' )->alias(
			function ( $post ) {
				$id                    = 100 + count( $this->inserted );
				$this->inserted[ $id ] = $post;
				foreach ( $post['meta_input'] ?? array() as $key => $value ) {
					$this->meta[ $id ][ $key ] = $value;
				}
				$this->posts[ $id ] = new FakePost(
					array(
						'ID'        => $id,
						'post_type' => $post['post_type'],
					)
				);
				return $id;
			}
		);
		Functions\when( 'wp_delete_post' )->alias(
			function ( $id ) {
				$this->deleted[] = (int) $id;
				unset( $this->posts[ (int) $id ] );
				return true;
			}
		);
		Functions\when( 'wp_set_object_terms' )->justReturn( array() );
		Functions\when( 'clean_post_cache' )->justReturn( null );
	}

	/**
	 * The header part, customized and then changed by a deploy.
	 *
	 * @return array{0: Operations, 1: array}
	 */
	private function setup_header(): array {
		$themes = new Themes();
		$post   = $this->add_post( 7, Themes::TEMPLATE_PART, 'header', 'edited' );
		$this->terms[7]['wp_template_part_area'] = array( 'header' );
		( new Snapshots( $themes ) )->record( $post, 'save' );
		$drift = new Drift( $themes );

		return array( new Operations( $drift, new Backups(), new Snapshots( $themes ), new Alerts() ), $drift->item_for_post( $post ) );
	}

	public function test_reset_backs_up_then_deletes_and_fires_the_action(): void {
		list( $operations, $item ) = $this->setup_header();
		( new Alerts() )->add( array( 7 ), 'cron' );

		Actions\expectDone( 'block_theme_ops_reset' )->once()->with( $item, 100 );
		$result = $operations->reset( $item );

		$this->assertSame( 100, $result['backup'] );
		$this->assertSame( array( 7 ), $this->deleted );
		$backup = $this->inserted[100];
		$this->assertSame( Backups::POST_TYPE, $backup['post_type'] );
		$this->assertSame( 'edited', $backup['meta_input'][ Backups::DATA_META ]['content'] );
		$this->assertSame( 'header', $backup['meta_input'][ Backups::DATA_META ]['area'] );
		$this->assertSame( 'save', $backup['meta_input'][ Backups::DATA_META ]['snapshot']['source'] );
		$this->assertSame( array(), ( new Alerts() )->ids() );
	}

	public function test_items_without_a_theme_file_cannot_be_reset(): void {
		list( $operations ) = $this->setup_header();
		Actions\expectDone( 'block_theme_ops_reset' )->never();

		$this->assertSame( 'block_theme_ops_no_file', $operations->reset( array( 'file' => '' ) )->get_error_code() );
	}

	public function test_undo_restores_the_post_its_terms_and_snapshot(): void {
		list( $operations, $item ) = $this->setup_header();
		$snapshot                  = Drift::snapshot( 7 );
		$operations->reset( $item );

		\WP_Query::$queue[] = array( 'posts' => array() );

		Actions\expectDone( 'block_theme_ops_reset_undone' )->once()->with( \Mockery::on( fn( $b ) => 'header' === $b['slug'] ), 101 );
		$this->assertSame( 101, $operations->undo( 100 ) );

		$restored = $this->inserted[101];
		$this->assertSame( array( 7, 'wp_template_part', 'header', 'edited' ), array( $restored['import_id'], $restored['post_type'], $restored['post_name'], $restored['post_content'] ) );
		$this->assertSame( $snapshot['hash'], Drift::snapshot( 101 )['hash'] );
		$this->assertContains( 100, $this->deleted, 'The backup is removed once used.' );
	}

	public function test_undo_refuses_when_the_item_was_customized_again_or_the_backup_expired(): void {
		list( $operations, $item ) = $this->setup_header();
		$operations->reset( $item );

		\WP_Query::$queue[] = array( 'posts' => array( 55 ) );
		$this->assertSame( 'block_theme_ops_exists', $operations->undo( 100 )->get_error_code() );

		$this->meta[100][ Backups::UNDO_UNTIL ] = time() - 1;
		$this->assertSame( 'block_theme_ops_expired', $operations->undo( 100 )->get_error_code() );
		$this->assertSame( 'block_theme_ops_no_backup', $operations->undo( 999 )->get_error_code() );
	}

	public function test_undo_checks_the_capability_of_the_post_when_asked_to(): void {
		$locked = false;
		Functions\when( 'current_user_can' )->alias( function ( $cap ) use ( &$locked ) {
			return ! $locked || 'edit_post' !== $cap;
		} );
		list( $operations, $item ) = $this->setup_header();
		$operations->reset( $item );
		$this->add_post( 7, Themes::TEMPLATE_PART, 'header', 'edited' );
		\WP_Query::$queue[] = array( 'posts' => array() );
		$locked = true;

		$this->assertSame( 'block_theme_ops_forbidden', $operations->undo( 100, true )->get_error_code() );
		$this->assertSame( 'block_theme_ops_forbidden', $operations->undo_change( 100, true )->get_error_code() );
		$this->assertArrayHasKey( 100, $this->meta, 'The backup stays.' );
	}

	public function test_keep_stores_the_file_hash_and_fires_the_action(): void {
		list( $operations, $item ) = $this->setup_header();

		Actions\expectDone( 'block_theme_ops_acknowledged' )->once()->with( $item );
		$operations->keep( $item );
		$this->assertSame( $item['file_hash'], $this->meta[7][ Drift::KEPT_META ] );

		$operations->unkeep( $item );
		$this->assertArrayNotHasKey( Drift::KEPT_META, $this->meta[7] );
	}

	public function test_backup_days_are_filtered_and_clamped(): void {
		$this->assertSame( 30, Backups::days() );

		Filters\expectApplied( 'block_theme_ops_backup_days' )->once()->with( 30 )->andReturn( 7 );
		$this->assertSame( 7, Backups::days() );

		Filters\expectApplied( 'block_theme_ops_backup_days' )->once()->andReturn( -5 );
		$this->assertSame( 1, Backups::days() );
	}

	public function test_cleanup_deletes_expired_backups_in_batches_and_fires_the_action(): void {
		\WP_Query::$queue[] = array( 'posts' => array( 31, 32 ) );
		Filters\expectApplied( 'block_theme_ops_cleanup_batch' )->once()->with( 50 )->andReturn( 9999 );
		Actions\expectDone( 'block_theme_ops_backups_expired' )->once()->with( array( 31, 32 ) );

		$this->assertSame( array( 31, 32 ), ( new Backups() )->cleanup() );
		$this->assertSame( 500, end( \WP_Query::$made )['posts_per_page'], 'The batch is capped.' );
	}

	public function test_undo_says_so_when_the_same_copy_is_back_already(): void {
		list( $operations, $item ) = $this->setup_header();
		$operations->reset( $item );
		$backup = ( new Backups() )->get( 100 );

		// An undo in an activity log put the same database copy back, with a new post ID.
		$this->add_post( 55, Themes::TEMPLATE_PART, 'header', 'edited' );
		\WP_Query::$queue[] = array( 'posts' => array( 55 ) );
		$this->assertSame( Operations::RESTORED, $operations->undo_blocker( $backup ) );

		\WP_Query::$queue[] = array( 'posts' => array( 55 ) );
		Actions\expectDone( 'block_theme_ops_reset_undone' )->never();
		$error = $operations->undo( 100 );
		$this->assertSame( 'block_theme_ops_already_back', $error->get_error_code() );
		$this->assertSame( 'This database copy is back already, for example through an undo in an activity log. There is nothing to undo.', $error->get_error_message() );
		$this->assertArrayNotHasKey( 101, $this->inserted, 'nothing was inserted' );

		// Customized again with other content is a different story.
		$this->posts[55]->post_content = 'edited again';
		\WP_Query::$queue[]            = array( 'posts' => array( 55 ) );
		$this->assertSame( Operations::CUSTOMIZED, $operations->undo_blocker( $backup ) );

		// Nothing there: undo can go ahead.
		\WP_Query::$queue[] = array( 'posts' => array() );
		$this->assertSame( '', $operations->undo_blocker( $backup ) );
	}

	public function test_the_undo_blocked_message_has_a_filter_with_a_safe_fallback(): void {
		$backup = array( 'post_type' => Themes::TEMPLATE_PART );

		Filters\expectApplied( 'block_theme_ops_undo_blocked_message' )->once()->with( \Mockery::type( 'string' ), Operations::CUSTOMIZED, $backup )->andReturn( 'Ask Maya first.' );
		$this->assertSame( 'Ask Maya first.', Operations::blocked_message( Operations::CUSTOMIZED, $backup ) );

		Filters\expectApplied( 'block_theme_ops_undo_blocked_message' )->once()->andReturn( array() );
		$this->assertSame( 'Someone changed the global styles again since the reset. Reset them first, then undo.', Operations::blocked_message( Operations::CUSTOMIZED, array( 'post_type' => Themes::GLOBAL_STYLES ) ) );
	}

	public function test_global_styles_that_are_back_already_are_not_restored_twice(): void {
		$styles = '{"styles":{"color":{"background":"#f4ecdf"}},"isGlobalStylesUserThemeJSON":true,"version":3}';
		$this->add_post( 9, Themes::GLOBAL_STYLES, 'wp-global-styles-corner-bakery', $styles );
		$operations = new Operations( new Drift( new Themes() ), new Backups(), new Snapshots( new Themes() ), new Alerts() );
		$backup     = array(
			'post_type'   => Themes::GLOBAL_STYLES,
			'original_id' => 9,
			'content'     => $styles,
		);

		$this->assertSame( Operations::RESTORED, $operations->undo_blocker( $backup ) );
		$this->posts[9]->post_content = '{"styles":{"color":{"background":"#000000"}},"isGlobalStylesUserThemeJSON":true,"version":3}';
		$this->assertSame( Operations::CUSTOMIZED, $operations->undo_blocker( $backup ) );
		$this->posts[9]->post_content = '{"isGlobalStylesUserThemeJSON":true,"version":3}';
		$this->assertSame( '', $operations->undo_blocker( $backup ), 'an empty layer is what a reset leaves' );
	}

	public function test_undo_change_sends_an_import_backup_to_the_importer_and_a_reset_to_undo(): void {
		list( $operations, $item ) = $this->setup_header();
		$operations->reset( $item );

		$this->meta[100][ Backups::DATA_META ]['kind'] = 'import';
		$this->assertSame( 'block_theme_ops_is_import', $operations->undo( 100 )->get_error_code(), 'A reset undo does not take an import.' );
		$this->assertSame( 'block_theme_ops_no_importer', $operations->undo_change( 100 )->get_error_code() );
		$this->assertSame( 'block_theme_ops_no_backup', $operations->undo_change( 999 )->get_error_code() );

		unset( $this->meta[100][ Backups::DATA_META ]['kind'] );
		\WP_Query::$queue[] = array( 'posts' => array() );
		$result              = $operations->undo_change( 100 );
		$this->assertSame( array( 'reset', 101 ), array( $result['kind'], $result['post_id'] ) );
	}

	public function test_identical_items_are_only_reset_when_the_check_allows_it(): void {
		list( $operations ) = $this->setup_header();
		$identical          = $this->add_post( 8, Themes::TEMPLATE, 'page', $this->file( 'templates/page.html' ) );
		\WP_Query::$queue[] = array( 'posts' => array( $identical ) );

		$this->assertSame( array(), $operations->reset_identical( fn( array $item ): bool => false )['reset'] );
		$this->assertSame( array(), $this->deleted );
	}
}
