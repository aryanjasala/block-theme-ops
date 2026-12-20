<?php
/**
 * Tests for change requests: edits a lock refused.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps\Tests\Unit;

use AryanX\Axle\BlockThemeOps\Requests;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * A REST request that carries parameters.
 */
class RequestsRequest extends \WP_REST_Request {
	public $params = array();

	public function __construct( array $params ) {
		$this->params = $params;
	}

	public function get_param( $key ) {
		return $this->params[ $key ] ?? null;
	}
}

final class RequestsTest extends PluginTestCase {

	private int $counter = 0;

	protected function setUp(): void {
		parent::setUp();

		$this->counter = 0;
		Functions\when( 'wp_generate_password' )->alias(
			function () {
				return 'req' . ( ++$this->counter ) . 'abcdefgh';
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
	}

	public function test_a_refused_save_is_kept_with_who_and_what(): void {
		Actions\expectDone( 'block_theme_ops_request_saved' )->once();

		$requests = new Requests();
		$requests->capture( 'parts/header', new RequestsRequest( array( 'content' => '<!-- wp:paragraph --><p>New</p><!-- /wp:paragraph -->' ) ) );

		$all = $requests->all();
		$this->assertCount( 1, $all );
		$this->assertSame( 'parts/header', $all[0]['key'] );
		$this->assertSame( 5, $all[0]['user'] );
		$this->assertSame( '<!-- wp:paragraph --><p>New</p><!-- /wp:paragraph -->', $all[0]['content'] );
	}

	public function test_the_refusal_says_the_edit_was_kept(): void {
		$requests = new Requests();
		$this->assertSame( 'Locked.', $requests->add_to_message( 'Locked.', 'parts/header' ) );

		$requests->capture( 'parts/header', new RequestsRequest( array( 'content' => '<p>x</p>' ) ) );

		$this->assertStringContainsString( 'change request', $requests->add_to_message( 'Locked.', 'parts/header' ) );
		$this->assertSame( 'Locked.', $requests->add_to_message( 'Locked.', 'parts/footer' ), 'Another item.' );
	}

	public function test_content_may_arrive_as_a_raw_object(): void {
		$requests = new Requests();
		$requests->capture( 'templates/page', new RequestsRequest( array( 'content' => array( 'raw' => '<p>x</p>' ) ) ) );

		$this->assertSame( '<p>x</p>', $requests->all()[0]['content'] );
	}

	public function test_only_templates_and_parts_with_content_are_kept(): void {
		$requests = new Requests();
		$requests->capture( 'styles', new RequestsRequest( array( 'content' => 'x' ) ) );
		$requests->capture( 'parts/../x', new RequestsRequest( array( 'content' => 'x' ) ) );
		$requests->capture( 'parts/header', new RequestsRequest( array( 'title' => 'only a title' ) ) );
		$requests->capture( 'parts/header', new RequestsRequest( array( 'content' => '   ' ) ) );
		$requests->capture( 'parts/header', new RequestsRequest( array( 'content' => str_repeat( 'a', Requests::max_size() + 1 ) ) ) );
		$requests->capture( 'parts/header', null );

		$this->assertSame( array(), $requests->all() );
	}

	public function test_a_visitor_who_could_not_have_saved_the_edit_leaves_no_request(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$requests = new Requests();
		$requests->capture( 'parts/header', new RequestsRequest( array( 'content' => '<p>x</p>' ) ) );

		$this->assertSame( array(), $requests->all() );
	}

	public function test_the_filter_can_stop_a_capture(): void {
		Filters\expectApplied( 'block_theme_ops_capture_request' )->once()->andReturn( false );

		$requests = new Requests();
		$requests->capture( 'parts/header', new RequestsRequest( array( 'content' => '<p>x</p>' ) ) );

		$this->assertSame( array(), $requests->all() );
	}

	public function test_a_newer_request_of_the_same_person_for_the_same_item_replaces_the_old_one(): void {
		$requests = new Requests();
		$requests->add( 'parts/header', 'one', 5 );
		$requests->add( 'parts/header', 'two', 6 );
		$requests->add( 'parts/header', 'three', 5 );

		$this->assertSame( array( 'two', 'three' ), array_column( $requests->all(), 'content' ) );
	}

	public function test_the_oldest_requests_go_when_the_limit_is_reached(): void {
		Filters\expectApplied( 'block_theme_ops_request_limit' )->andReturn( 2 );

		$requests = new Requests();
		$requests->add( 'parts/a', 'a', 1 );
		$requests->add( 'parts/b', 'b', 1 );
		$requests->add( 'parts/c', 'c', 1 );

		$this->assertSame( array( 'b', 'c' ), array_column( $requests->all(), 'content' ) );
	}

	public function test_dismiss_removes_one_request_and_says_so(): void {
		Actions\expectDone( 'block_theme_ops_request_dismissed' )->once();

		$requests = new Requests();
		$first    = $requests->add( 'parts/a', 'a', 1 );
		$requests->add( 'parts/b', 'b', 1 );

		$this->assertTrue( $requests->dismiss( $first['id'] ) );
		$this->assertFalse( $requests->dismiss( $first['id'] ) );
		$this->assertSame( array( 'b' ), array_column( $requests->all(), 'content' ) );
	}

	public function test_forget_user_blanks_the_id_but_keeps_the_request(): void {
		$requests = new Requests();
		$requests->add( 'parts/a', 'a', 7 );
		$requests->add( 'parts/b', 'b', 8 );

		$this->assertTrue( $requests->forget_user( 7 ) );
		$this->assertFalse( $requests->forget_user( 7 ) );
		$this->assertSame( array( 0, 8 ), array_column( $requests->all(), 'user' ) );
		$this->assertCount( 1, $requests->for_user( 8 ) );
	}

	public function test_a_request_becomes_an_item_the_exporter_can_write(): void {
		$requests = new Requests();
		$request  = $requests->add( 'parts/header', '<p>x</p>', 5 );
		$item     = $requests->export_item( $request );

		$this->assertSame( 'wp_template_part', $item['type'] );
		$this->assertSame( 'header', $item['slug'] );
		$this->assertSame( '<p>x</p>', $item['content'] );
		$this->assertSame( 0, $item['id'] );
	}

	public function test_bad_stored_data_is_ignored(): void {
		$this->options[ Requests::OPTION ] = array( 'junk', array( 'id' => 'a', 'key' => 'styles', 'content' => 'x' ), array( 'id' => 'b', 'key' => 'parts/ok', 'content' => 'y' ) ); // phpcs:ignore

		$this->assertSame( array( 'b' ), array_column( ( new Requests() )->all(), 'id' ) );
	}
}
