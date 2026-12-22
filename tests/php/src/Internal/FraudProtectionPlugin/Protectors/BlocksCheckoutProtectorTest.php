<?php
/**
 * BlocksCheckoutProtectorTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\FraudProtectionPlugin\Protectors;

use Automattic\WooCommerce\Blocks\BlockTypes\AbstractBlock;
use Automattic\WooCommerce\Blocks\BlockTypes\Checkout;
use Automattic\WooCommerce\FraudProtection\BlackboxScriptHandler;
use Automattic\WooCommerce\FraudProtection\Schemas\FraudDecision;
use Automattic\WooCommerce\FraudProtection\BlockedSessionMessage;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Protectors\BlocksCheckoutProtector;
use Automattic\WooCommerce\FraudProtection\SessionVerifier;
use Automattic\WooCommerce\FraudProtection\SessionIdNormalizer;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\ApiClient;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\DecisionHandler;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\PaymentDataResolver;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Protectors\DuplicateCheckoutSubmissions;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Schemas\VerifyResult;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionDataCollector;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionIdError;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\FraudProtection\Tests\FraudProtectionUnitTestCase;

/**
 * Tests for the BlocksCheckoutProtector class.
 *
 * @covers \Automattic\WooCommerce\Internal\FraudProtectionPlugin\Protectors\BlocksCheckoutProtector
 */
class BlocksCheckoutProtectorTest extends FraudProtectionUnitTestCase {

	/**
	 * The System Under Test.
	 *
	 * @var BlocksCheckoutProtector
	 */
	private BlocksCheckoutProtector $sut;

	/**
	 * Mock session verifier.
	 *
	 * @var SessionVerifier&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $session_verifier;

	/**
	 * Mock blocked session notice.
	 *
	 * @var BlockedSessionMessage&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $blocked_session_message;

	/**
	 * Mock Blackbox script handler.
	 *
	 * @var BlackboxScriptHandler&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $blackbox_script_handler;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->session_verifier        = $this->createMock( SessionVerifier::class );
		$this->blocked_session_message = $this->createMock( BlockedSessionMessage::class );
		$this->blackbox_script_handler = $this->createMock( BlackboxScriptHandler::class );

		$this->blocked_session_message
			->method( 'get_plaintext' )
			->willReturn( 'We are unable to process this request online. Please contact support (test@example.com) to complete your purchase.' );

		$this->sut = new BlocksCheckoutProtector();
		$this->sut->init(
			$this->session_verifier,
			$this->blocked_session_message,
			$this->blackbox_script_handler,
			wc_get_container()->get( DuplicateCheckoutSubmissions::class )
		);
	}

	/**
	 * Tear down after each test.
	 */
	public function tearDown(): void {
		remove_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_before', array( $this->sut, 'enqueue_blocks_checkout_script' ) );
		remove_action( 'woocommerce_blocks_checkout_enqueue_data', array( $this->sut, 'enqueue_blocks_checkout_script' ) );
		$this->reset_fraud_protection_scripts();

		global $wp;
		unset( $wp->query_vars['order-pay'] );
		unset( $wp->query_vars['order-received'] );
		set_current_screen( 'front' );

		parent::tearDown();
	}

	/*
	|--------------------------------------------------------------------------
	| enqueue_blocks_checkout_script() Tests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox register() uses the frontend pre-assets hook, never the editor-facing checkout-data hook.
	 */
	public function test_register_uses_frontend_checkout_block_hook(): void {
		$this->sut->register();

		$this->assertSame(
			10,
			has_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_before', array( $this->sut, 'enqueue_blocks_checkout_script' ) )
		);
		$this->assertFalse(
			has_action( 'woocommerce_blocks_checkout_enqueue_data', array( $this->sut, 'enqueue_blocks_checkout_script' ) )
		);
	}

	/**
	 * @testdox enqueue_blocks_checkout_script() enqueues its script when the shared scripts are available.
	 */
	public function test_enqueue_blocks_checkout_script_when_shared_scripts_are_available(): void {
		$this->blackbox_script_handler->expects( $this->once() )->method( 'request_scripts' )->willReturn( true );

		$this->sut->enqueue_blocks_checkout_script();

		$this->assertTrue( wp_script_is( 'wc-fraud-protection-blocks-checkout', 'enqueued' ) );
		$script = wp_scripts()->query( 'wc-fraud-protection-blocks-checkout', 'registered' );
		$this->assertNotFalse( $script );
		$this->assertSame(
			plugins_url( 'assets/js/blocks-checkout.js', WC_FRAUD_PROTECTION_PLUGIN_FILE ),
			$script->src
		);
	}

	/**
	 * @testdox enqueue_blocks_checkout_script() does not enqueue when the shared scripts are unavailable.
	 */
	public function test_enqueue_blocks_checkout_script_skips_when_shared_scripts_are_unavailable(): void {
		$this->blackbox_script_handler->expects( $this->once() )->method( 'request_scripts' )->willReturn( false );

		$this->sut->enqueue_blocks_checkout_script();

		$this->assertFalse( wp_script_is( 'wc-fraud-protection-blocks-checkout', 'enqueued' ) );
	}

	/**
	 * @testdox Real Site Editor bootstrap does not request or enqueue the Blocks protector.
	 */
	public function test_site_editor_lifecycle_does_not_enqueue_or_resolve_blocks_protector(): void {
		$checkout               = $this->get_checkout_block_type();
		$previous_enqueue_state = $this->set_checkout_enqueue_state( $checkout, false );
		$this->blackbox_script_handler->expects( $this->never() )->method( 'request_scripts' );
		$this->sut->register();
		set_current_screen( 'site-editor' );

		$checkout_data_runs = 0;
		$count_data_action  = function () use ( &$checkout_data_runs ): void {
			++$checkout_data_runs;
		};

		add_action( 'woocommerce_blocks_checkout_enqueue_data', $count_data_action, PHP_INT_MAX );

		try {
			do_action( 'enqueue_block_editor_assets' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Exercising Woo's real editor lifecycle.

			$this->assertGreaterThan( 0, $checkout_data_runs, 'Woo Checkout::enqueue_editor_assets() must reach Checkout::enqueue_data().' );
			$this->assertFalse( wp_script_is( 'wc-fraud-protection-blocks-checkout', 'enqueued' ) );
		} finally {
			remove_action( 'woocommerce_blocks_checkout_enqueue_data', $count_data_action, PHP_INT_MAX );
			$this->set_checkout_enqueue_state( $checkout, $previous_enqueue_state );
		}
	}

	/**
	 * @testdox Real frontend Checkout lifecycle registers every dependency before queuing the Blocks protector.
	 */
	public function test_frontend_checkout_lifecycle_registers_dependencies_before_protector(): void {
		$checkout               = $this->get_checkout_block_type();
		$previous_enqueue_state = $this->set_checkout_enqueue_state( $checkout, false );
		$this->mock_jetpack_blog_id( 12345 );
		$this->sut->init(
			$this->session_verifier,
			$this->blocked_session_message,
			$this->make_blackbox_script_handler(),
			wc_get_container()->get( DuplicateCheckoutSubmissions::class )
		);
		$this->sut->register();

		$dependencies_ready = false;
		$probe_dependencies = function () use ( &$dependencies_ready ): void {
			$dependencies_ready = wp_script_is( 'wp-data', 'registered' )
				&& wp_script_is( 'wc-blocks-checkout-events', 'registered' );
		};

		add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_before', $probe_dependencies, 9, 0 );

		try {
			$checkout->render_callback(
				array(),
				'<div class="wp-block-woocommerce-checkout"></div>',
				null
			);
			$resolved = wp_scripts()->all_deps( array( 'wc-fraud-protection-blocks-checkout' ) );

			$this->assertTrue( $dependencies_ready, 'Woo must register wp-data and wc-blocks-checkout-events before the pre-assets hook.' );
			$this->assertTrue( wp_script_is( 'wc-fraud-protection-blackbox-init', 'enqueued' ) );
			$this->assertTrue( wp_script_is( 'wc-fraud-protection-blocks-checkout', 'enqueued' ) );
			$this->assertTrue( $resolved, 'WordPress should resolve every Blocks protector dependency.' );
		} finally {
			remove_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_before', $probe_dependencies, 9 );
			$this->set_checkout_enqueue_state( $checkout, $previous_enqueue_state );
		}
	}

	/**
	 * @testdox Real order-received block fallback does not request or enqueue the Blocks protector.
	 */
	public function test_order_received_checkout_block_lifecycle_does_not_enqueue_blocks_protector(): void {
		global $wp;

		$checkout               = $this->get_checkout_block_type();
		$previous_enqueue_state = $this->set_checkout_enqueue_state( $checkout, false );
		$this->blackbox_script_handler->expects( $this->never() )->method( 'request_scripts' );
		$this->sut->register();
		$wp->query_vars['order-received'] = '123';

		try {
			$checkout->render_callback(
				array(),
				'<div class="wp-block-woocommerce-checkout"></div>',
				null
			);
			$this->assertFalse( wp_script_is( 'wc-fraud-protection-blocks-checkout', 'enqueued' ) );
		} finally {
			$this->set_checkout_enqueue_state( $checkout, $previous_enqueue_state );
		}
	}

	/**
	 * @testdox Blocks protector stays absent on both Checkout endpoint fallbacks.
	 *
	 * @dataProvider checkout_endpoint_provider
	 *
	 * @param string $endpoint Endpoint query variable.
	 */
	public function test_blocks_protector_does_not_enqueue_on_checkout_endpoint( string $endpoint ): void {
		global $wp;

		$this->blackbox_script_handler->expects( $this->never() )->method( 'request_scripts' );
		$wp->query_vars[ $endpoint ] = '123';

		$this->sut->enqueue_blocks_checkout_script();

		$this->assertFalse( wp_script_is( 'wc-fraud-protection-blocks-checkout', 'enqueued' ) );
	}

	/**
	 * Checkout endpoint cases.
	 *
	 * @return array<string, array{string}>
	 */
	public function checkout_endpoint_provider(): array {
		return array(
			'order pay'      => array( 'order-pay' ),
			'order received' => array( 'order-received' ),
		);
	}

	/*
	|--------------------------------------------------------------------------
	| verify_and_block() Tests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox verify_and_block() passes session_id and request_data to SessionVerifier, allows on ALLOW.
	 */
	public function test_verify_allows_on_allow_decision(): void {
		$request_data = $this->create_mock_request(
			'test-session-123',
			array(
				'billing_address' => array( 'first_name' => 'Bob' ),
				'payment_method'  => 'stripe',
			)
		)->get_params();
		$this->set_request_data( $request_data );

		$order = $this->create_mock_order( 123 );

		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with( 'test-session-123', 'blocks_checkout', 123, $request_data )
			->willReturn( FraudDecision::Allow );

		// Should not throw.
		$this->sut->verify_and_block( $order );
	}

	/**
	 * @testdox verify_and_block() throws RouteException when SessionVerifier returns BLOCK decision.
	 */
	public function test_verify_throws_on_block_decision(): void {
		$request_data = $this->create_mock_request(
			'test-session-456',
			array(
				'billing_address' => array( 'first_name' => 'Jane' ),
				'payment_method'  => 'woocommerce_payments',
			)
		)->get_params();
		$this->set_request_data( $request_data );

		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with( 'test-session-456', 'blocks_checkout', 456, $request_data )
			->willReturn( FraudDecision::Block );

		$order = $this->create_mock_order( 456 );

		$this->expectException( RouteException::class );
		$this->expectExceptionMessage( 'We are unable to process this request online. Please contact support (test@example.com) to complete your purchase.' );

		$this->sut->verify_and_block( $order );
	}

	/**
	 * @testdox verify_and_block() calls verify with empty session_id when no request data was extracted.
	 */
	public function test_verify_with_empty_session_id(): void {
		$order = $this->create_mock_order( 101 );

		// No extract_request_data called, so session_id is an empty string.
		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with( '', 'blocks_checkout', 101, array() )
			->willReturn( FraudDecision::Allow );

		// Should not throw.
		$this->sut->verify_and_block( $order );
	}

	/**
	 * @testdox verify_and_block() passes the submitted extension value to SessionVerifier
	 *
	 * @dataProvider submitted_session_value_provider
	 *
	 * @param mixed $value Submitted value.
	 */
	public function test_verify_passes_submitted_value_to_session_verifier( $value ): void {
		$request_data = array(
			'extensions' => array(
				'woocommerce/fraud-protection' => array(
					'blackbox_session_id' => $value,
				),
			),
		);
		$this->set_request_data( $request_data );

		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with( $value, 'blocks_checkout', 201, $this->anything() )
			->willReturn( FraudDecision::Allow );

		$this->sut->verify_and_block( $this->create_mock_order( 201 ) );
	}

	/**
	 * Submitted extension values.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function submitted_session_value_provider(): array {
		return array(
			'array' => array( array( 'private' ) ),
		);
	}

	/**
	 * @testdox verify_and_block() passes an empty session ID to SessionVerifier when the submitted one is null
	 */
	public function test_verify_passes_empty_session_id_for_null(): void {
		$this->set_request_data(
			array(
				'extensions' => array(
					'woocommerce/fraud-protection' => array(
						'blackbox_session_id' => null,
					),
				),
			)
		);

		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with( '', 'blocks_checkout', 202, $this->anything() )
			->willReturn( FraudDecision::Allow );

		$this->sut->verify_and_block( $this->create_mock_order( 202 ) );
	}

	/*
	|--------------------------------------------------------------------------
	| extract_request_data() Tests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox A Store API Pay for order request verifies with the session ID from its extension data.
	 */
	public function test_store_api_pay_for_order_request_verifies_with_extension_session_id(): void {
		$order = \WC_Helper_Order::create_order( 0 );
		$order->set_status( 'pending' );
		$order->save();

		$verified = array();
		$this->session_verifier
			->method( 'verify_session' )
			->willReturnCallback(
				function ( $session_id, string $source, int $order_id ) use ( &$verified ): FraudDecision {
					$verified[] = array( $session_id, $source, $order_id );
					return FraudDecision::Block;
				}
			);

		$response = $this->dispatch_pay_for_order_request( $order, 'session-pay-for-order' );

		$this->assertSame(
			array( array( 'session-pay-for-order', 'blocks_checkout', $order->get_id() ) ),
			$verified,
			'The order-pay route should verify once with the submitted session ID: ' . wp_json_encode( $response->get_data() )
		);
		$this->assertSame( 403, $response->get_status(), 'A Block decision should stop the payment' );
	}

	/**
	 * @testdox A Store API checkout is verified only when its order needs payment.
	 * @dataProvider store_api_checkout_payment_provider
	 *
	 * @param string $price                  Price of the virtual product in the cart.
	 * @param string $extension_payment      How an extension makes a free cart need payment: 'none', 'always', or 'later_callback' (the order needs payment only after a later callback on the hook, as with WooCommerce Subscriptions' free trials).
	 * @param int    $expected_verifications How many times the session should be verified.
	 * @param int    $expected_status        Expected response status, with a Block decision.
	 */
	public function test_store_api_checkout_verifies_only_orders_that_need_payment( string $price, string $extension_payment, int $expected_verifications, int $expected_status ): void {
		global $wp_rest_server;

		$product = \WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => $price,
				'price'         => $price,
				'virtual'       => true,
			)
		);
		wc_empty_cart();
		WC()->cart->add_to_cart( $product->get_id() );

		$verifications = 0;
		$this->session_verifier
			->method( 'verify_session' )
			->willReturnCallback(
				function () use ( &$verifications ): FraudDecision {
					++$verifications;
					return FraudDecision::Block;
				}
			);

		$bacs_settings = get_option( 'woocommerce_bacs_settings', null );
		update_option( 'woocommerce_bacs_settings', array( 'enabled' => 'yes' ) );
		WC()->payment_gateways()->init();

		// WooCommerce Subscriptions answers the cart from its recurring carts, but the order only
		// once it has created the subscriptions, at priority 100 on the hook where the protector verifies.
		$subscriptions_created = false;
		$create_subscriptions  = function () use ( &$subscriptions_created ): void {
			$subscriptions_created = true;
		};
		$order_needs_payment   = function ( $needs_payment ) use ( $extension_payment, &$subscriptions_created ) {
			return 'always' === $extension_payment || $subscriptions_created ? true : $needs_payment;
		};
		if ( 'none' !== $extension_payment ) {
			add_filter( 'woocommerce_cart_needs_payment', '__return_true' );
			add_filter( 'woocommerce_order_needs_payment', $order_needs_payment );
			add_action( 'woocommerce_store_api_checkout_order_processed', $create_subscriptions, 100 );
		}

		$this->sut->register();
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		// Build the routes again so they use the registered extension schema.
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$body = array(
			'billing_address' => array(
				'first_name' => 'Test',
				'last_name'  => 'Shopper',
				'address_1'  => '1 Main St',
				'city'       => 'New York',
				'state'      => 'NY',
				'postcode'   => '10012',
				'country'    => 'US',
				'phone'      => '5555550100',
				'email'      => 'shopper@example.com',
			),
			'extensions'      => array(
				'woocommerce/fraud-protection' => array( 'blackbox_session_id' => 'session-checkout' ),
			),
		);
		if ( '0' !== $price || 'none' !== $extension_payment ) {
			$body['payment_method'] = 'bacs';
		}

		try {
			$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );

			$response = rest_get_server()->dispatch( $request );
		} finally {
			remove_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
			remove_filter( 'woocommerce_cart_needs_payment', '__return_true' );
			remove_filter( 'woocommerce_order_needs_payment', $order_needs_payment );
			remove_action( 'woocommerce_store_api_checkout_order_processed', $create_subscriptions, 100 );
			if ( null === $bacs_settings ) {
				delete_option( 'woocommerce_bacs_settings' );
			} else {
				update_option( 'woocommerce_bacs_settings', $bacs_settings );
			}
			WC()->payment_gateways()->init();
			remove_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this->sut, 'extract_request_data' ), 10 );
			remove_action( 'woocommerce_store_api_checkout_order_processed', array( $this->sut, 'verify_and_block' ) );
			$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			wc_empty_cart();
			$product->delete( true );
		}

		$this->assertSame( $expected_verifications, $verifications, 'Unexpected number of verifications: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( $expected_status, $response->get_status(), 'Unexpected response: ' . wp_json_encode( $response->get_data() ) );
	}

	/**
	 * @testdox A Store API checkout that needs no payment removes an earlier attempt's session ID from the draft order it reuses.
	 */
	public function test_free_store_api_checkout_clears_session_id_of_reused_draft_order(): void {
		global $wp_rest_server;

		$api_client = $this->createMock( ApiClient::class );
		$api_client->expects( $this->never() )->method( 'verify' );
		$session_verifier = new SessionVerifier();
		$session_verifier->init(
			$this->createMock( SessionDataCollector::class ),
			$api_client,
			$this->createMock( DecisionHandler::class ),
			$this->createMock( PaymentDataResolver::class ),
			new SessionIdNormalizer()
		);
		$this->sut->init( $session_verifier, $this->blocked_session_message, $this->blackbox_script_handler, wc_get_container()->get( DuplicateCheckoutSubmissions::class ) );

		$product = \WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => '0',
				'price'         => '0',
				'virtual'       => true,
			)
		);
		wc_empty_cart();
		WC()->cart->add_to_cart( $product->get_id() );

		// WooCommerce reuses the session's checkout draft whatever the cart holds now, such as
		// the draft of a blocked paid attempt that was verified before a 100% coupon was applied.
		$draft_order = \WC_Helper_Order::create_order( 0 );
		$draft_order->set_status( 'checkout-draft' );
		$draft_order->update_meta_data( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, 'earlier-session' );
		$draft_order->save();
		WC()->session->set( 'store_api_draft_order', $draft_order->get_id() );

		$this->sut->register();
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		// Build the routes again so they use the registered extension schema.
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		try {
			$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body(
				(string) wp_json_encode(
					array(
						'billing_address' => array(
							'first_name' => 'Test',
							'last_name'  => 'Shopper',
							'address_1'  => '1 Main St',
							'city'       => 'New York',
							'state'      => 'NY',
							'postcode'   => '10012',
							'country'    => 'US',
							'phone'      => '5555550100',
							'email'      => 'shopper@example.com',
						),
						'extensions'      => array(
							'woocommerce/fraud-protection' => array( 'blackbox_session_id' => 'session-checkout' ),
						),
					)
				)
			);

			$response = rest_get_server()->dispatch( $request );
		} finally {
			remove_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
			remove_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this->sut, 'extract_request_data' ), 10 );
			remove_action( 'woocommerce_store_api_checkout_order_processed', array( $this->sut, 'verify_and_block' ) );
			$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			WC()->session->set( 'store_api_draft_order', null );
			wc_empty_cart();
			$product->delete( true );
		}

		$this->assertSame( 200, $response->get_status(), 'Unexpected response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( $draft_order->get_id(), $response->get_data()['order_id'] ?? null, 'The checkout should reuse the draft order' );
		$order = wc_get_order( $draft_order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $order );
		$this->assertSame( '', $order->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ), 'The free order should not keep the earlier session ID' );
	}

	/**
	 * Store API checkout carts, by whether their order needs payment.
	 *
	 * @return array<string, array{string, string, int, int}>
	 */
	public function store_api_checkout_payment_provider(): array {
		return array(
			'free cart'                    => array( '0', 'none', 0, 200 ),
			'paid cart'                    => array( '10', 'none', 1, 403 ),
			'free cart that needs payment' => array( '0', 'always', 1, 403 ),
			'free trial whose order needs payment only later on' => array( '0', 'later_callback', 1, 403 ),
		);
	}

	/**
	 * @testdox extract_request_data() correctly extracts blackbox_session_id from request extensions.
	 */
	public function test_extract_request_data_extracts_session_id(): void {
		$request = $this->create_mock_request( 'test-session-303' );
		$order   = $this->create_mock_order( 303 );

		$this->sut->extract_request_data( $order, $request );

		$request_data = $this->get_request_data();
		$session_id   = $request_data['extensions']['woocommerce/fraud-protection']['blackbox_session_id'] ?? '';

		$this->assertSame( 'test-session-303', $session_id );
	}

	/**
	 * @testdox extract_request_data() handles missing extensions gracefully.
	 */
	public function test_extract_handles_missing_extensions(): void {
		$request = $this->create_mock_request( null );
		$order   = $this->create_mock_order( 404 );

		$this->sut->extract_request_data( $order, $request );

		$request_data = $this->get_request_data();

		// Extensions should be null when not provided in the request.
		$this->assertNull( $request_data['extensions'] );
	}

	/**
	 * @testdox extract_request_data() populates all fields including extensions.
	 */
	public function test_extract_request_data_populates_all_fields(): void {
		$request = $this->create_mock_request(
			'test-session-500',
			array(
				'billing_address'   => array( 'first_name' => 'John' ),
				'shipping_address'  => array( 'first_name' => 'John' ),
				'payment_method'    => 'woocommerce_payments',
				'payment_data'      => array(
					array(
						'key'   => 'wcpay-fingerprint',
						'value' => 'abc123',
					),
				),
				'create_account'    => true,
				'additional_fields' => array( 'custom_field' => 'value' ),
				'extensions'        => array(
					'woocommerce/order-attribution' => array(
						'source_type' => 'typein',
						'referrer'    => '(none)',
						'utm_source'  => '(direct)',
					),
				),
			)
		);
		$order   = $this->create_mock_order( 500 );

		$this->sut->extract_request_data( $order, $request );

		$request_data = $this->get_request_data();

		$this->assertSame( array( 'first_name' => 'John' ), $request_data['billing_address'] );
		$this->assertSame( array( 'first_name' => 'John' ), $request_data['shipping_address'] );
		$this->assertSame( 'woocommerce_payments', $request_data['payment_method'] );
		// payment_data is normalized from [{key, value}, ...] to flat map in extract_request_data.
		$this->assertSame( array( 'wcpay-fingerprint' => 'abc123' ), $request_data['payment_data'] );
		$this->assertTrue( $request_data['create_account'] );
		$this->assertSame( array( 'custom_field' => 'value' ), $request_data['additional_fields'] );
		$this->assertSame( 'typein', $request_data['extensions']['woocommerce/order-attribution']['source_type'] );
	}

	/**
	 * @testdox Store API checkout routes preserve wallet input, other payment data, and extensions.
	 *
	 * @dataProvider store_api_checkout_route_provider
	 *
	 * @param string $route Store API route.
	 */
	public function test_store_api_checkout_routes_preserve_wallet_input_and_existing_data( string $route ): void {
		$request = new \WP_REST_Request( 'POST', $route );
		$request->set_param( 'payment_method', 'woocommerce_payments' );
		$request->set_param(
			'payment_data',
			array(
				array(
					'key'   => 'express_payment_type',
					'value' => 'apple_pay',
				),
				array(
					'key'   => 'gateway_reference',
					'value' => 'preserved-value',
				),
			)
		);
		$request->set_param(
			'extensions',
			array(
				'woocommerce/fraud-protection' => array( 'blackbox_session_id' => 'session-900' ),
				'example/existing-extension'   => array( 'value' => 'preserved-extension' ),
			)
		);

		$this->sut->extract_request_data( $this->create_mock_order( 900 ), $request );

		$request_data = $this->get_request_data();

		$this->assertSame( 'woocommerce_payments', $request_data['payment_method'] );
		$this->assertSame(
			array(
				'express_payment_type' => 'apple_pay',
				'gateway_reference'    => 'preserved-value',
			),
			$request_data['payment_data']
		);
		$this->assertSame( 'session-900', $request_data['extensions']['woocommerce/fraud-protection']['blackbox_session_id'] );
		$this->assertSame( 'preserved-extension', $request_data['extensions']['example/existing-extension']['value'] );
	}

	/**
	 * @testdox The Store API accepts the plugin's extension data with or without a reason for a missing session ID.
	 *
	 * @dataProvider store_api_extension_data_provider
	 *
	 * @param array $fraud_data Extension data in the plugin's namespace.
	 */
	public function test_store_api_accepts_extension_data( array $fraud_data ): void {
		global $wp_rest_server;

		$this->sut->register();
		// Build the routes again so they use the registered extension schema.
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					// Required parameters are checked before the others are validated.
					'billing_address' => array(
						'first_name' => 'Test',
						'last_name'  => 'Shopper',
						'address_1'  => '1 Test St',
						'city'       => 'New York',
						'state'      => 'NY',
						'postcode'   => '10001',
						'country'    => 'US',
						'email'      => 'shopper@example.com',
					),
					'payment_method'  => 'bacs',
					'extensions'      => array( 'woocommerce/fraud-protection' => $fraud_data ),
				)
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertNotContains(
			$data['code'] ?? '',
			array( 'rest_missing_callback_param', 'rest_invalid_param' ),
			'The request should pass parameter validation: ' . wp_json_encode( $data )
		);

		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * Extension data that the browser scripts send.
	 *
	 * @return array<string, array{array}>
	 */
	public function store_api_extension_data_provider(): array {
		return array(
			'session ID only'      => array( array( 'blackbox_session_id' => 'session-1' ) ),
			'reason without an ID' => array(
				array(
					'blackbox_session_id'       => '',
					'blackbox_session_id_error' => 'timeout',
				),
			),
		);
	}

	/**
	 * @testdox extract_request_data() reads the reason for a missing session ID from Store API checkout parameters.
	 *
	 * @dataProvider store_api_session_id_error_provider
	 *
	 * @param array|null  $extensions Submitted extensions, or null to leave them out.
	 * @param string|null $expected   Expected reason, or null for none.
	 */
	public function test_extract_request_data_reads_session_id_error_from_store_api_params( ?array $extensions, ?string $expected ): void {
		global $wp_rest_server;

		$this->sut->register();
		// Build the routes again so they use the registered extension schema.
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$body = array(
			// Required parameters are checked before the others are validated.
			'billing_address' => array(
				'first_name' => 'Test',
				'last_name'  => 'Shopper',
				'address_1'  => '1 Test St',
				'city'       => 'New York',
				'state'      => 'NY',
				'postcode'   => '10001',
				'country'    => 'US',
				'email'      => 'shopper@example.com',
			),
			'payment_method'  => 'bacs',
		);
		if ( null !== $extensions ) {
			$body['extensions'] = $extensions;
		}

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		// Read the parameters after the Store API applied its defaults and sanitization.
		$sanitized_request = null;
		$capture           = function ( $response, $handler, $request ) use ( &$sanitized_request ) {
			$sanitized_request = $request;
			return new \WP_Error( 'test_stop', 'Stopped before the checkout callback.' );
		};
		add_filter( 'rest_request_before_callbacks', $capture, 10, 3 );

		rest_get_server()->dispatch( $request );

		remove_filter( 'rest_request_before_callbacks', $capture, 10 );
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertInstanceOf( \WP_REST_Request::class, $sanitized_request, 'The request should pass parameter validation' );

		$this->sut->extract_request_data( $this->create_mock_order( 913 ), $sanitized_request );

		$this->assertSame( $expected, $this->get_request_data()[ SessionIdError::FIELD ] ?? null );
	}

	/**
	 * Store API extensions and the reason extract_request_data() should record.
	 *
	 * @return array<string, array{array|null, string|null}>
	 */
	public function store_api_session_id_error_provider(): array {
		return array(
			'no extensions'        => array( null, SessionIdError::NOT_SUBMITTED ),
			'other namespace only' => array( array( 'example/other' => array( 'value' => 'x' ) ), SessionIdError::NOT_SUBMITTED ),
			'session ID'           => array( array( 'woocommerce/fraud-protection' => array( 'blackbox_session_id' => 'session-1' ) ), null ),
			'reason without an ID' => array(
				array(
					'woocommerce/fraud-protection' => array(
						'blackbox_session_id'       => '',
						'blackbox_session_id_error' => 'timeout',
					),
				),
				'timeout',
			),
		);
	}

	/**
	 * @testdox extract_request_data() adds the reported reason for a missing session ID to the request data.
	 */
	public function test_extract_request_data_adds_session_id_error(): void {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_param(
			'extensions',
			array(
				'woocommerce/fraud-protection' => array(
					'blackbox_session_id'       => '',
					'blackbox_session_id_error' => 'Time Out!',
				),
			)
		);

		$this->sut->extract_request_data( $this->create_mock_order( 910 ), $request );

		$this->assertSame( 'timeout', $this->get_request_data()[ SessionIdError::FIELD ] ?? null, 'The reason should be sanitized as a key' );
	}

	/**
	 * @testdox extract_request_data() adds no reason when a session ID value was submitted without a usable one.
	 *
	 * @dataProvider missing_session_id_error_provider
	 *
	 * @param mixed $extensions Submitted extensions.
	 */
	public function test_extract_request_data_skips_missing_session_id_error( $extensions ): void {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_param( 'extensions', $extensions );

		$this->sut->extract_request_data( $this->create_mock_order( 911 ), $request );

		$this->assertArrayNotHasKey( SessionIdError::FIELD, $this->get_request_data() );
	}

	/**
	 * Extensions with a session ID value, and without a usable reason.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function missing_session_id_error_provider(): array {
		return array(
			'no reason'         => array( array( 'woocommerce/fraud-protection' => array( 'blackbox_session_id' => '' ) ) ),
			'null reason'       => array(
				array(
					'woocommerce/fraud-protection' => array(
						'blackbox_session_id'       => '',
						'blackbox_session_id_error' => null,
					),
				),
			),
			'non-string reason' => array(
				array(
					'woocommerce/fraud-protection' => array(
						'blackbox_session_id'       => '',
						'blackbox_session_id_error' => array( 'timeout' ),
					),
				),
			),
		);
	}

	/**
	 * @testdox extract_request_data() records that the plugin's scripts did not handle a request without a session ID value or a reason.
	 *
	 * @dataProvider not_submitted_session_id_provider
	 *
	 * @param mixed $extensions Submitted extensions.
	 */
	public function test_extract_request_data_adds_not_submitted_without_session_id( $extensions ): void {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_param( 'extensions', $extensions );

		$this->sut->extract_request_data( $this->create_mock_order( 912 ), $request );

		$this->assertSame( SessionIdError::NOT_SUBMITTED, $this->get_request_data()[ SessionIdError::FIELD ] ?? null );
	}

	/**
	 * Extensions without a session ID value or a usable reason.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function not_submitted_session_id_provider(): array {
		return array(
			'no extensions'     => array( null ),
			'no namespace'      => array( array( 'example/other' => array( 'blackbox_session_id_error' => 'timeout' ) ) ),
			'namespace not map' => array( array( 'woocommerce/fraud-protection' => 'timeout' ) ),
			'null session ID'   => array(
				array(
					'woocommerce/fraud-protection' => array(
						'blackbox_session_id'       => null,
						'blackbox_session_id_error' => null,
					),
				),
			),
			'non-string reason' => array( array( 'woocommerce/fraud-protection' => array( 'blackbox_session_id_error' => array( 'timeout' ) ) ) ),
		);
	}

	/**
	 * Store API checkout routes.
	 *
	 * @return array<string, array{string}>
	 */
	public function store_api_checkout_route_provider(): array {
		return array(
			'new order'      => array( '/wc/store/v1/checkout' ),
			'existing order' => array( '/wc/store/v1/checkout/900' ),
		);
	}

	/**
	 * @testdox extract_request_data() applies Store API payment data normalization.
	 *
	 * @dataProvider payment_data_normalization_provider
	 *
	 * @param array<string, mixed>  $request_params Request parameters.
	 * @param array<string, string> $expected       Expected payment data.
	 */
	public function test_extract_request_data_normalizes_payment_data(
		array $request_params,
		array $expected
	): void {
		$request = $this->create_mock_request( null, $request_params );

		$this->sut->extract_request_data( $this->create_mock_order( 800 ), $request );

		$request_data = $this->get_request_data();
		$this->assertSame( $expected, $request_data['payment_data'] );
	}

	/**
	 * Store API payment data normalization cases.
	 *
	 * @return array<string, array{array<string, mixed>, array<string, string>}>
	 */
	public function payment_data_normalization_provider(): array {
		return array(
			'sanitizes key and cleans value'  => array(
				array(
					'payment_data' => array(
						array(
							'key'   => 'WC-STRIPE-PAYMENT-TOKEN',
							'value' => ' <b>235</b> ',
						),
					),
				),
				array( 'wc-stripe-payment-token' => '235' ),
			),
			'converts true to string'         => array(
				array(
					'payment_data' => array(
						array(
							'key'   => 'BOOL-TRUE',
							'value' => true,
						),
					),
				),
				array( 'bool-true' => '1' ),
			),
			'converts false to empty string'  => array(
				array(
					'payment_data' => array(
						array(
							'key'   => 'BOOL-FALSE',
							'value' => false,
						),
					),
				),
				array( 'bool-false' => '' ),
			),
			'keeps empty normalized key'      => array(
				array(
					'payment_data' => array(
						array(
							'key'   => '!',
							'value' => 'empty-key',
						),
					),
				),
				array( '' => 'empty-key' ),
			),
			'keeps last mixed-case duplicate' => array(
				array(
					'payment_data' => array(
						array(
							'key'   => 'token',
							'value' => '234',
						),
						array(
							'key'   => 'Token',
							'value' => '235',
						),
					),
				),
				array( 'token' => '235' ),
			),
			'keeps last lowercase duplicate'  => array(
				array(
					'payment_data' => array(
						array(
							'key'   => 'Token',
							'value' => '235',
						),
						array(
							'key'   => 'token',
							'value' => '234',
						),
					),
				),
				array( 'token' => '234' ),
			),
			'missing payment data'            => array( array(), array() ),
			'empty payment data'              => array( array( 'payment_data' => array() ), array() ),
		);
	}

	/**
	 * @testdox extract_request_data() excludes customer_password from request_data.
	 */
	public function test_extract_request_data_excludes_customer_password(): void {
		$request = $this->create_mock_request(
			'test-session-501',
			array(
				'billing_address'   => array( 'first_name' => 'Jane' ),
				'customer_password' => 'super_secret_password_123',
				'create_account'    => true,
			)
		);
		$order   = $this->create_mock_order( 501 );

		$this->sut->extract_request_data( $order, $request );

		$request_data = $this->get_request_data();

		$this->assertArrayNotHasKey( 'customer_password', $request_data );
		$this->assertSame( array( 'first_name' => 'Jane' ), $request_data['billing_address'] );
		$this->assertTrue( $request_data['create_account'] );
	}

	/*
	|--------------------------------------------------------------------------
	| Helpers
	|--------------------------------------------------------------------------
	*/

	/**
	 * Get WooCommerce's registered Checkout block type instance.
	 *
	 * @return Checkout
	 */
	private function get_checkout_block_type(): Checkout {
		$block_type = \WP_Block_Type_Registry::get_instance()->get_registered( 'woocommerce/checkout' );
		$this->assertInstanceOf( \WP_Block_Type::class, $block_type );
		$this->assertIsArray( $block_type->render_callback );
		$this->assertInstanceOf( Checkout::class, $block_type->render_callback[0] );

		return $block_type->render_callback[0];
	}

	/**
	 * Set the request-lifetime enqueue flag on WooCommerce's shared Checkout instance.
	 *
	 * @param Checkout $checkout Checkout block type instance.
	 * @param bool     $state    New enqueue state.
	 * @return bool Previous enqueue state.
	 */
	private function set_checkout_enqueue_state( Checkout $checkout, bool $state ): bool {
		$property = new \ReflectionProperty( AbstractBlock::class, 'enqueued_assets' );
		$previous = (bool) $property->getValue( $checkout );
		$property->setValue( $checkout, $state );

		return $previous;
	}

	/**
	 * Create a mock WC_Order.
	 *
	 * @param int $order_id The order ID.
	 * @return \WC_Order
	 */
	private function create_mock_order( int $order_id ): \WC_Order {
		$order = $this->createMock( \WC_Order::class );
		$order->method( 'get_id' )->willReturn( $order_id );
		$order->method( 'needs_payment' )->willReturn( true );
		return $order;
	}

	/**
	 * Pay an existing order through the Store API's `checkout/{id}` route, with the protector registered.
	 *
	 * @param \WC_Order $order      The order to pay, which must need payment.
	 * @param string    $session_id The session ID in the request's extension data.
	 * @return \WP_REST_Response The route's response.
	 */
	private function dispatch_pay_for_order_request( \WC_Order $order, string $session_id ): \WP_REST_Response {
		global $wp_rest_server;

		$bacs_settings = get_option( 'woocommerce_bacs_settings', null );
		update_option( 'woocommerce_bacs_settings', array( 'enabled' => 'yes' ) );
		WC()->payment_gateways()->init();

		$this->sut->register();
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		// Build the routes again so they use the registered extension schema.
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$detached       = $this->detach_other_protectors();

		try {
			$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . $order->get_id() );
			$request->set_query_params(
				array(
					'key'           => $order->get_order_key(),
					'billing_email' => $order->get_billing_email(),
				)
			);
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body(
				(string) wp_json_encode(
					array(
						'billing_address'  => $this->get_order_address( $order ),
						'shipping_address' => $this->get_order_address( $order ),
						'payment_method'   => 'bacs',
						'extensions'       => array(
							'woocommerce/fraud-protection' => array( 'blackbox_session_id' => $session_id ),
						),
					)
				)
			);

			return rest_get_server()->dispatch( $request );
		} finally {
			remove_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
			if ( null === $bacs_settings ) {
				delete_option( 'woocommerce_bacs_settings' );
			} else {
				update_option( 'woocommerce_bacs_settings', $bacs_settings );
			}
			WC()->payment_gateways()->init();
			remove_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this->sut, 'extract_request_data' ), 10 );
			remove_action( 'woocommerce_store_api_checkout_order_processed', array( $this->sut, 'verify_and_block' ) );
			foreach ( $detached as $callback ) {
				add_action( $callback['hook'], $callback['function'], $callback['priority'], $callback['accepted_args'] );
			}
			$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * Remove the hooks of the other BlocksCheckoutProtector instances, such as the plugin's own,
	 * so only the SUT handles a request.
	 *
	 * @return array<int, array{hook: string, function: callable, priority: int, accepted_args: int}> The removed callbacks, to add back.
	 */
	private function detach_other_protectors(): array {
		global $wp_filter;

		$detached = array();
		foreach ( array( 'woocommerce_store_api_checkout_update_order_from_request', 'woocommerce_store_api_checkout_order_processed' ) as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && $function[0] instanceof BlocksCheckoutProtector && $function[0] !== $this->sut ) {
						$detached[] = array(
							'hook'          => $hook,
							'function'      => $function,
							'priority'      => (int) $priority,
							'accepted_args' => (int) $callback['accepted_args'],
						);
					}
				}
			}
		}

		foreach ( $detached as $callback ) {
			remove_action( $callback['hook'], $callback['function'], $callback['priority'] );
		}

		return $detached;
	}

	/**
	 * Get an order's billing address in the format of a Store API request.
	 *
	 * @param \WC_Order $order The order.
	 * @return array The address.
	 */
	private function get_order_address( \WC_Order $order ): array {
		return array(
			'first_name' => $order->get_billing_first_name(),
			'last_name'  => $order->get_billing_last_name(),
			'address_1'  => $order->get_billing_address_1(),
			'city'       => $order->get_billing_city(),
			'state'      => $order->get_billing_state(),
			'postcode'   => $order->get_billing_postcode(),
			'country'    => $order->get_billing_country(),
			'phone'      => '5555555555',
			'email'      => $order->get_billing_email(),
		);
	}

	/**
	 * Create a WP_REST_Request with checkout data.
	 *
	 * @param string|null $session_id The blackbox session ID, or null for no session_id.
	 * @param array       $params     Additional request parameters.
	 * @return \WP_REST_Request
	 */
	private function create_mock_request( ?string $session_id, array $params = array() ): \WP_REST_Request {
		$request = new \WP_REST_Request();

		if ( null !== $session_id ) {
			$extensions                                 = $params['extensions'] ?? array();
			$extensions['woocommerce/fraud-protection'] = array(
				'blackbox_session_id' => $session_id,
			);
			$request->set_param( 'extensions', $extensions );
		}

		foreach ( $params as $key => $value ) {
			if ( 'extensions' !== $key ) {
				$request->set_param( $key, $value );
			}
		}

		return $request;
	}

	/**
	 * Get the request_data from the SUT via reflection.
	 *
	 * @return array
	 */
	private function get_request_data(): array {
		$property = new \ReflectionProperty( BlocksCheckoutProtector::class, 'request_data' );
		return $property->getValue( $this->sut );
	}

	/**
	 * Set the request_data on the SUT via reflection.
	 *
	 * @param array $request_data The request data to set.
	 */
	private function set_request_data( array $request_data ): void {
		$property = new \ReflectionProperty( BlocksCheckoutProtector::class, 'request_data' );
		$property->setValue( $this->sut, $request_data );
	}

	/**
	 * Calls that reached the service client of init_sut_with_service().
	 *
	 * @var int
	 */
	private int $service_verifications = 0;

	/**
	 * Give the protector a real session verifier and duplicate-submission keeper, with a service
	 * client that blocks and returns the session ID it receives.
	 */
	private function init_sut_with_service(): void {
		$api_client = $this->createMock( ApiClient::class );
		$api_client->method( 'verify' )->willReturnCallback(
			function ( string $session_id ): VerifyResult {
				++$this->service_verifications;
				return VerifyResult::create( FraudDecision::Block, $session_id );
			}
		);

		$decision_handler = $this->createMock( DecisionHandler::class );
		$decision_handler->method( 'prepare_verification' )->willReturn(
			array(
				'context'      => array(),
				'matched_rule' => null,
			)
		);
		$decision_handler->method( 'apply_decision' )->willReturn( FraudDecision::Block );

		$session_verifier = new SessionVerifier();
		$session_verifier->init(
			$this->createMock( SessionDataCollector::class ),
			$api_client,
			$decision_handler,
			$this->createMock( PaymentDataResolver::class ),
			new SessionIdNormalizer()
		);
		$duplicate_submissions = new DuplicateCheckoutSubmissions();
		$duplicate_submissions->init( new SessionIdNormalizer(), $session_verifier );
		$duplicate_submissions->register();
		$this->sut->init( $session_verifier, $this->blocked_session_message, $this->blackbox_script_handler, $duplicate_submissions );
	}

	/**
	 * @testdox The same Store API checkout submission arriving twice is verified once, and both are blocked.
	 */
	public function test_repeated_submission_is_verified_once(): void {
		$product = \WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id() );
		$this->init_sut_with_service();

		$order    = \WC_Helper_Order::create_order();
		$blocked  = 0;
		$try_once = function () use ( $order, &$blocked ): void {
			$this->sut->extract_request_data( $order, $this->create_mock_request( 'checkout-session', array( 'payment_method' => 'cheque' ) ) );
			try {
				$this->sut->verify_and_block( $order );
			} catch ( RouteException $e ) {
				++$blocked;
			}
		};

		try {
			$try_once();
			$try_once();
		} finally {
			remove_all_filters( 'woocommerce_fraud_protection_skip_session_verify' );
			WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, null );
			WC()->cart->empty_cart();
			$product->delete( true );
		}

		$this->assertSame( 1, $this->service_verifications, 'The repeated submission should not reach the service' );
		$this->assertSame( 2, $blocked, 'Both submissions should be blocked' );
	}

	/**
	 * @testdox A Store API request that pays an existing order doesn't keep its decision for a repeat.
	 */
	public function test_pay_for_order_request_does_not_keep_decision(): void {
		$order = \WC_Helper_Order::create_order( 0 );
		$order->set_status( 'pending' );
		$order->save();
		$this->init_sut_with_service();

		try {
			$first  = $this->dispatch_pay_for_order_request( $order, 'pay-session' );
			$second = $this->dispatch_pay_for_order_request( $order, 'pay-session' );
		} finally {
			remove_all_filters( 'woocommerce_fraud_protection_skip_session_verify' );
			WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, null );
		}

		$this->assertSame( array( 403, 403 ), array( $first->get_status(), $second->get_status() ), 'Both requests should be blocked: ' . wp_json_encode( $second->get_data() ) );
		$this->assertSame( 2, $this->service_verifications, 'Both requests should be verified' );
	}

	/**
	 * @testdox A Store API request that pays an existing order doesn't reuse the decision of a checkout submission with the same session ID.
	 */
	public function test_pay_for_order_request_does_not_reuse_checkout_decision(): void {
		$order = \WC_Helper_Order::create_order( 0 );
		$order->set_status( 'pending' );
		$order->save();
		$this->init_sut_with_service();

		try {
			$this->keep_checkout_decision_for( $order, 'shared-session' );
			$response = $this->dispatch_pay_for_order_request( $order, 'shared-session' );
		} finally {
			remove_all_filters( 'woocommerce_fraud_protection_skip_session_verify' );
			WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, null );
		}

		$this->assertSame( 403, $response->get_status(), 'The request should be blocked: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 3, $this->service_verifications, 'The request should be verified' );
	}

	/**
	 * @testdox A Store API request that pays an existing order doesn't reuse a decision that a concurrent checkout submission keeps while it is verified.
	 */
	public function test_pay_for_order_request_does_not_reuse_concurrent_checkout_decision(): void {
		$order = \WC_Helper_Order::create_order( 0 );
		$order->set_status( 'pending' );
		$order->save();
		// Only the keeper under test supplies kept decisions.
		remove_all_filters( 'woocommerce_fraud_protection_skip_session_verify' );
		$this->init_sut_with_service();
		$transient_name = 'wc_fraud_protection_checkout_decision_' . md5( 'shared-session' );

		try {
			$this->keep_checkout_decision_for( $order, 'shared-session' );
			$record = get_transient( $transient_name );
			delete_transient( $transient_name );
			// The concurrent checkout submission keeps its decision after this request used up the
			// kept one, and before the kept decisions are looked up.
			add_filter(
				'woocommerce_fraud_protection_skip_session_verify',
				function ( $supplied_decision ) use ( $transient_name, $record ) {
					set_transient( $transient_name, $record, MINUTE_IN_SECONDS );
					return $supplied_decision;
				},
				15
			);

			$response = $this->dispatch_pay_for_order_request( $order, 'shared-session' );
		} finally {
			remove_all_filters( 'woocommerce_fraud_protection_skip_session_verify' );
			delete_transient( $transient_name );
			WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, null );
		}

		$this->assertIsArray( $record, 'The checkout submission should keep its decision' );
		$this->assertSame( 403, $response->get_status(), 'The request should be blocked: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 3, $this->service_verifications, 'The request should be verified' );
	}

	/**
	 * Verify a cart checkout submission whose details match a Store API request that pays the order,
	 * so its decision is kept for that request's session ID.
	 *
	 * It first sends such a request with another session ID, to get the addresses as the route
	 * passes them. Both verifications reach the service.
	 *
	 * @param \WC_Order $order      The order that the later request pays.
	 * @param string    $session_id The session ID of the checkout submission.
	 */
	private function keep_checkout_decision_for( \WC_Order $order, string $session_id ): void {
		$this->dispatch_pay_for_order_request( $order, 'other-session' );
		$route_data = $this->get_request_data();

		$checkout_order = \WC_Helper_Order::create_order();
		$this->sut->extract_request_data(
			$checkout_order,
			$this->create_mock_request(
				$session_id,
				array(
					'payment_method'   => 'bacs',
					'billing_address'  => $route_data['billing_address'],
					'shipping_address' => $route_data['shipping_address'],
				)
			)
		);

		try {
			$this->sut->verify_and_block( $checkout_order );
		} catch ( RouteException $e ) {
			// The checkout submission is blocked; its decision is kept.
			unset( $e );
		}
	}
}
