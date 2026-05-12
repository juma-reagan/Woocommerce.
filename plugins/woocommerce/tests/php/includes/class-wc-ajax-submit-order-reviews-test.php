<?php
/**
 * Tests for WC_AJAX::submit_order_reviews.
 *
 * @package WooCommerce\Tests\WC_AJAX.
 */

declare( strict_types = 1 );

use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * Tests for the submit_order_reviews AJAX handler.
 */
class WC_AJAX_Submit_Order_Reviews_Test extends \WP_Ajax_UnitTestCase {

	/**
	 * Helper to create an order with products and return order + product IDs.
	 *
	 * @param int $product_count Number of products to add.
	 * @return array{ order: WC_Order, product_ids: int[] }
	 */
	private function create_order_with_products( int $product_count = 2 ): array {
		$product_ids = array();
		$order       = wc_create_order(
			array(
				'status' => OrderStatus::COMPLETED,
			)
		);

		$order->set_billing_first_name( 'John' );
		$order->set_billing_last_name( 'Doe' );
		$order->set_billing_email( 'john@example.com' );

		for ( $i = 0; $i < $product_count; $i++ ) {
			$product       = WC_Helper_Product::create_simple_product();
			$product_ids[] = $product->get_id();
			$order->add_product( $product, 1 );
		}

		$order->save();

		return array(
			'order'       => $order,
			'product_ids' => $product_ids,
		);
	}

	/**
	 * Set up the $_POST data for a submit_order_reviews request.
	 *
	 * @param WC_Order $order   The order.
	 * @param array    $reviews The reviews array.
	 * @return void
	 */
	private function setup_post_data( WC_Order $order, array $reviews ): void {
		$_POST['security']  = wp_create_nonce( 'woocommerce-submit-order-reviews' );
		$_POST['order_id']  = $order->get_id();
		$_POST['order_key'] = $order->get_order_key();
		$_POST['reviews']   = $reviews;
	}

	/**
	 * Clean up $_POST after tests.
	 *
	 * @return void
	 */
	private function cleanup_post(): void {
		unset( $_POST['security'], $_POST['order_id'], $_POST['order_key'], $_POST['reviews'] );
	}

	/**
	 * Trigger the AJAX handler and return the decoded response.
	 *
	 * @return array|null
	 */
	private function do_ajax(): ?array {
		$output_buffering_level = ob_get_level();

		try {
			$this->_handleAjax( 'woocommerce_submit_order_reviews' );
		} catch ( Exception $e ) {
			if ( ob_get_level() === $output_buffering_level + 1 ) {
				ob_get_clean();
			}
		}

		$result               = json_decode( $this->_last_response, true );
		$this->_last_response = false;

		return $result;
	}

	/**
	 * @testdox Should return error when order_id is missing.
	 */
	public function test_returns_error_for_missing_order_id(): void {
		$_POST['security']  = wp_create_nonce( 'woocommerce-submit-order-reviews' );
		$_POST['order_id']  = 0;
		$_POST['order_key'] = 'wc_order_test';
		$_POST['reviews']   = array();

		$response = $this->do_ajax();

		$this->assertFalse( $response['success'] ?? true, 'Should return error for missing order_id' );
		$this->cleanup_post();
	}

	/**
	 * @testdox Should return error when order key does not match.
	 */
	public function test_returns_error_for_invalid_order_key(): void {
		$data  = $this->create_order_with_products( 1 );
		$order = $data['order'];

		$_POST['security']  = wp_create_nonce( 'woocommerce-submit-order-reviews' );
		$_POST['order_id']  = $order->get_id();
		$_POST['order_key'] = 'wc_order_INVALID';
		$_POST['reviews']   = array();

		$response = $this->do_ajax();

		$this->assertFalse( $response['success'] ?? true, 'Should return error for invalid order key' );
		$this->cleanup_post();
	}

	/**
	 * @testdox Should return error when reviews array is empty.
	 */
	public function test_returns_error_for_empty_reviews(): void {
		$data  = $this->create_order_with_products( 1 );
		$order = $data['order'];

		$this->setup_post_data( $order, array() );

		$response = $this->do_ajax();

		$this->assertFalse( $response['success'] ?? true, 'Should return error for empty reviews' );
		$this->cleanup_post();
	}

	/**
	 * @testdox Should successfully insert a review and return ok status.
	 */
	public function test_inserts_review_successfully(): void {
		$data       = $this->create_order_with_products( 1 );
		$order      = $data['order'];
		$product_id = $data['product_ids'][0];

		$reviews = array(
			array(
				'product_id' => $product_id,
				'rating'     => 5,
				'comment'    => 'Great product!',
			),
		);

		$this->setup_post_data( $order, $reviews );

		$response = $this->do_ajax();

		$this->assertTrue( $response['success'], 'Should return success' );
		$this->assertCount( 1, $response['data']['results'] );
		$this->assertEquals( 'ok', $response['data']['results'][0]['status'] );
		$this->assertEquals( $product_id, $response['data']['results'][0]['product_id'] );

		$comment = get_comment( $response['data']['results'][0]['review_id'] );
		$this->assertEquals( 'review', $comment->comment_type );
		$this->assertEquals( 'Great product!', $comment->comment_content );
		$this->assertEquals( 'John Doe', $comment->comment_author );
		$this->assertEquals( 'john@example.com', $comment->comment_author_email );

		$this->assertEquals( 5, (int) get_comment_meta( $comment->comment_ID, 'rating', true ) );
		$this->assertEquals( 1, (int) get_comment_meta( $comment->comment_ID, 'verified', true ) );

		$this->cleanup_post();
	}

	/**
	 * @testdox Should skip rows without a rating.
	 */
	public function test_skips_rows_without_rating(): void {
		$data       = $this->create_order_with_products( 1 );
		$order      = $data['order'];
		$product_id = $data['product_ids'][0];

		$reviews = array(
			array(
				'product_id' => $product_id,
				'rating'     => 0,
				'comment'    => '',
			),
		);

		$this->setup_post_data( $order, $reviews );

		$response = $this->do_ajax();

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 'skipped', $response['data']['results'][0]['status'] );
		$this->cleanup_post();
	}

	/**
	 * @testdox Should return error for rating outside 1-5 range.
	 */
	public function test_rejects_invalid_rating_range(): void {
		$data       = $this->create_order_with_products( 1 );
		$order      = $data['order'];
		$product_id = $data['product_ids'][0];

		$reviews = array(
			array(
				'product_id' => $product_id,
				'rating'     => 10,
				'comment'    => '',
			),
		);

		$this->setup_post_data( $order, $reviews );

		$response = $this->do_ajax();

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 'error', $response['data']['results'][0]['status'] );
		$this->cleanup_post();
	}

	/**
	 * @testdox Should return error for product not in the order.
	 */
	public function test_rejects_product_not_in_order(): void {
		$data  = $this->create_order_with_products( 1 );
		$order = $data['order'];

		$other_product = WC_Helper_Product::create_simple_product();

		$reviews = array(
			array(
				'product_id' => $other_product->get_id(),
				'rating'     => 4,
				'comment'    => 'Wrong product',
			),
		);

		$this->setup_post_data( $order, $reviews );

		$response = $this->do_ajax();

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 'error', $response['data']['results'][0]['status'] );
		$this->cleanup_post();
	}

	/**
	 * @testdox Should process multiple rows independently and one failure should not block others.
	 */
	public function test_processes_multiple_rows_independently(): void {
		$data        = $this->create_order_with_products( 2 );
		$order       = $data['order'];
		$product_ids = $data['product_ids'];

		$other_product = WC_Helper_Product::create_simple_product();

		$reviews = array(
			array(
				'product_id' => $product_ids[0],
				'rating'     => 5,
				'comment'    => 'Excellent!',
			),
			array(
				'product_id' => $other_product->get_id(),
				'rating'     => 3,
				'comment'    => 'Wrong product',
			),
			array(
				'product_id' => $product_ids[1],
				'rating'     => 0,
				'comment'    => '',
			),
		);

		$this->setup_post_data( $order, $reviews );

		$response = $this->do_ajax();

		$this->assertTrue( $response['success'] );
		$results = $response['data']['results'];
		$this->assertCount( 3, $results );
		$this->assertEquals( 'ok', $results[0]['status'], 'Valid review should succeed' );
		$this->assertEquals( 'error', $results[1]['status'], 'Product not in order should fail' );
		$this->assertEquals( 'skipped', $results[2]['status'], 'Empty rating should be skipped' );

		$this->cleanup_post();
	}

	/**
	 * @testdox Should return pending_moderation when comment moderation is enabled.
	 */
	public function test_respects_comment_moderation_setting(): void {
		update_option( 'comment_moderation', '1' );

		$data       = $this->create_order_with_products( 1 );
		$order      = $data['order'];
		$product_id = $data['product_ids'][0];

		$reviews = array(
			array(
				'product_id' => $product_id,
				'rating'     => 4,
				'comment'    => 'Nice product',
			),
		);

		$this->setup_post_data( $order, $reviews );

		$response = $this->do_ajax();

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 'pending_moderation', $response['data']['results'][0]['status'] );

		$comment = get_comment( $response['data']['results'][0]['review_id'] );
		$this->assertEquals( '0', $comment->comment_approved );

		update_option( 'comment_moderation', '0' );
		$this->cleanup_post();
	}

	/**
	 * @testdox Should set _wc_review_request_completed_at when all items are reviewed.
	 */
	public function test_marks_review_request_completed(): void {
		$data        = $this->create_order_with_products( 2 );
		$order       = $data['order'];
		$product_ids = $data['product_ids'];

		$reviews = array(
			array(
				'product_id' => $product_ids[0],
				'rating'     => 5,
				'comment'    => 'Great!',
			),
			array(
				'product_id' => $product_ids[1],
				'rating'     => 4,
				'comment'    => 'Good!',
			),
		);

		$this->setup_post_data( $order, $reviews );

		$response = $this->do_ajax();

		$this->assertTrue( $response['success'] );

		$order = wc_get_order( $order->get_id() );
		$completed_at = $order->get_meta( '_wc_review_request_completed_at' );
		$this->assertNotEmpty( $completed_at, 'Completion meta should be set when all items are reviewed' );

		$this->cleanup_post();
	}

	/**
	 * @testdox Should not set completion meta when only some items are reviewed.
	 */
	public function test_does_not_mark_completed_when_partial(): void {
		$data        = $this->create_order_with_products( 2 );
		$order       = $data['order'];
		$product_ids = $data['product_ids'];

		$reviews = array(
			array(
				'product_id' => $product_ids[0],
				'rating'     => 5,
				'comment'    => 'Great!',
			),
			array(
				'product_id' => $product_ids[1],
				'rating'     => 0,
				'comment'    => '',
			),
		);

		$this->setup_post_data( $order, $reviews );

		$response = $this->do_ajax();

		$this->assertTrue( $response['success'] );

		$order = wc_get_order( $order->get_id() );
		$completed_at = $order->get_meta( '_wc_review_request_completed_at' );
		$this->assertEmpty( $completed_at, 'Completion meta should not be set when only partial items are reviewed' );

		$this->cleanup_post();
	}

	/**
	 * @testdox Should fire woocommerce_review_order_submitted action.
	 */
	public function test_fires_review_order_submitted_action(): void {
		$data       = $this->create_order_with_products( 1 );
		$order      = $data['order'];
		$product_id = $data['product_ids'][0];

		$reviews = array(
			array(
				'product_id' => $product_id,
				'rating'     => 5,
				'comment'    => 'Great!',
			),
		);

		$this->setup_post_data( $order, $reviews );

		$captured_args = array();
		$callback      = function ( $fired_order, $fired_results ) use ( &$captured_args ) {
			$captured_args = array(
				'order'   => $fired_order,
				'results' => $fired_results,
			);
		};

		add_action( 'woocommerce_review_order_submitted', $callback, 10, 2 );

		$this->do_ajax();

		$this->assertNotEmpty( $captured_args, 'woocommerce_review_order_submitted should fire' );
		$this->assertInstanceOf( WC_Order::class, $captured_args['order'] );
		$this->assertIsArray( $captured_args['results'] );
		$this->assertCount( 1, $captured_args['results'] );

		remove_action( 'woocommerce_review_order_submitted', $callback );
		$this->cleanup_post();
	}
}
