<?php
/**
 * @package snow-monkey-forms
 * @author inc2734
 * @license GPL-2.0+
 */

namespace Snow_Monkey\Plugin\Forms\App\Rest;

use WP_REST_Posts_Controller;

class FormPostsController extends WP_REST_Posts_Controller {

	/**
	 * Require the edit context so core checks editing permissions for the collection and its forms.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return bool|\WP_Error Whether the request can access the collection.
	 */
	public function get_items_permissions_check( $request ) {
		if ( 'edit' !== $request['context'] ) {
			return false;
		}

		return parent::get_items_permissions_check( $request );
	}

	/**
	 * Require the edit context so core checks whether the user can edit the form.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return bool|\WP_Error Whether the request can access the form.
	 */
	public function get_item_permissions_check( $request ) {
		if ( 'edit' !== $request['context'] ) {
			return false;
		}

		return parent::get_item_permissions_check( $request );
	}
}
