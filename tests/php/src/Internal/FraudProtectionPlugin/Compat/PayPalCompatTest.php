<?php
/**
 * PayPalCompatTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\FraudProtectionPlugin\Compat;

require_once dirname( __DIR__, 4 ) . '/Support/PayPalPPCPStubs.php';

use Automattic\WooCommerce\FraudProtection\FraudProtectionFeature;
use Automattic\WooCommerce\FraudProtection\GatewayRequestVerifier;
use Automattic\WooCommerce\FraudProtection\Schemas\FraudDecision;
use Automattic\WooCommerce\FraudProtection\BlockedSessionMessage;
use Automattic\WooCommerce\FraudProtection\MessageContext;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\GatewayNativeSupport;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\PayPalCompat;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionIdError;
use Automattic\WooCommerce\FraudProtection\SessionVerifier;
use Automattic\WooCommerce\FraudProtection\SessionIdNormalizer;
use Automattic\WooCommerce\FraudProtection\SuppliedDecision;
use Automattic\WooCommerce\FraudProtection\Tests\FraudProtectionUnitTestCase;
use Automattic\WooCommerce\FraudProtection\Tests\Support\FakeNativeGateway;
use Automattic\WooCommerce\FraudProtection\Tests\Support\FakePayPalOrder;
use Automattic\WooCommerce\FraudProtection\Tests\Support\PayPalContainerStub;
use Automattic\WooCommerce\FraudProtection\Tests\Support\PayPalJsonResponseCapture;
use Automattic\WooCommerce\FraudProtection\Tests\Support\PayPalPPCPStub;
use Automattic\WooCommerce\FraudProtection\Tests\Support\PayPalRequestDataStub;
use Automattic\WooCommerce\FraudProtection\Tests\Support\PayPalSubscriptionsStub;
use Automattic\WooCommerce\FraudProtection\Tests\Support\ThrowingPayPalOrder;
use Automattic\WooCommerce\Proxies\LegacyProxy;

/**
 * Tests for the PayPalCompat class.
 *
 * @covers \Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\PayPalCompat
 */
class PayPalCompatTest extends FraudProtectionUnitTestCase {

	/**
	 * WooCommerce session key of the decisions that GatewayRequestVerifier keeps.
	 */
	private const REUSABLE_DECISIONS_KEY = '_wc_fraud_protection_reusable_decisions';

	/**
	 * WooCommerce session key of the payment token that PayPal Payments keeps for a guest's free trial.
	 */
	private const GUEST_FREE_TRIAL_TOKEN_KEY = 'ppcp_guest_payment_for_free_trial';

	/**
	 * WooCommerce session key of the WooCommerce token that PayPal Payments keeps for a logged-in customer's free-trial card.
	 */
	private const CARD_FREE_TRIAL_TOKEN_KEY = 'ppcp_card_payment_token_for_free_trial';

	/**
	 * The System Under Test.
	 *
	 * @var PayPalCompat
	 */
	private PayPalCompat $sut;

	/**
	 * Mock session verifier.
	 *
	 * @var SessionVerifier&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $session_verifier;

	/**
	 * Mock blocked-session message generator.
	 *
	 * @var BlockedSessionMessage&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $blocked_session_message;

	/**
	 * The gateway request verifier that the compatibility layer verifies orders through.
	 *
	 * @var GatewayRequestVerifier
	 */
	private GatewayRequestVerifier $gateway_request_verifier;

	/**
	 * WooCommerce payment tokens that the test created, deleted in tearDown().
	 *
	 * @var \WC_Payment_Token[]
	 */
	private array $wc_tokens = array();

	/**
	 * The plugin's own PayPalCompat `http_response` callbacks that setUp() unhooked, by priority, which tearDown() restores.
	 *
	 * @var array<int, callable[]>
	 */
	private array $unhooked_response_filters = array();

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		if ( 'test_missing_paypal_classes_verify_without_session_id' !== $this->getName() && ! class_exists( '\WooCommerce\PayPalCommerce\PPCP', false ) ) {
			class_alias( PayPalPPCPStub::class, 'WooCommerce\PayPalCommerce\PPCP' );
		}
		if ( ! class_exists( 'WC_Subscriptions' ) ) {
			class_alias( PayPalSubscriptionsStub::class, 'WC_Subscriptions' );
		}
		PayPalRequestDataStub::$data  = array();
		PayPalRequestDataStub::$error = null;
		PayPalContainerStub::reset();
		PayPalPPCPStub::set_error( null );
		PayPalJsonResponseCapture::reset();
		$this->session_verifier        = $this->createMock( SessionVerifier::class );
		$this->blocked_session_message = $this->createMock( BlockedSessionMessage::class );
		$this->blocked_session_message
			->method( 'get_plaintext' )
			->willReturn( 'We are unable to process this request online. Please contact support (test@example.com) to complete your purchase.' );

		// Only the instance under test may act on PayPal responses: the plugin's own one moves the same kept decision.
		global $wp_filter;
		$response_callbacks = isset( $wp_filter['http_response'] ) ? $wp_filter['http_response']->callbacks : array();
		foreach ( $response_callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof PayPalCompat ) {
					remove_filter( 'http_response', $callback['function'], $priority );
					$this->unhooked_response_filters[ $priority ][] = $callback['function'];
				}
			}
		}

		$session_id_normalizer = new SessionIdNormalizer();

		$this->gateway_request_verifier = new GatewayRequestVerifier();
		$this->gateway_request_verifier->init( $this->session_verifier, $session_id_normalizer, wc_get_container()->get( LegacyProxy::class ), new GatewayNativeSupport() );

		$this->sut = new PayPalCompat();
		$this->sut->init(
			$this->blocked_session_message,
			$session_id_normalizer,
			new GatewayNativeSupport(),
			$this->gateway_request_verifier
		);
		$this->sut->register();
	}

	/**
	 * Tear down after each test.
	 */
	public function tearDown(): void {
		remove_action( 'woocommerce_paypal_payments_create_order_request_started', array( $this->sut, 'verify_and_block_create_order' ) );
		remove_action( 'woocommerce_paypal_payments_paypal_order_created', array( $this->sut, 'associate_paypal_order_with_verification' ) );
		remove_action( 'woocommerce_paypal_payments_woocommerce_order_created_from_cart', array( $this->sut, 'persist_session_id_to_wc_order' ) );
		remove_filter( 'ppcp_request_args', array( $this->sut, 'verify_protected_paypal_request' ), 10 );
		remove_filter( 'http_response', array( $this->sut, 'keep_setup_token_decision' ), 10 );
		foreach ( $this->unhooked_response_filters as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				add_filter( 'http_response', $callback, $priority, 3 );
			}
		}
		$this->unhooked_response_filters = array();
		PayPalContainerStub::reset();
		PayPalPPCPStub::set_error( null );
		PayPalJsonResponseCapture::reset();
		$this->reset_fraud_protection_scripts();
		foreach ( $this->wc_tokens as $wc_token ) {
			$wc_token->delete( true );
		}
		$this->wc_tokens = array();
		wp_set_current_user( 0 );

		$session = $this->get_original_woocommerce_session();
		if ( $session ) {
			$session->set( 'ppcp', null );
			$session->set( self::GUEST_FREE_TRIAL_TOKEN_KEY, null );
			$session->set( self::CARD_FREE_TRIAL_TOKEN_KEY, null );
			$session->set( self::REUSABLE_DECISIONS_KEY, null );
		}

		parent::tearDown();
	}

	/**
	 * @testdox The PayPal purchase request hooks stand aside when the main PayPal gateway declares native checkout support.
	 */
	public function test_stands_aside_for_purchase_requests_when_gateway_declares_native_checkout(): void {
		$this->register_payment_gateways( new FakeNativeGateway( 'ppcp-gateway', array( FraudProtectionFeature::CHECKOUT ) ) );
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->session_verifier->expects( $this->never() )->method( 'verify_session' );
		$this->session_verifier->expects( $this->never() )->method( 'persist_verified_session_id_to_order' );

		$this->sut->verify_and_block_create_order( array( SessionVerifier::SESSION_ID_FIELD => 'test-session-abc' ) );
		$this->run_protected_request( 'wc_ajax_ppc-vault-create-order', array( 'method' => 'POST' ), '/v2/checkout/orders' );
		$this->sut->associate_paypal_order_with_verification( new FakePayPalOrder( 'PP-123' ) );
		$this->set_paypal_session_order( 'PP-123' );
		$this->sut->persist_session_id_to_wc_order( \WC_Helper_Order::create_order() );

		$this->assertNull( WC()->session->get( self::REUSABLE_DECISIONS_KEY ), 'No decision is kept' );
	}

	/**
	 * @testdox The reference reader stands aside when the main PayPal gateway declares native checkout support.
	 */
	public function test_reference_reader_stands_aside_when_gateway_declares_native_checkout(): void {
		$this->keep_create_order_decision( 'PP-123' );
		$this->register_payment_gateways( new FakeNativeGateway( 'ppcp-gateway', array( FraudProtectionFeature::CHECKOUT ) ) );

		$this->assertFalse( $this->supply( 'blocks_checkout', array( 'paypal_order_id' => 'PP-123' ) ) );
	}

	/**
	 * @testdox A create-order decision is still reused when only another PayPal gateway declares native checkout support, as the request was still verified here.
	 */
	public function test_create_order_decision_is_reused_when_only_another_paypal_gateway_declares_native_checkout(): void {
		$this->register_payment_gateways(
			new FakeNativeGateway( 'ppcp-gateway', array() ),
			new FakeNativeGateway( 'ppcp-credit-card-gateway', array( FraudProtectionFeature::CHECKOUT ) )
		);
		$this->keep_create_order_decision( 'PP-123' );

		$supplied = $this->supply( 'blocks_checkout', array( 'paypal_order_id' => 'PP-123' ), 'ppcp-credit-card-gateway' );

		$this->assertInstanceOf( SuppliedDecision::class, $supplied );
		$this->assertSame( FraudDecision::Allow, $supplied->decision );
	}

	/**
	 * @testdox The setup-token request stands aside only when both checkout and add-payment-method support are declared.
	 *
	 * @dataProvider setup_token_declaration_provider
	 *
	 * @param string[] $features      Features the main PayPal gateway declares.
	 * @param bool     $expect_verify Whether the setup-token request is still verified.
	 */
	public function test_setup_token_request_needs_both_features( array $features, bool $expect_verify ): void {
		$this->register_payment_gateways( new FakeNativeGateway( 'ppcp-gateway', $features ) );
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->session_verifier
			->expects( $expect_verify ? $this->once() : $this->never() )
			->method( 'verify_session' )
			->willReturn( FraudDecision::Allow );

		$this->run_setup_token_request();
	}

	/** @return array<string, array{string[], bool}> */
	public function setup_token_declaration_provider(): array {
		return array(
			'checkout only'           => array( array( FraudProtectionFeature::CHECKOUT ), true ),
			'add payment method only' => array( array( FraudProtectionFeature::ADD_PAYMENT_METHOD ), true ),
			'both'                    => array( array( FraudProtectionFeature::CHECKOUT, FraudProtectionFeature::ADD_PAYMENT_METHOD ), false ),
		);
	}

	/**
	 * @testdox register() hooks verification and the exact PayPal render signals.
	 */
	public function test_register_hooks(): void {
		$this->assertNotFalse(
			has_action( 'woocommerce_paypal_payments_create_order_request_started', array( $this->sut, 'verify_and_block_create_order' ) ),
			'create_order_request_started action should be registered'
		);

		$this->assertSame( 10, has_filter( 'ppcp_request_args', array( $this->sut, 'verify_protected_paypal_request' ) ) );
		$this->assertNotFalse(
			has_action( 'woocommerce_paypal_payments_paypal_order_created', array( $this->sut, 'associate_paypal_order_with_verification' ) ),
			'paypal_order_created action should be registered'
		);
		$this->assertNotFalse(
			has_action( 'woocommerce_paypal_payments_woocommerce_order_created_from_cart', array( $this->sut, 'persist_session_id_to_wc_order' ) ),
			'woocommerce_order_created_from_cart action should be registered'
		);
	}

	/*
	|--------------------------------------------------------------------------
	| Create-order requests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox A create-order request is verified with its PayPal gateway, payment data, session ID and other fields.
	 */
	public function test_create_order_request_is_verified(): void {
		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with(
				'test-session-abc',
				PayPalCompat::ORDER_CREATION_SOURCE,
				0,
				array(
					SessionVerifier::SESSION_ID_FIELD => 'test-session-abc',
					'payment_method'                  => 'ppcp-credit-card-gateway',
					'payment_data'                    => array( 'card_number' => 'tokenized-value' ),
					'context'                         => 'checkout',
				)
			)
			->willReturn( FraudDecision::Allow );

		$this->sut->verify_and_block_create_order(
			array(
				SessionVerifier::SESSION_ID_FIELD => 'test-session-abc',
				'payment_method'                  => 'ppcp-credit-card-gateway',
				'payment_data'                    => array( 'card_number' => 'tokenized-value' ),
				'context'                         => 'checkout',
			)
		);
	}

	/**
	 * @testdox A create-order request without a PayPal payment method, as on product and cart pages, is verified with the main PayPal gateway.
	 *
	 * @dataProvider create_order_without_paypal_method_provider
	 *
	 * @param mixed $payment_method The request's payment method.
	 */
	public function test_create_order_without_paypal_method_uses_main_gateway( $payment_method ): void {
		$data = array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' );
		if ( null !== $payment_method ) {
			$data['payment_method'] = $payment_method;
		}

		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with( 'browser-session', PayPalCompat::ORDER_CREATION_SOURCE, 0, $this->callback( fn( array $request_data ): bool => 'ppcp-gateway' === $request_data['payment_method'] ) )
			->willReturn( FraudDecision::Allow );

		$this->sut->verify_and_block_create_order( $data );
	}

	/** @return array<string, array{mixed}> */
	public function create_order_without_paypal_method_provider(): array {
		return array(
			'missing'       => array( null ),
			'empty'         => array( '' ),
			'other gateway' => array( 'stripe' ),
			'not a string'  => array( array( 'ppcp-gateway' ) ),
		);
	}

	/**
	 * @testdox Create-order verification copies the top-level funding source into the payment data without changing the hook data.
	 *
	 * @dataProvider create_order_funding_source_provider
	 *
	 * @param array<string, mixed> $data                  Original create-order hook data.
	 * @param array<string, mixed> $expected_payment_data Expected payment data.
	 */
	public function test_create_order_funding_source_is_available_only_to_verification( array $data, array $expected_payment_data ): void {
		$original_data = $data;

		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with( '', PayPalCompat::ORDER_CREATION_SOURCE, 0, $this->callback( fn( array $request_data ): bool => $expected_payment_data === $request_data['payment_data'] ) )
			->willReturn( FraudDecision::Allow );

		$this->sut->verify_and_block_create_order( $data );

		$this->assertSame( $original_data, $data );
	}

	/**
	 * Create-order funding-source request shapes.
	 *
	 * @return array<string, array{array<string, mixed>, array<string, mixed>}>
	 */
	public function create_order_funding_source_provider(): array {
		return array(
			'creates payment data'            => array(
				array(
					'funding_source' => 'paypal',
					'context'        => 'product',
				),
				array( 'funding_source' => 'paypal' ),
			),
			'preserves other payment data'    => array(
				array(
					'funding_source' => 'venmo',
					'payment_data'   => array( 'gateway_token' => 'tokenized-value' ),
					'context'        => 'cart',
				),
				array(
					'gateway_token'  => 'tokenized-value',
					'funding_source' => 'venmo',
				),
			),
			'keeps nested funding source'     => array(
				array(
					'funding_source' => 'paypal',
					'payment_data'   => array( 'funding_source' => 'apple_pay' ),
				),
				array( 'funding_source' => 'apple_pay' ),
			),
			'replaces malformed payment data' => array(
				array(
					'funding_source' => 'googlepay',
					'payment_data'   => 'invalid',
				),
				array( 'funding_source' => 'googlepay' ),
			),
			'no funding source'               => array(
				array( 'context' => 'cart' ),
				array(),
			),
		);
	}

	/**
	 * @testdox Create-order verification passes on the reason the browser reports for a missing session ID.
	 *
	 * @dataProvider session_id_error_provider
	 *
	 * @param array   $data           Create-order data.
	 * @param ?string $expected_error The reason passed to verification, or null for none.
	 */
	public function test_create_order_passes_session_id_error( array $data, ?string $expected_error ): void {
		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with(
				'',
				PayPalCompat::ORDER_CREATION_SOURCE,
				0,
				$this->callback( fn( array $request_data ): bool => ( $request_data[ SessionIdError::FIELD ] ?? null ) === $expected_error )
			)
			->willReturn( FraudDecision::Allow );

		$this->sut->verify_and_block_create_order( $data );
	}

	/** @return array<string, array{array, ?string}> */
	public function session_id_error_provider(): array {
		return array(
			'reported reason'         => array(
				array(
					SessionVerifier::SESSION_ID_FIELD => '',
					SessionIdError::FIELD             => 'timeout',
				),
				'timeout',
			),
			'empty session ID'        => array( array( SessionVerifier::SESSION_ID_FIELD => '' ), null ),
			'nothing sent by browser' => array( array( 'context' => 'product' ), SessionIdError::NOT_SUBMITTED ),
		);
	}

	/**
	 * @testdox Create-order verification passes the submitted value to SessionVerifier unchanged.
	 *
	 * @dataProvider submitted_session_value_provider
	 *
	 * @param mixed $value Submitted value.
	 */
	public function test_create_order_passes_submitted_value_to_session_verifier( $value ): void {
		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with( $this->identicalTo( $value ), PayPalCompat::ORDER_CREATION_SOURCE, 0, $this->anything() )
			->willReturn( FraudDecision::Allow );

		$this->sut->verify_and_block_create_order( array( SessionVerifier::SESSION_ID_FIELD => $value ) );
	}

	/**
	 * @testdox Vault-order and setup-token verifications pass the submitted value to SessionVerifier unchanged.
	 *
	 * @dataProvider submitted_session_value_provider
	 *
	 * @param mixed $value Submitted value.
	 */
	public function test_protected_requests_pass_submitted_value_to_session_verifier( $value ): void {
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => $value ) );
		$this->session_verifier
			->expects( $this->exactly( 2 ) )
			->method( 'verify_session' )
			->with( $this->identicalTo( $value ), $this->anything(), 0, $this->anything() )
			->willReturn( FraudDecision::Allow );

		$this->run_vault_order_request();
		$this->run_setup_token_request();
	}

	/**
	 * Submitted session values.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function submitted_session_value_provider(): array {
		return array(
			'empty string'       => array( '' ),
			'invalid characters' => array( '.' ),
			'null'               => array( null ),
			'array'              => array( array( 'private' ) ),
		);
	}

	/**
	 * @testdox A create-order Block responds with the purchase message and keeps no decision.
	 */
	public function test_create_order_block_responds_and_keeps_nothing(): void {
		$this->session_verifier->method( 'verify_session' )->willReturn( FraudDecision::Block );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );
		$this->blocked_session_message
			->expects( $this->once() )
			->method( 'get_plaintext' )
			->with( MessageContext::Purchase );
		PayPalJsonResponseCapture::$enabled = true;

		try {
			$this->sut->verify_and_block_create_order( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
			$this->fail( 'Expected the Block response to terminate the request.' );
		} catch ( \WPDieException $e ) {
			unset( $e );
		}
		$this->sut->associate_paypal_order_with_verification( new FakePayPalOrder( 'PP-123' ) );

		$this->assertSame( 403, PayPalJsonResponseCapture::$status_code );
		$this->assertStringContainsString( 'unable to process this request', PayPalJsonResponseCapture::$data['message'] );
		$this->assertNull( WC()->session->get( self::REUSABLE_DECISIONS_KEY ) );
	}

	/**
	 * @testdox The decision of a create-order request is reused once by the checkout that completes its PayPal order.
	 *
	 * @dataProvider order_completion_source_provider
	 *
	 * @param string $source Verification source of the completing submission.
	 */
	public function test_create_order_decision_is_reused_once_by_completing_submission( string $source ): void {
		$this->keep_create_order_decision( 'PP-123' );

		$supplied = $this->supply( $source, array( 'paypal_order_id' => 'PP-123' ), 'ppcp-credit-card-gateway' );

		$this->assertInstanceOf( SuppliedDecision::class, $supplied );
		$this->assertSame( FraudDecision::Allow, $supplied->decision );
		$this->assertSame( 'response-session', $supplied->session_id_for_order );
		$this->assertFalse( $this->supply( $source, array( 'paypal_order_id' => 'PP-123' ) ), 'The decision is used up' );
	}

	/** @return array<string, array{string}> */
	public function order_completion_source_provider(): array {
		return array(
			'classic checkout' => array( 'shortcode_checkout' ),
			'block checkout'   => array( 'blocks_checkout' ),
			'pay for order'    => array( 'pay_for_order' ),
		);
	}

	/**
	 * @testdox The PayPal order in the WooCommerce session identifies a submission that names none.
	 */
	public function test_reference_falls_back_to_paypal_session_order(): void {
		$this->keep_create_order_decision( 'PP-123' );
		$this->set_paypal_session_order( 'PP-123' );

		$this->assertInstanceOf( SuppliedDecision::class, $this->supply( 'blocks_checkout', array() ) );
	}

	/**
	 * @testdox A submission that names another PayPal order is verified, even when the session holds the verified one.
	 */
	public function test_submitted_paypal_order_takes_precedence_over_session_order(): void {
		$this->keep_create_order_decision( 'PP-123' );
		$this->set_paypal_session_order( 'PP-123' );

		$this->assertFalse( $this->supply( 'blocks_checkout', array( 'paypal_order_id' => 'PP-OTHER' ) ) );
	}

	/**
	 * @testdox A submission without a PayPal order is verified.
	 */
	public function test_submission_without_paypal_order_is_verified(): void {
		$this->keep_create_order_decision( 'PP-123' );

		$this->assertFalse( $this->supply( 'blocks_checkout', array() ) );
	}

	/**
	 * @testdox A create-order decision is not reused by a submission that does not complete a purchase.
	 *
	 * @dataProvider non_completing_source_provider
	 *
	 * @param string $source Verification source of the submission.
	 */
	public function test_create_order_decision_is_not_reused_by_other_submissions( string $source ): void {
		$this->keep_create_order_decision( 'PP-123' );

		$this->assertFalse( $this->supply( $source, array( 'paypal_order_id' => 'PP-123' ) ) );
	}

	/** @return array<string, array{string}> */
	public function non_completing_source_provider(): array {
		return array(
			'add payment method'    => array( 'add_payment_method' ),
			'change payment method' => array( 'subscriptions_change_payment' ),
		);
	}

	/**
	 * @testdox Only the first PayPal order that a verified request creates keeps its decision.
	 */
	public function test_only_first_created_order_keeps_the_decision(): void {
		$this->keep_create_order_decision( 'PP-1' );
		$this->sut->associate_paypal_order_with_verification( new FakePayPalOrder( 'PP-2' ) );

		$this->assertFalse( $this->supply( 'blocks_checkout', array( 'paypal_order_id' => 'PP-2' ) ) );
		$this->assertInstanceOf( SuppliedDecision::class, $this->supply( 'blocks_checkout', array( 'paypal_order_id' => 'PP-1' ) ) );
	}

	/**
	 * @testdox A PayPal order created without a verification in the same request keeps no decision.
	 */
	public function test_order_without_verification_keeps_nothing(): void {
		$this->sut->associate_paypal_order_with_verification( new FakePayPalOrder( 'PP-123' ) );

		$this->assertNull( WC()->session->get( self::REUSABLE_DECISIONS_KEY ) );
	}

	/**
	 * @testdox A verification that resolved no session ID keeps no decision.
	 */
	public function test_verification_without_session_id_keeps_nothing(): void {
		$this->session_verifier->method( 'verify_session' )->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( '' );

		$this->sut->verify_and_block_create_order( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->sut->associate_paypal_order_with_verification( new FakePayPalOrder( 'PP-123' ) );

		$this->assertFalse( $this->supply( 'blocks_checkout', array( 'paypal_order_id' => 'PP-123' ) ) );
	}

	/**
	 * @testdox A create-order or vault-order request whose browser sent no usable session ID keeps no decision.
	 *
	 * @dataProvider unusable_submitted_session_id_provider
	 *
	 * @param array $data Request data without a usable session ID.
	 */
	public function test_request_without_usable_submitted_session_id_keeps_nothing( array $data ): void {
		$this->session_verifier->method( 'verify_session' )->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );
		$this->configure_paypal_request_data( $data );

		$this->sut->verify_and_block_create_order( $data );
		$this->sut->associate_paypal_order_with_verification( new FakePayPalOrder( 'PP-ORDER' ) );
		// Checked before the vault-order verification, which would discard a kept decision.
		$this->assertFalse( $this->supply( 'blocks_checkout', array( 'paypal_order_id' => 'PP-ORDER' ) ) );

		$this->run_vault_order_request();
		$this->sut->associate_paypal_order_with_verification( new FakePayPalOrder( 'PP-VAULT' ) );

		$this->assertFalse( $this->supply( 'blocks_checkout', array( 'paypal_order_id' => 'PP-VAULT' ) ) );
	}

	/** @return array<string, array{array}> */
	public function unusable_submitted_session_id_provider(): array {
		return array(
			'missing'            => array( array() ),
			'empty'              => array( array( SessionVerifier::SESSION_ID_FIELD => '' ) ),
			'invalid characters' => array( array( SessionVerifier::SESSION_ID_FIELD => '.' ) ),
			'null'               => array( array( SessionVerifier::SESSION_ID_FIELD => null ) ),
		);
	}

	/**
	 * @testdox A new create-order verification replaces the decision kept for an earlier PayPal order, even when it keeps none.
	 *
	 * @dataProvider replacing_verification_provider
	 *
	 * @param FraudDecision $decision The decision of the new verification.
	 * @param array         $data     The new create-order request data.
	 */
	public function test_new_verification_replaces_the_kept_decision( FraudDecision $decision, array $data ): void {
		$this->keep_create_order_decision( 'PP-1' );
		$session_verifier = $this->createMock( SessionVerifier::class );
		$session_verifier->method( 'verify_session' )->willReturn( $decision );
		$session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );
		$this->gateway_request_verifier->init( $session_verifier, new SessionIdNormalizer(), wc_get_container()->get( LegacyProxy::class ), new GatewayNativeSupport() );
		PayPalJsonResponseCapture::$enabled = true;

		try {
			$this->sut->verify_and_block_create_order( $data );
		} catch ( \WPDieException $e ) {
			unset( $e );
		}

		$this->assertFalse( $this->supply( 'blocks_checkout', array( 'paypal_order_id' => 'PP-1' ) ) );
	}

	/**
	 * @testdox A create-order or vault-order verification replaces the decision kept for an earlier setup token.
	 *
	 * @dataProvider order_request_provider
	 *
	 * @param string $request The kind of order request.
	 */
	public function test_order_verification_replaces_the_setup_token_decision( string $request ): void {
		$this->keep_setup_token_decision( 'PAY-1' );
		$this->set_guest_free_trial_token( 'PAY-1' );

		if ( 'create order' === $request ) {
			$this->sut->verify_and_block_create_order( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		} else {
			$this->run_vault_order_request();
		}

		$this->assertFalse( $this->supply( 'blocks_checkout', array() ) );
	}

	/** @return array<string, array{string}> */
	public function order_request_provider(): array {
		return array(
			'create order' => array( 'create order' ),
			'vault order'  => array( 'vault order' ),
		);
	}

	/**
	 * @testdox A setup-token verification replaces the decision kept for an earlier PayPal order.
	 */
	public function test_setup_token_verification_replaces_the_order_decision(): void {
		$this->keep_create_order_decision( 'PP-123' );
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );

		$this->run_setup_token_request();

		$this->assertFalse( $this->supply( 'blocks_checkout', array( 'paypal_order_id' => 'PP-123' ) ) );
	}

	/** @return array<string, array{FraudDecision, array}> */
	public function replacing_verification_provider(): array {
		return array(
			'Allow, until its PayPal order exists' => array( FraudDecision::Allow, array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) ),
			'Allow without a session ID'           => array( FraudDecision::Allow, array() ),
			'Block'                                => array( FraudDecision::Block, array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) ),
		);
	}

	/**
	 * @testdox A PayPal order whose ID can't be read keeps no decision, and the failure is logged.
	 */
	public function test_unreadable_order_id_keeps_nothing(): void {
		$this->session_verifier->method( 'verify_session' )->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );

		$this->sut->verify_and_block_create_order( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->sut->associate_paypal_order_with_verification( new ThrowingPayPalOrder() );

		$this->assertNull( WC()->session->get( self::REUSABLE_DECISIONS_KEY ) );
		$this->assertLogged(
			'warning',
			'Reading the PayPal order ID threw',
			array(
				'hook'              => 'woocommerce_paypal_payments_paypal_order_created',
				'exception_class'   => 'RuntimeException',
				'exception_message' => 'id() is unavailable',
			)
		);
	}

	/*
	|--------------------------------------------------------------------------
	| Orders that PayPal Payments creates and pays itself
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox An order that PayPal Payments creates from the cart gets the session ID of its PayPal order's verification, and the decision stays kept.
	 */
	public function test_order_created_from_cart_gets_session_id_of_its_verification(): void {
		$this->keep_create_order_decision( 'PP-123' );
		$this->set_paypal_session_order( 'PP-123' );
		$order = \WC_Helper_Order::create_order();
		$this->session_verifier
			->expects( $this->once() )
			->method( 'persist_verified_session_id_to_order' )
			->with( 'response-session', $order );

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Test invokes the hook.
		do_action( 'woocommerce_paypal_payments_woocommerce_order_created_from_cart', $order );

		$this->assertInstanceOf( SuppliedDecision::class, $this->supply( 'pay_for_order', array( 'paypal_order_id' => 'PP-123' ) ) );
	}

	/**
	 * @testdox An order that PayPal Payments creates from the cart with another PayPal gateway gets the session ID of its PayPal order's verification.
	 */
	public function test_order_created_from_cart_with_another_paypal_gateway_gets_session_id(): void {
		$this->keep_create_order_decision( 'PP-123' );
		$this->set_paypal_session_order( 'PP-123' );
		$order = \WC_Helper_Order::create_order();
		$order->set_payment_method( 'ppcp-credit-card-gateway' );
		$this->session_verifier
			->expects( $this->once() )
			->method( 'persist_verified_session_id_to_order' )
			->with( 'response-session', $order );

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Test invokes the hook.
		do_action( 'woocommerce_paypal_payments_woocommerce_order_created_from_cart', $order );
	}

	/**
	 * @testdox An order created from the cart for another PayPal order gets no session ID.
	 *
	 * @dataProvider unmatched_session_order_provider
	 *
	 * @param ?string $session_order_id The PayPal order in the WooCommerce session, or null for none.
	 */
	public function test_order_created_from_cart_for_another_paypal_order_gets_nothing( ?string $session_order_id ): void {
		$this->keep_create_order_decision( 'PP-123' );
		if ( null !== $session_order_id ) {
			$this->set_paypal_session_order( $session_order_id );
		}
		$this->session_verifier->expects( $this->never() )->method( 'persist_verified_session_id_to_order' );

		$this->sut->persist_session_id_to_wc_order( \WC_Helper_Order::create_order() );
	}

	/**
	 * @testdox An order created from the cart is paid even when reading PayPal's session throws.
	 */
	public function test_order_created_from_cart_survives_a_session_read_failure(): void {
		$order   = \WC_Helper_Order::create_order();
		$session = $this->createMock( \WC_Session_Handler::class );
		$session->method( 'get' )->willThrowException( new \RuntimeException( 'Session unavailable' ) );
		WC()->session = $session;
		$this->session_verifier->expects( $this->never() )->method( 'persist_verified_session_id_to_order' );

		$this->sut->persist_session_id_to_wc_order( $order );

		$this->assertLogged(
			'warning',
			'Reading the PayPal order of a Pay Now order failed',
			array(
				'hook'            => 'woocommerce_paypal_payments_woocommerce_order_created_from_cart',
				'exception_class' => \RuntimeException::class,
			),
			true
		);
	}

	/** @return array<string, array{?string}> */
	public function unmatched_session_order_provider(): array {
		return array(
			'another order' => array( 'PP-OTHER' ),
			'no order'      => array( null ),
		);
	}

	/*
	|--------------------------------------------------------------------------
	| Protected PayPal transport requests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox Only the exact protected action, method, and PayPal path verify.
	 *
	 * @dataProvider protected_request_gate_provider
	 * @param string $action   Test value.
	 * @param string $method   Test value.
	 * @param string $path     Test value.
	 * @param bool   $expected Test value.
	 */
	public function test_protected_request_gates( string $action, string $method, string $path, bool $expected ): void {
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->session_verifier
			->expects( $expected ? $this->once() : $this->never() )
			->method( 'verify_session' )
			->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );

		$result = $this->run_protected_request(
			$action,
			array(
				'method' => $method,
				'body'   => '{}',
			),
			$path
		);

		$this->assertSame(
			array(
				'method' => $method,
				'body'   => '{}',
			),
			$result
		);
	}

	/** @return array<string, array{string, string, string, bool}> */
	public function protected_request_gate_provider(): array {
		return array(
			'setup'        => array( 'wc_ajax_ppc-create-setup-token', 'POST', '/v3/vault/setup-tokens', true ),
			'vault'        => array( 'wc_ajax_ppc-vault-create-order', 'POST', '/v2/checkout/orders', true ),
			'wrong action' => array( 'wc_ajax_ppc-create-order', 'POST', '/v3/vault/setup-tokens', false ),
			'wrong method' => array( 'wc_ajax_ppc-create-setup-token', 'GET', '/v3/vault/setup-tokens', false ),
			'wrong path'   => array( 'wc_ajax_ppc-vault-create-order', 'POST', '/v2/checkout/orders/PP-1', false ),
		);
	}

	/**
	 * @testdox A vault-order request is verified with the main PayPal gateway and the session ID, payment data and other fields from PayPal's request data.
	 */
	public function test_vault_order_request_is_verified(): void {
		$this->configure_paypal_request_data(
			array(
				SessionVerifier::SESSION_ID_FIELD => 'browser-session',
				'payment_data'                    => array( 'funding_source' => 'paypal' ),
				'payment_method'                  => 'ppcp-credit-card-gateway',
			)
		);
		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with(
				'browser-session',
				PayPalCompat::VAULT_ORDER_CREATION_SOURCE,
				0,
				array(
					SessionVerifier::SESSION_ID_FIELD => 'browser-session',
					'payment_method'                  => 'ppcp-gateway',
					'payment_data'                    => array( 'funding_source' => 'paypal' ),
					'validated_nonce'                 => 'ppc-vault-create-order',
				)
			)
			->willReturn( FraudDecision::Allow );

		$this->run_vault_order_request();
	}

	/**
	 * @testdox The decision of a vault-order request is reused by the checkout or the change-payment-method submission that completes its PayPal order.
	 *
	 * @dataProvider vault_order_completion_source_provider
	 *
	 * @param string $source Verification source of the completing submission.
	 */
	public function test_vault_order_decision_is_reused_by_completing_submission( string $source ): void {
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->session_verifier->method( 'verify_session' )->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );

		$this->run_vault_order_request();
		$this->sut->associate_paypal_order_with_verification( new FakePayPalOrder( 'PP-VAULT' ) );

		$supplied = $this->supply( $source, array( 'paypal_order_id' => 'PP-VAULT' ) );
		$this->assertInstanceOf( SuppliedDecision::class, $supplied );
		$this->assertSame( 'response-session', $supplied->session_id_for_order );
	}

	/** @return array<string, array{string}> */
	public function vault_order_completion_source_provider(): array {
		return array(
			'checkout'              => array( 'blocks_checkout' ),
			'change payment method' => array( 'subscriptions_change_payment' ),
		);
	}

	/**
	 * @testdox Protected routes return the correct plaintext message on Block.
	 *
	 * @dataProvider protected_request_block_provider
	 * @param string         $action  Test value.
	 * @param string         $path    Test value.
	 * @param MessageContext $context Test value.
	 */
	public function test_protected_request_blocks_before_transport( string $action, string $path, MessageContext $context ): void {
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->session_verifier->method( 'verify_session' )->willReturn( FraudDecision::Block );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );
		$this->blocked_session_message
			->expects( $this->once() )
			->method( 'get_plaintext' )
			->with( $context );
		PayPalJsonResponseCapture::$enabled = true;

		try {
			$this->run_protected_request( $action, array( 'method' => 'POST' ), $path );
			$this->fail( 'Expected the Block response to terminate the request.' );
		} catch ( \WPDieException $e ) {
			unset( $e );
		}

		$this->assertSame( 403, PayPalJsonResponseCapture::$status_code );
		$this->assertIsArray( PayPalJsonResponseCapture::$data );
		$this->assertStringContainsString( 'unable to process this request', PayPalJsonResponseCapture::$data['message'] );
	}

	/** @return array<string, array{string, string, MessageContext}> */
	public function protected_request_block_provider(): array {
		return array(
			'setup token' => array( 'wc_ajax_ppc-create-setup-token', '/v3/vault/setup-tokens', MessageContext::Generic ),
			'vault order' => array( 'wc_ajax_ppc-vault-create-order', '/v2/checkout/orders', MessageContext::Purchase ),
		);
	}

	/**
	 * @testdox PayPal RequestData failures verify without a submitted session ID and keep nothing.
	 *
	 * @dataProvider request_data_failure_provider
	 * @param string $failure              Test value.
	 * @param string $action               Test value.
	 * @param string $path                 Test value.
	 * @param string $source               Test value.
	 * @param array  $expected_request_data Request data passed to verification.
	 * @param string $exception_message    Test value.
	 */
	public function test_request_data_failure_verifies_without_session_id( string $failure, string $action, string $path, string $source, array $expected_request_data, string $exception_message ): void {
		$this->set_eligible_setup_cart();
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ), $failure );
		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with( '', $source, 0, $expected_request_data )
			->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );

		$this->run_protected_request( $action, array( 'method' => 'POST' ), $path );
		$this->sut->associate_paypal_order_with_verification( new FakePayPalOrder( 'PP-123' ) );
		$this->run_paypal_response( 'wc_ajax_ppc-create-setup-token', '/v3/vault/setup-tokens', self::vault_token_response( 'SETUP-1' ) );

		$this->assertNull( WC()->session->get( self::REUSABLE_DECISIONS_KEY ) );
		$this->assertLogged(
			'warning',
			'Reading protected PayPal request data failed',
			array(
				'hook'              => 'ppcp_request_args',
				'exception_message' => $exception_message,
			)
		);
	}

	/** @return array<string, array{string, string, string, string, array, string}> */
	public function request_data_failure_provider(): array {
		$request_data = array(
			'payment_method' => 'ppcp-gateway',
			'payment_data'   => array(),
		);
		$setup        = array( 'wc_ajax_ppc-create-setup-token', '/v3/vault/setup-tokens', PayPalCompat::SETUP_TOKEN_CREATION_SOURCE, $request_data );
		$vault        = array( 'wc_ajax_ppc-vault-create-order', '/v2/checkout/orders', PayPalCompat::VAULT_ORDER_CREATION_SOURCE, $request_data );

		return array(
			'setup container'            => array_merge( array( 'container' ), $setup, array( 'container unavailable' ) ),
			'setup incompatible service' => array_merge( array( 'service' ), $setup, array( 'PayPal request data is incompatible.' ) ),
			'setup read or nonce'        => array_merge( array( 'read' ), $setup, array( 'invalid request' ) ),
			'vault container'            => array_merge( array( 'container' ), $vault, array( 'container unavailable' ) ),
			'vault incompatible service' => array_merge( array( 'service' ), $vault, array( 'PayPal request data is incompatible.' ) ),
			'vault read or nonce'        => array_merge( array( 'read' ), $vault, array( 'invalid request' ) ),
		);
	}

	/**
	 * @testdox Missing PayPal classes verify without a submitted session ID.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_missing_paypal_classes_verify_without_session_id(): void {
		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with(
				'',
				PayPalCompat::SETUP_TOKEN_CREATION_SOURCE,
				0,
				array(
					'payment_method' => 'ppcp-gateway',
					'payment_data'   => array(),
				)
			)
			->willReturn( FraudDecision::Allow );

		$this->run_setup_token_request();
	}

	/** @testdox Mixed PayPal filter inputs pass through without verification. */
	public function test_protected_request_preserves_mixed_filter_inputs(): void {
		$this->session_verifier->expects( $this->never() )->method( 'verify_session' );

		$this->assertSame( 'invalid', $this->sut->verify_protected_paypal_request( 'invalid', array() ) );
	}

	/*
	|--------------------------------------------------------------------------
	| Setup-token requests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox A setup-token request is verified with PayPal's request data, the PayPal gateway it names and its payment data.
	 */
	public function test_setup_token_request_is_verified(): void {
		$this->set_eligible_setup_cart();
		$data = array(
			SessionVerifier::SESSION_ID_FIELD => 'browser-session',
			'payment_method'                  => 'ppcp-credit-card-gateway',
		);
		$this->configure_paypal_request_data( $data );
		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with(
				'browser-session',
				PayPalCompat::SETUP_TOKEN_CREATION_SOURCE,
				0,
				$data + array(
					'validated_nonce' => 'ppc-create-setup-token',
					'payment_data'    => array(),
				)
			)
			->willReturn( FraudDecision::Allow );

		$this->run_setup_token_request();
	}

	/**
	 * @testdox The checkout that completes a free trial reuses the setup-token decision once, through the payment token PayPal exchanged the setup token for.
	 *
	 * @dataProvider free_trial_completion_provider
	 *
	 * @param string $source          Source of the checkout.
	 * @param string $exchange_action The PayPal Payments action that exchanges the setup token.
	 * @param string $token_kind      How PayPal Payments keeps the payment token for the checkout.
	 * @param string $gateway_id      The gateway that completes the free trial with that token.
	 * @param array  $payment_data    Payment data of the checkout.
	 */
	public function test_setup_token_decision_is_reused_once_by_the_free_trial_checkout( string $source, string $exchange_action, string $token_kind, string $gateway_id, array $payment_data = array() ): void {
		$this->keep_setup_token_decision( 'PAY-1', $exchange_action );
		$this->set_free_trial_token( $token_kind, 'PAY-1' );

		$supplied = $this->supply( $source, $payment_data, $gateway_id );

		$this->assertInstanceOf( SuppliedDecision::class, $supplied );
		$this->assertSame( FraudDecision::Allow, $supplied->decision );
		$this->assertSame( 'response-session', $supplied->session_id_for_order );
		$this->assertFalse( $this->supply( $source, $payment_data, $gateway_id ), 'The decision is used up' );
	}

	/** @return array<string, array{0: string, 1: string, 2: string, 3: string, 4?: array}> */
	public function free_trial_completion_provider(): array {
		return array(
			'guest PayPal account, Checkout block'   => array( 'blocks_checkout', 'wc_ajax_ppc-update-customer-id', 'guest', 'ppcp-gateway' ),
			'guest PayPal account, classic checkout' => array( 'shortcode_checkout', 'wc_ajax_ppc-update-customer-id', 'guest', 'ppcp-gateway' ),
			'guest PayPal account, new method'       => array(
				'shortcode_checkout',
				'wc_ajax_ppc-update-customer-id',
				'guest',
				'ppcp-gateway',
				array(
					'wc-ppcp-gateway-payment-token' => 'new',
					'ppcp-funding-source'           => 'paypal',
				),
			),
			'guest card, Checkout block'             => array( 'blocks_checkout', 'wc_ajax_ppc-update-customer-id', 'guest card', 'ppcp-credit-card-gateway' ),
			'logged-in card, Checkout block'         => array( 'blocks_checkout', 'wc_ajax_ppc-create-payment-token', 'card', 'ppcp-credit-card-gateway' ),
			'logged-in card, classic checkout'       => array( 'shortcode_checkout', 'wc_ajax_ppc-create-payment-token', 'card', 'ppcp-credit-card-gateway' ),
		);
	}

	/**
	 * @testdox A setup-token decision is not reused by a checkout whose gateway completes the free trial without the staged payment token.
	 *
	 * @dataProvider other_free_trial_completion_provider
	 *
	 * @param string $token_kind   How PayPal Payments keeps the payment token.
	 * @param string $gateway_id   The gateway of the checkout.
	 * @param array  $payment_data Payment data of the checkout.
	 */
	public function test_setup_token_decision_is_not_reused_by_another_completion( string $token_kind, string $gateway_id, array $payment_data = array() ): void {
		$this->keep_setup_token_decision( 'PAY-1' );
		$this->set_free_trial_token( $token_kind, 'PAY-1' );

		$this->assertFalse( $this->supply( 'blocks_checkout', $payment_data, $gateway_id ) );
	}

	/** @return array<string, array{0: string, 1: string, 2?: array}> */
	public function other_free_trial_completion_provider(): array {
		return array(
			'staged card, main gateway'                => array( 'card', 'ppcp-gateway' ),
			'guest card, main gateway'                 => array( 'guest card', 'ppcp-gateway' ),
			'guest PayPal account, card gateway'       => array( 'guest', 'ppcp-credit-card-gateway' ),
			'guest PayPal account, saved method'       => array( 'guest', 'ppcp-gateway', array( 'wc-ppcp-gateway-payment-token' => '12' ) ),
			'guest PayPal account, card funding'       => array( 'guest', 'ppcp-gateway', array( 'ppcp-funding-source' => 'card' ) ),
			'guest PayPal account, card funding field' => array( 'guest', 'ppcp-gateway', array( 'funding_source' => 'card' ) ),
			'guest PayPal account, another gateway'    => array( 'guest', 'ppcp-axo-gateway' ),
			'guest card, another gateway'              => array( 'guest card', 'ppcp-axo-gateway' ),
			'staged card, another gateway'             => array( 'card', 'ppcp-axo-gateway' ),
			'another customer\'s staged card'          => array( 'another customer card', 'ppcp-credit-card-gateway' ),
		);
	}

	/**
	 * @testdox A setup-token decision is not reused without the free trial's payment token, as for a logged-in customer's PayPal account, or with another one.
	 *
	 * @dataProvider missing_free_trial_token_provider
	 *
	 * @param ?string $session_token The payment token in the WooCommerce session, or null for none.
	 */
	public function test_setup_token_decision_needs_the_payment_token( ?string $session_token ): void {
		$this->keep_setup_token_decision( 'PAY-1' );
		if ( null !== $session_token ) {
			$this->set_guest_free_trial_token( $session_token );
		}

		$this->assertFalse( $this->supply( 'blocks_checkout', array() ) );
	}

	/** @return array<string, array{?string}> */
	public function missing_free_trial_token_provider(): array {
		return array(
			'no token'      => array( null ),
			'another token' => array( 'PAY-OTHER' ),
		);
	}

	/**
	 * @testdox A setup-token decision is not reused for a payment token whose exchange wasn't seen.
	 */
	public function test_setup_token_decision_is_not_reused_without_the_exchange(): void {
		$this->verify_setup_token_request_and_create_token( 'SETUP-1' );
		$this->set_guest_free_trial_token( 'PAY-1' );

		$this->assertFalse( $this->supply( 'blocks_checkout', array() ) );
	}

	/**
	 * @testdox A setup-token decision is not reused by submissions that don't complete a free trial.
	 *
	 * @dataProvider non_free_trial_source_provider
	 *
	 * @param string $source Source of the submission.
	 */
	public function test_setup_token_decision_is_not_reused_by_other_submissions( string $source ): void {
		$this->keep_setup_token_decision( 'PAY-1' );
		$this->set_guest_free_trial_token( 'PAY-1' );

		$this->assertFalse( $this->supply( $source, array() ) );
	}

	/** @return array<string, array{string}> */
	public function non_free_trial_source_provider(): array {
		return array(
			'Pay for order'         => array( 'pay_for_order' ),
			'add payment method'    => array( 'add_payment_method' ),
			'change payment method' => array( 'subscriptions_change_payment' ),
		);
	}

	/**
	 * @testdox A setup-token decision is not reused once the cart is no longer a free trial that PayPal Payments completes with the payment token.
	 *
	 * @dataProvider not_free_trial_cart_provider
	 *
	 * @param string $total         The cart total.
	 * @param bool   $is_empty      Whether the cart is empty.
	 * @param bool   $needs_payment Whether the cart needs payment.
	 * @param mixed  $plan          The PayPal subscription plan of the cart's product.
	 */
	public function test_setup_token_decision_is_not_reused_outside_a_free_trial( string $total, bool $is_empty, bool $needs_payment, $plan ): void {
		$this->keep_setup_token_decision( 'PAY-1' );
		$this->set_guest_free_trial_token( 'PAY-1' );
		$this->set_setup_cart( $total, $is_empty, $needs_payment, $plan );

		$this->assertFalse( $this->supply( 'blocks_checkout', array() ) );
	}

	/**
	 * @testdox A setup-token request keeps no decision when the cart is not a free trial that PayPal Payments completes with the payment token.
	 *
	 * @dataProvider not_free_trial_cart_provider
	 *
	 * @param string $total         The cart total.
	 * @param bool   $is_empty      Whether the cart is empty.
	 * @param bool   $needs_payment Whether the cart needs payment.
	 * @param mixed  $plan          The PayPal subscription plan of the cart's product.
	 */
	public function test_setup_token_request_keeps_nothing_outside_a_free_trial( string $total, bool $is_empty, bool $needs_payment, $plan ): void {
		$this->set_setup_cart( $total, $is_empty, $needs_payment, $plan );
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->session_verifier->method( 'verify_session' )->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );

		$this->run_setup_token_request();
		$this->run_paypal_response( 'wc_ajax_ppc-create-setup-token', '/v3/vault/setup-tokens', self::vault_token_response( 'SETUP-1' ) );

		$this->assertNull( WC()->session->get( self::REUSABLE_DECISIONS_KEY ) );
	}

	/** @return array<string, array{string, bool, bool, mixed}> */
	public function not_free_trial_cart_provider(): array {
		return array(
			'positive total'             => array( '10', false, true, '' ),
			'non-numeric total'          => array( 'free', false, true, '' ),
			'empty cart'                 => array( '0', true, true, '' ),
			'payment not needed'         => array( '0', false, false, '' ),
			'scalar PayPal-managed plan' => array( '0', false, true, 'plan-id' ),
			'array PayPal-managed plan'  => array( '0', false, true, array( 'plan-id' ) ),
		);
	}

	/**
	 * @testdox A setup-token decision is kept for a free trial whose cart needs payment only once its totals are calculated.
	 */
	public function test_setup_token_cart_totals_are_calculated_before_checking_payment(): void {
		$totals_calculated = false;
		$cart              = $this->getMockBuilder( \WC_Cart::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'is_empty', 'get_total', 'needs_payment', 'get_cart', 'get_cart_hash', 'calculate_totals' ) )
			->getMock();
		$cart->method( 'is_empty' )->willReturn( false );
		$cart->method( 'get_total' )->willReturn( '0' );
		$cart->method( 'needs_payment' )->willReturnCallback(
			static function () use ( &$totals_calculated ): bool {
				return $totals_calculated;
			}
		);
		$cart->method( 'get_cart' )->willReturn( array() );
		$cart->method( 'get_cart_hash' )->willReturn( 'cart-hash' );
		$cart->expects( $this->once() )->method( 'calculate_totals' )->willReturnCallback(
			static function () use ( &$totals_calculated ): void {
				$totals_calculated = true;
			}
		);
		WC()->cart = $cart;
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->session_verifier->method( 'verify_session' )->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );

		$this->run_setup_token_request();
		$this->run_paypal_response( 'wc_ajax_ppc-create-setup-token', '/v3/vault/setup-tokens', self::vault_token_response( 'SETUP-1' ) );
		$this->exchange_setup_token( 'SETUP-1', 'PAY-1' );
		$this->set_guest_free_trial_token( 'PAY-1' );

		$this->assertInstanceOf( SuppliedDecision::class, $this->supply( 'blocks_checkout', array() ) );
	}

	/**
	 * @testdox A setup-token request keeps no decision without a usable session ID, or on a Block, which responds with the generic message.
	 *
	 * @dataProvider unkept_setup_token_provider
	 *
	 * @param array         $data     PayPal's request data.
	 * @param FraudDecision $decision The verification's decision.
	 */
	public function test_setup_token_request_keeps_nothing( array $data, FraudDecision $decision ): void {
		$this->set_eligible_setup_cart();
		$this->configure_paypal_request_data( $data );
		$this->session_verifier->method( 'verify_session' )->willReturn( $decision );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );
		$this->blocked_session_message
			->expects( FraudDecision::Block === $decision ? $this->once() : $this->never() )
			->method( 'get_plaintext' )
			->with( MessageContext::Generic );
		PayPalJsonResponseCapture::$enabled = true;

		try {
			$this->run_setup_token_request();
		} catch ( \WPDieException $e ) {
			unset( $e );
		}
		$this->run_paypal_response( 'wc_ajax_ppc-create-setup-token', '/v3/vault/setup-tokens', self::vault_token_response( 'SETUP-1' ) );

		$this->assertNull( WC()->session->get( self::REUSABLE_DECISIONS_KEY ) );
		$this->assertSame( FraudDecision::Block === $decision ? 403 : null, PayPalJsonResponseCapture::$status_code );
	}

	/** @return array<string, array{array, FraudDecision}> */
	public function unkept_setup_token_provider(): array {
		return array(
			'no session ID'        => array( array(), FraudDecision::Allow ),
			'empty session ID'     => array( array( SessionVerifier::SESSION_ID_FIELD => '' ), FraudDecision::Allow ),
			'malformed session ID' => array( array( SessionVerifier::SESSION_ID_FIELD => array( 'invalid' ) ), FraudDecision::Allow ),
			'Block'                => array( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ), FraudDecision::Block ),
		);
	}

	/**
	 * @testdox A setup-token decision is kept with the setup token of a response that PayPal Payments retries after a failure.
	 */
	public function test_setup_token_decision_waits_for_a_response_with_a_token(): void {
		$this->verify_setup_token_request();

		$this->run_paypal_response( 'wc_ajax_ppc-create-setup-token', '/v3/vault/setup-tokens', self::vault_token_response( '', 401 ) );
		$this->run_paypal_response( 'wc_ajax_ppc-create-setup-token', '/v3/vault/setup-tokens', self::vault_token_response( 'SETUP-1' ) );
		$this->exchange_setup_token( 'SETUP-1', 'PAY-1' );
		$this->set_guest_free_trial_token( 'PAY-1' );

		$this->assertInstanceOf( SuppliedDecision::class, $this->supply( 'blocks_checkout', array() ) );
	}

	/**
	 * @testdox PayPal responses outside the setup-token and exchange requests, or for another setup token, leave the decision where it is.
	 *
	 * @dataProvider unrelated_vault_response_provider
	 *
	 * @param string $action The PayPal Payments action that is running.
	 * @param string $path   The PayPal API path.
	 * @param array  $args   The request arguments.
	 */
	public function test_unrelated_paypal_responses_are_ignored( string $action, string $path, array $args ): void {
		$this->keep_setup_token_decision( 'PAY-1' );
		$this->set_guest_free_trial_token( 'PAY-1' );

		$response = self::vault_token_response( 'PAY-2' );
		$this->assertSame( $response, $this->run_paypal_response( $action, $path, $response, $args ) );

		$this->assertInstanceOf( SuppliedDecision::class, $this->supply( 'blocks_checkout', array() ) );
	}

	/**
	 * @testdox PayPal responses before the exchange, outside the exchange of the setup token, leave the decision with the setup token.
	 *
	 * @dataProvider unrelated_vault_response_before_exchange_provider
	 *
	 * @param string $action The PayPal Payments action that is running.
	 * @param string $path   The PayPal API path.
	 * @param array  $args   The request arguments.
	 */
	public function test_unrelated_paypal_responses_before_the_exchange_are_ignored( string $action, string $path, array $args ): void {
		$this->verify_setup_token_request_and_create_token( 'SETUP-1' );

		$this->run_paypal_response( $action, $path, self::vault_token_response( 'PAY-2' ), $args );
		$this->exchange_setup_token( 'SETUP-1', 'PAY-1' );
		$this->set_guest_free_trial_token( 'PAY-1' );

		$this->assertInstanceOf( SuppliedDecision::class, $this->supply( 'blocks_checkout', array() ) );
	}

	/** @return array<string, array{string, string, array}> */
	public function unrelated_vault_response_before_exchange_provider(): array {
		return self::unrelated_vault_responses( 'SETUP-1' );
	}

	/** @return array<string, array{string, string, array}> */
	public function unrelated_vault_response_provider(): array {
		return self::unrelated_vault_responses( 'PAY-1' );
	}

	/**
	 * Build PayPal responses that must not move a kept decision.
	 *
	 * @param string $kept_reference The reference the decision is kept with, which the requests name.
	 * @return array<string, array{string, string, array}>
	 */
	private static function unrelated_vault_responses( string $kept_reference ): array {
		$exchange = self::exchange_request_args( $kept_reference );

		return array(
			'exchange of another setup token' => array( 'wc_ajax_ppc-update-customer-id', '/v3/vault/payment-tokens', self::exchange_request_args( 'SETUP-OTHER' ) ),
			'another action'                  => array( 'wc_ajax_ppc-create-order', '/v3/vault/payment-tokens', $exchange ),
			'another path'                    => array( 'wc_ajax_ppc-update-customer-id', '/v2/checkout/orders', $exchange ),
			'not a POST'                      => array( 'wc_ajax_ppc-update-customer-id', '/v3/vault/payment-tokens', array( 'method' => 'GET' ) + $exchange ),
			'unreadable request body'         => array(
				'wc_ajax_ppc-update-customer-id',
				'/v3/vault/payment-tokens',
				array(
					'method' => 'POST',
					'body'   => '{',
				),
			),
		);
	}

	/**
	 * @testdox A setup-token decision is not moved by a failed exchange.
	 */
	public function test_failed_exchange_does_not_move_the_decision(): void {
		$this->verify_setup_token_request_and_create_token( 'SETUP-1' );
		$this->run_paypal_response( 'wc_ajax_ppc-update-customer-id', '/v3/vault/payment-tokens', self::vault_token_response( 'PAY-1', 422 ), self::exchange_request_args( 'SETUP-1' ) );
		$this->set_guest_free_trial_token( 'PAY-1' );

		$this->assertFalse( $this->supply( 'blocks_checkout', array() ) );
	}

	/**
	 * @testdox Mixed http_response filter inputs pass through.
	 */
	public function test_mixed_http_response_inputs_pass_through(): void {
		$this->assertSame( 'invalid', $this->sut->keep_setup_token_decision( 'invalid', array(), 'https://api-m.paypal.com/v3/vault/setup-tokens' ) );
		$this->assertSame( array( 'response' ), $this->sut->keep_setup_token_decision( array( 'response' ) ), 'A call without the request arguments and URL passes the response through' );
	}

	/**
	 * @testdox A free-trial exchange that moves no setup-token decision is logged locally.
	 *
	 * @dataProvider unmoved_exchange_provider
	 *
	 * @param string $payment_token_id The payment token PayPal returns, or an empty string for a failed exchange.
	 * @param array  $args             The exchange request arguments.
	 */
	public function test_unmoved_free_trial_exchange_is_logged( string $payment_token_id, array $args ): void {
		$this->verify_setup_token_request_and_create_token( 'SETUP-1' );

		$this->run_paypal_response( 'wc_ajax_ppc-update-customer-id', '/v3/vault/payment-tokens', self::vault_token_response( $payment_token_id, '' === $payment_token_id ? 422 : 201 ), $args );

		$this->assertLogged(
			'info',
			'No PayPal setup-token decision was moved to the payment token of a free trial',
			array(
				'event_source' => PayPalCompat::SETUP_TOKEN_CREATION_SOURCE,
				'payment_type' => 'ppcp-gateway',
			),
			false
		);
	}

	/** @return array<string, array{string, array}> */
	public function unmoved_exchange_provider(): array {
		return array(
			'failed exchange'         => array( '', self::exchange_request_args( 'SETUP-1' ) ),
			'another setup token'     => array( 'PAY-1', self::exchange_request_args( 'SETUP-OTHER' ) ),
			'unreadable request body' => array(
				'PAY-1',
				array(
					'method' => 'POST',
					'body'   => '{',
				),
			),
		);
	}

	/**
	 * @testdox An exchange that moves the setup-token decision, or that is not for a free trial, logs nothing.
	 *
	 * @dataProvider quiet_exchange_provider
	 *
	 * @param string $setup_token_id The setup token the exchange names.
	 * @param string $total          The cart total at the exchange.
	 */
	public function test_moved_or_paid_exchange_logs_nothing( string $setup_token_id, string $total ): void {
		$this->verify_setup_token_request_and_create_token( 'SETUP-1' );
		$this->set_setup_cart( $total );
		$spy = $this->spy_on_controller_logging();

		$this->exchange_setup_token( $setup_token_id, 'PAY-1' );

		$this->assertSame(
			array(),
			array_values(
				array_filter(
					$spy->entries,
					static fn( array $entry ): bool => false !== strpos( $entry['message'], 'No PayPal setup-token decision was moved' )
				)
			)
		);
	}

	/** @return array<string, array{string, string}> */
	public function quiet_exchange_provider(): array {
		return array(
			'moved decision'       => array( 'SETUP-1', '0' ),
			'not for a free trial' => array( 'SETUP-OTHER', '10' ),
		);
	}

	/**
	 * @testdox A free-trial checkout that an earlier callback decides keeps that decision and uses up the setup-token decision.
	 *
	 * @dataProvider decision_provider
	 *
	 * @param FraudDecision $earlier_decision The decision an earlier callback supplied.
	 */
	public function test_earlier_decision_uses_up_the_setup_token_decision( FraudDecision $earlier_decision ): void {
		$this->keep_setup_token_decision( 'PAY-1' );
		$this->set_guest_free_trial_token( 'PAY-1' );
		$earlier = new SuppliedDecision( $earlier_decision );

		$this->assertSame( $earlier, $this->supply( 'blocks_checkout', array(), 'ppcp-gateway', $earlier ) );
		$this->assertFalse( $this->supply( 'blocks_checkout', array() ), 'The setup-token decision is used up' );
	}

	/** @return array<string, array{FraudDecision}> */
	public function decision_provider(): array {
		return array(
			'Allow' => array( FraudDecision::Allow ),
			'Block' => array( FraudDecision::Block ),
		);
	}

	/**
	 * @testdox A checkout that an earlier callback decides leaves a PayPal order's decision in place.
	 */
	public function test_earlier_decision_leaves_the_order_decision_in_place(): void {
		$this->keep_create_order_decision( 'ORDER-1' );
		$earlier = new SuppliedDecision( FraudDecision::Block );

		$this->assertSame( $earlier, $this->supply( 'blocks_checkout', array( 'paypal_order_id' => 'ORDER-1' ), 'ppcp-gateway', $earlier ) );
		$this->assertInstanceOf( SuppliedDecision::class, $this->supply( 'blocks_checkout', array( 'paypal_order_id' => 'ORDER-1' ) ) );
	}

	/**
	 * @testdox A setup-token decision is not reused when the free-trial payment token that PayPal Payments keeps in the session is unusable.
	 *
	 * @dataProvider malformed_free_trial_token_provider
	 *
	 * @param string $key   The session key.
	 * @param mixed  $value The session value.
	 */
	public function test_malformed_free_trial_token_is_not_reused( string $key, $value ): void {
		$this->keep_setup_token_decision( 'PAY-1' );
		WC()->session->set( $key, $value );
		// Each token goes to the gateway that would complete the free trial with it.
		$gateway_id = self::CARD_FREE_TRIAL_TOKEN_KEY === $key ? 'ppcp-credit-card-gateway' : 'ppcp-gateway';

		$this->assertFalse( $this->supply( 'blocks_checkout', array(), $gateway_id ) );
	}

	/** @return array<string, array{string, mixed}> */
	public function malformed_free_trial_token_provider(): array {
		$guest_token_without_id = self::guest_payment_token( 'PAY-1' );
		unset( $guest_token_without_id->id );

		return array(
			'guest token without ID'             => array( self::GUEST_FREE_TRIAL_TOKEN_KEY, $guest_token_without_id ),
			'guest token with non-string ID'     => array( self::GUEST_FREE_TRIAL_TOKEN_KEY, self::guest_payment_token( 123 ) ),
			'guest token without payment source' => array( self::GUEST_FREE_TRIAL_TOKEN_KEY, (object) array( 'id' => 'PAY-1' ) ),
			'guest token as an array'            => array( self::GUEST_FREE_TRIAL_TOKEN_KEY, (array) self::guest_payment_token( 'PAY-1' ) ),
			'non-numeric card token'             => array( self::CARD_FREE_TRIAL_TOKEN_KEY, 'PAY-1' ),
			'zero card token'                    => array( self::CARD_FREE_TRIAL_TOKEN_KEY, 0 ),
			'negative card token'                => array( self::CARD_FREE_TRIAL_TOKEN_KEY, -1 ),
			'unknown card token'                 => array( self::CARD_FREE_TRIAL_TOKEN_KEY, PHP_INT_MAX ),
		);
	}

	/**
	 * @testdox A setup-token decision is not reused or moved once the main PayPal gateway declares both checkout and add-payment-method support.
	 *
	 * @dataProvider declaration_moment_provider
	 *
	 * @param bool $before_exchange Whether the gateway declares support before the setup token is exchanged.
	 */
	public function test_setup_token_decision_stands_aside_when_gateway_declares_native_support( bool $before_exchange ): void {
		$native = new FakeNativeGateway( 'ppcp-gateway', array( FraudProtectionFeature::CHECKOUT, FraudProtectionFeature::ADD_PAYMENT_METHOD ) );
		$this->verify_setup_token_request_and_create_token( 'SETUP-1' );
		if ( $before_exchange ) {
			$this->register_payment_gateways( $native );
		}
		$this->exchange_setup_token( 'SETUP-1', 'PAY-1' );
		$this->set_guest_free_trial_token( 'PAY-1' );
		if ( ! $before_exchange ) {
			$this->register_payment_gateways( $native );
		}

		$this->assertFalse( $this->supply( 'blocks_checkout', array() ) );
	}

	/** @return array<string, array{bool}> */
	public function declaration_moment_provider(): array {
		return array(
			'before the exchange' => array( true ),
			'after the exchange'  => array( false ),
		);
	}

	/**
	 * @testdox A setup-token Allow is still applied when checking the cart throws, and the failure is logged.
	 */
	public function test_setup_token_cart_check_failure_keeps_nothing(): void {
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->session_verifier->method( 'verify_session' )->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );
		$cart = $this->getMockBuilder( \WC_Cart::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'is_empty', 'get_cart' ) )
			->getMock();
		$cart->method( 'get_cart' )->willReturn( array() );
		$cart->method( 'is_empty' )->willThrowException( new \RuntimeException( 'cart unavailable' ) );
		WC()->cart = $cart;

		$this->run_setup_token_request();
		$this->run_paypal_response( 'wc_ajax_ppc-create-setup-token', '/v3/vault/setup-tokens', self::vault_token_response( 'SETUP-1' ) );

		$this->assertNull( WC()->session->get( self::REUSABLE_DECISIONS_KEY ) );
		$this->assertLogged(
			'warning',
			'Checking the cart of a PayPal setup-token request failed',
			array(
				'event_source'      => PayPalCompat::SETUP_TOKEN_CREATION_SOURCE,
				'exception_class'   => 'RuntimeException',
				'exception_message' => 'cart unavailable',
			),
			true
		);
	}

	/**
	 * Verify an allowed setup-token request for a free trial, with a usable session ID.
	 */
	private function verify_setup_token_request(): void {
		$this->set_eligible_setup_cart();
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->session_verifier->method( 'verify_session' )->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );

		$this->run_setup_token_request();
	}

	/**
	 * Verify an allowed setup-token request for a free trial, and let PayPal create its setup token.
	 *
	 * @param string $setup_token_id The setup token that PayPal creates.
	 */
	private function verify_setup_token_request_and_create_token( string $setup_token_id ): void {
		$this->verify_setup_token_request();
		$this->run_paypal_response( 'wc_ajax_ppc-create-setup-token', '/v3/vault/setup-tokens', self::vault_token_response( $setup_token_id ) );
	}

	/**
	 * Verify an allowed setup-token request for a free trial and exchange its setup token, so the decision is kept with the payment token.
	 *
	 * @param string $payment_token_id The payment token that PayPal exchanges the setup token for.
	 * @param string $exchange_action  The PayPal Payments action that exchanges the setup token.
	 */
	private function keep_setup_token_decision( string $payment_token_id, string $exchange_action = 'wc_ajax_ppc-update-customer-id' ): void {
		$this->verify_setup_token_request_and_create_token( 'SETUP-1' );
		$this->exchange_setup_token( 'SETUP-1', $payment_token_id, $exchange_action );
	}

	/**
	 * Let PayPal exchange a setup token for a payment token.
	 *
	 * @param string $setup_token_id   The setup token.
	 * @param string $payment_token_id The payment token PayPal returns.
	 * @param string $exchange_action  The PayPal Payments action that exchanges the setup token.
	 */
	private function exchange_setup_token( string $setup_token_id, string $payment_token_id, string $exchange_action = 'wc_ajax_ppc-update-customer-id' ): void {
		$this->run_paypal_response( $exchange_action, '/v3/vault/payment-tokens', self::vault_token_response( $payment_token_id ), self::exchange_request_args( $setup_token_id ) );
	}

	/**
	 * Keep a free-trial payment token in the WooCommerce session, as PayPal Payments does.
	 *
	 * @param string $token_kind       `guest` for a guest's PayPal account, `guest card` for a guest's card, `card` for
	 *                                 the logged-in customer's card, or `another customer card` for a card that
	 *                                 another customer staged.
	 * @param string $payment_token_id The payment token.
	 */
	private function set_free_trial_token( string $token_kind, string $payment_token_id ): void {
		if ( 'guest' === $token_kind ) {
			$this->set_guest_free_trial_token( $payment_token_id );
		} elseif ( 'guest card' === $token_kind ) {
			$this->set_guest_free_trial_token( $payment_token_id, 'card' );
		} else {
			$this->set_card_free_trial_token( $payment_token_id );
			if ( 'another customer card' === $token_kind ) {
				wp_set_current_user( self::factory()->user->create() );
			}
		}
	}

	/**
	 * Keep a guest's free-trial payment token in the WooCommerce session, as PayPal Payments does.
	 *
	 * @param string $payment_token_id The payment token.
	 * @param string $payment_source   The payment source PayPal returned it for: `paypal` or `card`.
	 */
	private function set_guest_free_trial_token( string $payment_token_id, string $payment_source = 'paypal' ): void {
		WC()->session->set( self::GUEST_FREE_TRIAL_TOKEN_KEY, self::guest_payment_token( $payment_token_id, $payment_source ) );
	}

	/**
	 * Build a guest's payment token as PayPal returns it.
	 *
	 * @param mixed  $payment_token_id The payment token ID.
	 * @param string $payment_source   The payment source: `paypal` or `card`.
	 * @return object The payment token.
	 */
	private static function guest_payment_token( $payment_token_id, string $payment_source = 'paypal' ): object {
		return (object) array(
			'id'             => $payment_token_id,
			'payment_source' => (object) array( $payment_source => (object) array() ),
		);
	}

	/**
	 * Keep a logged-in customer's free-trial card in the WooCommerce session, as PayPal Payments does.
	 *
	 * The customer is the current user. The WooCommerce token is deleted in tearDown().
	 *
	 * @param string $payment_token_id The payment token the WooCommerce token holds.
	 */
	private function set_card_free_trial_token( string $payment_token_id ): void {
		$customer_id = self::factory()->user->create();
		wp_set_current_user( $customer_id );

		$wc_token = new \WC_Payment_Token_CC();
		$wc_token->set_token( $payment_token_id );
		$wc_token->set_gateway_id( 'ppcp-credit-card-gateway' );
		$wc_token->set_card_type( 'visa' );
		$wc_token->set_last4( '1111' );
		$wc_token->set_expiry_month( '12' );
		$wc_token->set_expiry_year( '2099' );
		$wc_token->set_user_id( $customer_id );
		$wc_token->save();
		$this->wc_tokens[] = $wc_token;
		WC()->session->set( self::CARD_FREE_TRIAL_TOKEN_KEY, $wc_token->get_id() );
	}

	/**
	 * Build a PayPal vault API response that returns a setup or payment token.
	 *
	 * @param string $token_id The token ID, or an empty string for a body without one.
	 * @param int    $status   The HTTP status.
	 * @return array The response.
	 */
	private static function vault_token_response( string $token_id, int $status = 201 ): array {
		return array(
			'headers'  => array(),
			'body'     => (string) wp_json_encode( '' === $token_id ? array( 'name' => 'ERROR' ) : array( 'id' => $token_id ) ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
		);
	}

	/**
	 * Build the arguments of PayPal Payments' request that exchanges a setup token for a payment token.
	 *
	 * @param string $setup_token_id The setup token.
	 * @return array The request arguments.
	 */
	private static function exchange_request_args( string $setup_token_id ): array {
		return array(
			'method' => 'POST',
			'body'   => (string) wp_json_encode(
				array(
					'payment_source' => array(
						'token' => array(
							'id'   => $setup_token_id,
							'type' => 'SETUP_TOKEN',
						),
					),
				)
			),
		);
	}

	/**
	 * Run a PayPal API response through `http_response` while a PayPal Payments action is active.
	 *
	 * @param string $action   The WooCommerce AJAX action.
	 * @param string $path     The PayPal API path.
	 * @param array  $response The response.
	 * @param array  $args     The request arguments.
	 * @return mixed The filtered response.
	 */
	private function run_paypal_response( string $action, string $path, array $response, array $args = array( 'method' => 'POST' ) ) {
		$result   = null;
		$callback = function () use ( &$result, $response, $args, $path ): void {
			// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Test invokes the hook.
			$result = apply_filters( 'http_response', $response, $args, 'https://api-m.paypal.com' . $path );
		};
		add_action( $action, $callback );
		try {
			// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Test invokes the hook.
			do_action( $action );
		} finally {
			remove_action( $action, $callback );
		}

		return $result;
	}

	/**
	 * Verify a create-order request with an Allow and create its PayPal order, so its decision is kept.
	 *
	 * @param string $paypal_order_id The ID of the PayPal order that the request creates.
	 */
	private function keep_create_order_decision( string $paypal_order_id ): void {
		$this->session_verifier->method( 'verify_session' )->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );

		$this->sut->verify_and_block_create_order( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->sut->associate_paypal_order_with_verification( new FakePayPalOrder( $paypal_order_id ) );
	}

	/**
	 * Ask the gateway request verifier for a kept decision, as the skip filter does before a submission is verified.
	 *
	 * @param string                 $source       Verification source of the submission.
	 * @param array                  $payment_data Payment data of the submission.
	 * @param string                 $gateway_id   Gateway of the submission.
	 * @param SuppliedDecision|false $earlier      What an earlier skip-filter callback supplied.
	 * @return mixed The supplied decision, or false.
	 */
	private function supply( string $source, array $payment_data, string $gateway_id = 'ppcp-gateway', SuppliedDecision|false $earlier = false ) {
		return $this->gateway_request_verifier->supply_reused_decision(
			$earlier,
			$source,
			array(
				'payment_method' => $gateway_id,
				'payment_data'   => $payment_data,
			)
		);
	}

	/**
	 * Put an approved PayPal order in the WooCommerce session, as PayPal Payments does.
	 *
	 * @param string $paypal_order_id The PayPal order ID.
	 */
	private function set_paypal_session_order( string $paypal_order_id ): void {
		WC()->session->set( 'ppcp', array( 'order' => new FakePayPalOrder( $paypal_order_id ) ) );
	}

	/**
	 * Configure PayPal request-data compatibility stubs.
	 *
	 * @param array  $data    Test value.
	 * @param string $failure Test value.
	 */
	private function configure_paypal_request_data( array $data, string $failure = '' ): void {
		PayPalRequestDataStub::$data  = $data;
		PayPalRequestDataStub::$error = 'read' === $failure ? new \RuntimeException( 'invalid request' ) : null;
		PayPalPPCPStub::set_error( 'container' === $failure ? new \RuntimeException( 'container unavailable' ) : null );
		PayPalContainerStub::set_service(
			'button.request-data',
			'service' === $failure ? new \stdClass() : new PayPalRequestDataStub()
		);
	}

	/** Configure a Subscriptions free-trial cart that needs payment and costs nothing now. */
	private function set_eligible_setup_cart(): void {
		$this->set_setup_cart();
	}

	/**
	 * Configure a Subscriptions cart with one product line, a free trial with the default values.
	 *
	 * The cart items are the same whatever the values, so a decision kept with one of these carts
	 * is not refused for changed cart items when the cart changes to another one.
	 *
	 * @param string $total         The cart total.
	 * @param bool   $is_empty      Whether the cart is empty.
	 * @param bool   $needs_payment Whether the cart needs payment.
	 * @param mixed  $plan          The PayPal subscription plan of the cart's product.
	 */
	private function set_setup_cart( string $total = '0', bool $is_empty = false, bool $needs_payment = true, $plan = '' ): void {
		$product = $this->createMock( \WC_Product::class );
		$product->method( 'get_meta' )->with( 'ppcp_subscription_plan' )->willReturn( $plan );
		$items = array(
			'subscription-item' => array(
				'data'     => $product,
				'quantity' => 1,
			),
		);

		$cart = $this->getMockBuilder( \WC_Cart::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'is_empty', 'get_total', 'needs_payment', 'get_cart', 'get_cart_hash', 'calculate_totals' ) )
			->getMock();
		$cart->method( 'is_empty' )->willReturn( $is_empty );
		$cart->method( 'get_total' )->willReturn( $total );
		$cart->method( 'needs_payment' )->willReturn( $needs_payment );
		$cart->method( 'get_cart' )->willReturn( $items );
		$cart->method( 'get_cart_hash' )->willReturn( 'cart-hash' );
		WC()->cart = $cart;
	}

	/** Run a setup-token request. */
	private function run_setup_token_request(): void {
		$this->run_protected_request( 'wc_ajax_ppc-create-setup-token', array( 'method' => 'POST' ), '/v3/vault/setup-tokens' );
	}

	/** Run a vault-order request. */
	private function run_vault_order_request(): void {
		$this->run_protected_request( 'wc_ajax_ppc-vault-create-order', array( 'method' => 'POST' ), '/v2/checkout/orders' );
	}

	/**
	 * Run a protected request while its WooCommerce AJAX action is active.
	 *
	 * @param string $action Test value.
	 * @param array  $args   Test value.
	 * @param string $path   Test value.
	 */
	private function run_protected_request( string $action, array $args, string $path ) {
		$result   = null;
		$callback = function () use ( &$result, $args, $path ): void {
			// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Test invokes the hook.
			$result = apply_filters( 'ppcp_request_args', $args, 'https://api-m.paypal.com' . $path );
		};
		add_action( $action, $callback );
		try {
			// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Test invokes the hook.
			do_action( $action );
		} finally {
			remove_action( $action, $callback );
		}

		return $result;
	}
}
