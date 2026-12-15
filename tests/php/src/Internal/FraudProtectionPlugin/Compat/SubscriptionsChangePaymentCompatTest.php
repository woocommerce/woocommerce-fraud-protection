<?php
/**
 * SubscriptionsChangePaymentCompatTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\FraudProtectionPlugin\Compat;

use Automattic\WooCommerce\FraudProtection\Schemas\FraudDecision;
use Automattic\WooCommerce\FraudProtection\BlockedSessionMessage;
use Automattic\WooCommerce\FraudProtection\BlackboxScriptHandler;
use Automattic\WooCommerce\FraudProtection\MessageContext;
use Automattic\WooCommerce\FraudProtection\NativeIntegrationRegistry;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\ExtensionNativeSupport;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\SubscriptionsChangePaymentCompat;
use Automattic\WooCommerce\FraudProtection\SessionVerifier;
use Automattic\WooCommerce\FraudProtection\Tests\FraudProtectionUnitTestCase;

/**
 * Tests for the SubscriptionsChangePaymentCompat class.
 *
 * @covers \Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\SubscriptionsChangePaymentCompat
 */
class SubscriptionsChangePaymentCompatTest extends FraudProtectionUnitTestCase {

	/**
	 * The System Under Test.
	 *
	 * @var SubscriptionsChangePaymentCompat
	 */
	private SubscriptionsChangePaymentCompat $sut;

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

		$this->sut = new SubscriptionsChangePaymentCompat();
		$this->sut->init(
			$this->session_verifier,
			$this->blocked_session_message,
			$this->blackbox_script_handler,
			new ExtensionNativeSupport()
		);
	}

	/**
	 * Tear down after each test.
	 */
	public function tearDown(): void {
		$_POST = array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		wc_clear_notices();
		remove_all_actions( 'woocommerce_subscription_change_payment_method_via_pay_shortcode' );
		remove_all_actions( 'woocommerce_subscriptions_change_payment_after_submit' );
		remove_all_filters( 'wp_redirect' );
		remove_all_actions( 'woocommerce_fraud_protection_register_native_integrations' );
		$this->reset_fraud_protection_scripts();

		parent::tearDown();
	}

	/**
	 * @testdox Neither the form render nor the submission does anything once Subscriptions declares native support.
	 */
	public function test_stands_aside_when_subscriptions_declares_native_support(): void {
		add_action( 'woocommerce_fraud_protection_register_native_integrations', fn( NativeIntegrationRegistry $registry ) => $registry->register( 'woocommerce-subscriptions', 'change_payment_method' ) );
		$this->blackbox_script_handler->expects( $this->never() )->method( 'request_pay_for_order_script' );
		$this->session_verifier->expects( $this->never() )->method( 'verify_session' );
		$_POST['wc_fraud_protection_session_id'] = 'test-session-123';
		$this->sut->register();

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Test invokes the hook.
		do_action( 'woocommerce_subscriptions_change_payment_after_submit' );
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Test invokes the hook.
		do_action( 'woocommerce_subscription_change_payment_method_via_pay_shortcode', $this->create_mock_subscription( 7 ) );

		$this->assertSame( 0, wc_notice_count( 'error' ) );
		$this->assertLogged( 'info', 'An extension declares native Fraud Protection support' );
	}

	/**
	 * @testdox The compatibility layer stays on unless WooCommerce Subscriptions declares the change-payment-method integration under its own slug.
	 *
	 * @dataProvider other_registration_provider
	 *
	 * @param callable $callback The registration action callback.
	 */
	public function test_other_registrations_keep_compat_on( callable $callback ): void {
		add_action( 'woocommerce_fraud_protection_register_native_integrations', $callback );
		$this->session_verifier->expects( $this->once() )->method( 'verify_session' )->willReturn( FraudDecision::Allow );

		$this->sut->verify_and_block( $this->create_mock_subscription( 7 ) );
	}

	/**
	 * Registration callbacks that do not declare this layer's integration.
	 *
	 * @return array<string, array{callable}>
	 */
	public function other_registration_provider(): array {
		return array(
			'another extension'   => array( static fn( NativeIntegrationRegistry $registry ) => $registry->register( 'other-subscriptions-plugin', 'change_payment_method' ) ),
			'another integration' => array( static fn( NativeIntegrationRegistry $registry ) => $registry->register( 'woocommerce-subscriptions', 'another_integration' ) ),
			'throwing'            => array(
				static function () {
					throw new \RuntimeException( 'broken callback' );
				},
			),
		);
	}

	/**
	 * Intercept wp_redirect to prevent headers-already-sent errors in tests.
	 * Throws RedirectInterceptedException so the `exit` after wp_safe_redirect
	 * is never reached.
	 *
	 * @return void
	 */
	private function intercept_redirect(): void {
		add_filter( // @phpstan-ignore return.missing
			'wp_redirect',
			function ( string $location ): string {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The test inspects this redirect value through the exception.
				throw new RedirectInterceptedException( $location );
			}
		);
	}

	/*
	|--------------------------------------------------------------------------
	| register() Tests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox register() hooks woocommerce_subscription_change_payment_method_via_pay_shortcode.
	 */
	public function test_register_hooks(): void {
		$this->sut->register();

		$this->assertNotFalse(
			has_action( 'woocommerce_subscription_change_payment_method_via_pay_shortcode', array( $this->sut, 'verify_and_block' ) ),
			'woocommerce_subscription_change_payment_method_via_pay_shortcode action should be registered'
		);
		$this->assertSame(
			10,
			has_action( 'woocommerce_subscriptions_change_payment_after_submit', array( $this->sut, 'enqueue_pay_for_order_script' ) )
		);
	}

	/**
	 * @testdox The valid Subscriptions change-payment form requests shared and protector scripts.
	 */
	public function test_change_payment_form_render_enqueues_scripts(): void {
		$this->mock_jetpack_blog_id( 12345 );
		$this->sut->init(
			$this->session_verifier,
			$this->blocked_session_message,
			$this->make_blackbox_script_handler(),
			new ExtensionNativeSupport()
		);
		$this->sut->register();

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Test invokes the hook.
		do_action( 'woocommerce_subscriptions_change_payment_after_submit' );

		$this->assertTrue( wp_script_is( 'wc-fraud-protection-blackbox-init', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'wc-fraud-protection-pay-for-order', 'enqueued' ) );
	}

	/**
	 * @testdox The Subscriptions change-payment form does not enqueue when shared scripts are unavailable.
	 */
	public function test_change_payment_form_render_skips_when_shared_scripts_are_unavailable(): void {
		$this->blackbox_script_handler->expects( $this->once() )->method( 'request_pay_for_order_script' )->willReturn( false );
		$this->sut->register();

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Test invokes the hook.
		do_action( 'woocommerce_subscriptions_change_payment_after_submit' );

		$this->assertFalse( wp_script_is( 'wc-fraud-protection-blackbox-init', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'wc-fraud-protection-pay-for-order', 'enqueued' ) );
	}

	/*
	|--------------------------------------------------------------------------
	| verify_and_block() Tests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox verify_and_block() passes session_id, source, subscription ID, and request_data to SessionVerifier on ALLOW.
	 */
	public function test_verify_allows_on_allow_decision(): void {
		$subscription = $this->create_mock_subscription( 42 );

		$_POST['wc_fraud_protection_session_id'] = 'test-session-123';
		$_POST['payment_method']                 = 'stripe';

		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with( 'test-session-123', 'subscriptions_change_payment', 42, $this->isType( 'array' ) )
			->willReturn( FraudDecision::Allow );

		$this->sut->verify_and_block( $subscription );

		$this->assertSame( 0, wc_notice_count( 'error' ), 'No error notice should be added on ALLOW' );
	}

	/**
	 * @testdox verify_and_block() adds error notice with generic context and redirects to view-subscription on BLOCK.
	 */
	public function test_verify_blocks_on_block_decision(): void {
		$this->intercept_redirect();
		$subscription = $this->create_mock_subscription( 99 );

		$_POST['wc_fraud_protection_session_id'] = 'test-session-456';
		$_POST['payment_method']                 = 'woocommerce_payments';

		$this->blocked_session_message
			->expects( $this->once() )
			->method( 'get_html' )
			->with( MessageContext::Generic )
			->willReturn( 'We are unable to process this request online. Please <a href="mailto:test@example.com">contact support (test@example.com)</a> for assistance.' );

		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->willReturn( FraudDecision::Block );

		try {
			$this->sut->verify_and_block( $subscription );
			$this->fail( 'Expected RedirectInterceptedException' );
		} catch ( RedirectInterceptedException $e ) {
			$this->assertSame( $subscription->get_view_order_url(), $e->getMessage(), 'Should redirect to view-subscription page' );
		}

		$this->assertTrue(
			wc_has_notice(
				'We are unable to process this request online. Please <a href="mailto:test@example.com">contact support (test@example.com)</a> for assistance.',
				'error'
			),
			'Error notice should be added on BLOCK'
		);
	}

	/**
	 * @testdox verify_and_block() extracts payment_method from POST data.
	 */
	public function test_verify_extracts_payment_method_from_post(): void {
		$subscription = $this->create_mock_subscription( 1 );

		$_POST['payment_method']                 = 'woocommerce_payments';
		$_POST['wc_fraud_protection_session_id'] = 'sess-abc';

		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with(
				'sess-abc',
				'subscriptions_change_payment',
				1,
				$this->callback(
					function ( array $request_data ): bool {
						return 'woocommerce_payments' === ( $request_data['payment_method'] ?? '' );
					}
				)
			)
			->willReturn( FraudDecision::Allow );

		$this->sut->verify_and_block( $subscription );
	}

	/**
	 * @testdox The submission is verified with the session ID and the request data that ClassicFormRequestData reads from it.
	 *
	 * @dataProvider submitted_form_provider
	 *
	 * @param array $post                 The submitted form, unslashed.
	 * @param mixed $expected_session_id  The session ID passed to SessionVerifier.
	 * @param array $expected_request_data The request data passed to SessionVerifier.
	 */
	public function test_submission_is_verified_with_classic_form_request_data( array $post, $expected_session_id, array $expected_request_data ): void {
		$this->sut->register();
		$_POST = wp_slash( $post ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with( $this->identicalTo( $expected_session_id ), 'subscriptions_change_payment', 7, $expected_request_data )
			->willReturn( FraudDecision::Allow );

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Test invokes the Subscriptions hook.
		do_action( 'woocommerce_subscription_change_payment_method_via_pay_shortcode', $this->create_mock_subscription( 7 ) );
	}

	/** @return array<string, array{array, mixed, array}> */
	public function submitted_form_provider(): array {
		return array(
			'session ID and gateway fields' => array(
				array(
					'wc_fraud_protection_session_id' => 'sess-"quoted"',
					'payment_method'                 => 'stripe',
					'wc-stripe-payment-token'        => 'new',
					'_wpnonce'                       => 'nonce',
					'woocommerce_change_payment'     => '7',
				),
				'sess-"quoted"',
				array(
					'payment_method' => 'stripe',
					'payment_data'   => array(
						'payment_method'          => 'stripe',
						'wc-stripe-payment-token' => 'new',
					),
				),
			),
			'reported reason'               => array(
				array(
					'wc_fraud_protection_session_id'       => '',
					'wc_fraud_protection_session_id_error' => 'Timeout',
					'payment_method'                       => 'stripe',
				),
				'',
				array(
					'payment_method'                       => 'stripe',
					'payment_data'                         => array( 'payment_method' => 'stripe' ),
					'wc_fraud_protection_session_id_error' => 'timeout',
				),
			),
			'nothing sent by the browser'   => array(
				array( 'payment_method' => 'stripe' ),
				'',
				array(
					'payment_method'                       => 'stripe',
					'payment_data'                         => array( 'payment_method' => 'stripe' ),
					'wc_fraud_protection_session_id_error' => 'not_submitted',
				),
			),
		);
	}

	/**
	 * @testdox verify_and_block() does not duplicate the blocked notice if already present.
	 */
	public function test_verify_deduplicates_blocked_notice(): void {
		$this->intercept_redirect();
		$subscription = $this->create_mock_subscription( 1 );

		$_POST['wc_fraud_protection_session_id'] = 'test-session-dedup';
		$_POST['payment_method']                 = 'stripe';

		$this->blocked_session_message
			->method( 'get_html' )
			->with( MessageContext::Generic )
			->willReturn( 'Blocked message.' );

		$this->session_verifier
			->method( 'verify_session' )
			->willReturn( FraudDecision::Block );

		// Pre-add the same notice.
		wc_add_notice( 'Blocked message.', 'error' );

		try {
			$this->sut->verify_and_block( $subscription );
			$this->fail( 'Expected RedirectInterceptedException' );
		} catch ( RedirectInterceptedException $e ) {
			unset( $e );
		}

		// Should still be just 1 notice, not 2.
		$this->assertSame( 1, wc_notice_count( 'error' ) );
	}

	/**
	 * Create a mock WC_Order representing a subscription.
	 *
	 * @param int $id The subscription/order ID.
	 * @return \WC_Order&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function create_mock_subscription( int $id ) {
		$subscription = $this->createMock( \WC_Order::class );
		$subscription->method( 'get_id' )->willReturn( $id );
		$subscription->method( 'get_view_order_url' )->willReturn(
			home_url( '/my-account/view-subscription/' . $id . '/' )
		);
		return $subscription;
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Classes.ClassFileName.NoMatch
/**
 * Exception thrown when wp_redirect is intercepted in tests.
 */
class RedirectInterceptedException extends \Exception {
}
// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Classes.ClassFileName.NoMatch
