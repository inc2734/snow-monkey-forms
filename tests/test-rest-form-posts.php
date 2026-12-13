<?php

class RestFormPostsTest extends WP_UnitTestCase {

	/**
	 * @test
	 */
	public function should_require_edit_permissions_to_read_form_posts() {
		wp_set_current_user( 0 );

		$form_id = self::factory()->post->create(
			array(
				'post_type'   => 'snow-monkey-forms',
				'post_status' => 'publish',
			)
		);

		$collection = new WP_REST_Request( 'GET', '/wp/v2/snow-monkey-forms' );
		$item       = new WP_REST_Request( 'GET', '/wp/v2/snow-monkey-forms/' . $form_id );
		foreach ( array( $collection, $item ) as $request ) {
			$this->assertSame( 401, rest_do_request( $request )->get_status() );
			$request->set_param( 'context', 'edit' );
			$this->assertSame( 401, rest_do_request( $request )->get_status() );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, rest_do_request( $collection )->get_status() );
		$this->assertSame( 403, rest_do_request( $item )->get_status() );
	}

	/**
	 * @test
	 */
	public function should_allow_editors_to_list_forms_and_update_their_settings() {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => 'snow-monkey-forms',
				'post_status' => 'publish',
				'post_title'  => 'Contact form',
				'meta_input'  => array( 'administrator_email_to' => 'team@example.com' ),
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$collection = new WP_REST_Request( 'GET', '/wp/v2/snow-monkey-forms' );
		$this->assertSame( 403, rest_do_request( $collection )->get_status() );
		$collection->set_param( 'context', 'edit' );
		$collection->set_param( 'include', array( $form_id ) );
		$response = rest_do_request( $collection );
		$this->assertSame( 200, $response->get_status() );
		$forms = $response->get_data();
		$this->assertCount( 1, $forms );
		$this->assertSame( $form_id, $forms[0]['id'] );
		$this->assertSame( 'Contact form', $forms[0]['title']['rendered'] );

		$route   = '/wp/v2/snow-monkey-forms/' . $form_id;
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_param( 'context', 'edit' );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$meta = $response->get_data()['meta'];
		$this->assertSame( 'team@example.com', $meta['administrator_email_to'] );
		$this->assertArrayNotHasKey( 'recaptcha_site_key', $meta );
		$this->assertArrayNotHasKey( 'recaptcha_secret_key', $meta );

		$update = new WP_REST_Request( 'POST', $route );
		$update->set_param( 'meta', array( 'administrator_email_to' => 'updated@example.com' ) );
		$response = rest_do_request( $update );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'updated@example.com', get_post_meta( $form_id, 'administrator_email_to', true ) );
	}

	/**
	 * @test
	 */
	public function should_only_return_forms_the_current_user_can_edit() {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$own_form  = self::factory()->post->create(
			array(
				'post_type'   => 'snow-monkey-forms',
				'post_status' => 'publish',
				'post_author' => $author_id,
			)
		);
		$other_form = self::factory()->post->create(
			array(
				'post_type'   => 'snow-monkey-forms',
				'post_status' => 'publish',
				'post_author' => $editor_id,
			)
		);
		wp_set_current_user( $author_id );

		$collection = new WP_REST_Request( 'GET', '/wp/v2/snow-monkey-forms' );
		$collection->set_param( 'context', 'edit' );
		$collection->set_param( 'include', array( $own_form, $other_form ) );
		$response = rest_do_request( $collection );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $own_form ), wp_list_pluck( $response->get_data(), 'id' ) );

		$item = new WP_REST_Request( 'GET', '/wp/v2/snow-monkey-forms/' . $other_form );
		$item->set_param( 'context', 'edit' );
		$this->assertSame( 403, rest_do_request( $item )->get_status() );
	}
}
