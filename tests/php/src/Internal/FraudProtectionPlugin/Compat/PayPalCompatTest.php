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
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\PayPalDecisionReuse;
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
	 * WooCommerce session key of the setup-token record.
	 */
	private const SETUP_TOKEN_RECORD_KEY = '_fraud_protection_paypal_verification';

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

		$session_id_normalizer = new SessionIdNormalizer();
		$decision_reuse        = new PayPalDecisionReuse();
		$decision_reuse->init( $session_id_normalizer, new GatewayNativeSupport() );

		$this->gateway_request_verifier = new GatewayRequestVerifier();
		$this->gateway_request_verifier->init( $this->session_verifier, $session_id_normalizer, wc_get_container()->get( LegacyProxy::class ), new GatewayNativeSupport() );

		$this->sut = new PayPalCompat();
		$this->sut->init(
			$this->session_verifier,
			$this->blocked_session_message,
			$session_id_normalizer,
			$decision_reuse,
			new GatewayNativeSupport(),
			$this->gateway_request_verifier
		);
		$this->sut->register();
	}

	/**
	 * Tear down after each test.
	 */
	public function tearDown(): void {
		PayPalContainerStub::reset();
		PayPalPPCPStub::set_error( null );
		PayPalJsonResponseCapture::reset();
		$this->reset_fraud_protection_scripts();

		$session = $this->get_original_woocommerce_session();
		if ( $session ) {
			$session->set( 'ppcp', null );
			$session->set( self::SETUP_TOKEN_RECORD_KEY, null );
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
		$this->set_eligible_setup_cart();
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->session_verifier->method( 'verify_session' )->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );
		$this->run_setup_token_request();
		$this->assertNotNull( WC()->session->get( self::SETUP_TOKEN_RECORD_KEY ), 'The setup-token decision is kept' );

		if ( 'create order' === $request ) {
			$this->sut->verify_and_block_create_order( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		} else {
			$this->run_vault_order_request();
		}

		$this->assertNull( WC()->session->get( self::SETUP_TOKEN_RECORD_KEY ) );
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

		$this->assertNull( WC()->session->get( self::SETUP_TOKEN_RECORD_KEY ) );
		$this->assertFalse( $this->supply( 'blocks_checkout', array( 'paypal_order_id' => 'PP-123' ) ) );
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
		$setup = array( 'wc_ajax_ppc-create-setup-token', '/v3/vault/setup-tokens', PayPalCompat::SETUP_TOKEN_CREATION_SOURCE, array() );
		$vault = array(
			'wc_ajax_ppc-vault-create-order',
			'/v2/checkout/orders',
			PayPalCompat::VAULT_ORDER_CREATION_SOURCE,
			array(
				'payment_method' => 'ppcp-gateway',
				'payment_data'   => array(),
			),
		);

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
			->with( '', PayPalCompat::SETUP_TOKEN_CREATION_SOURCE, 0, array() )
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
	 * @testdox A setup-token request is verified with PayPal's request data and its decision recorded for an eligible cart.
	 */
	public function test_setup_token_request_is_verified_and_recorded(): void {
		$this->set_eligible_setup_cart();
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with(
				'browser-session',
				PayPalCompat::SETUP_TOKEN_CREATION_SOURCE,
				0,
				array(
					SessionVerifier::SESSION_ID_FIELD => 'browser-session',
					'validated_nonce'                 => 'ppc-create-setup-token',
				)
			)
			->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );

		$this->run_setup_token_request();

		$record = WC()->session->get( self::SETUP_TOKEN_RECORD_KEY );
		$this->assertIsArray( $record );
		$this->assertSame( PayPalCompat::SETUP_TOKEN_CREATION_SOURCE, $record['origin'] );
		$this->assertSame( 'response-session', $record['session_id'] );
		$this->assertSame( 'cart-hash', $record['cart_hash'] );
	}

	/**
	 * @testdox An unusable submitted session ID verifies but creates no setup-token record.
	 *
	 * @dataProvider unusable_session_id_provider
	 * @param array $data       Test value.
	 * @param mixed $session_id Test value.
	 */
	public function test_unusable_validated_session_id_is_not_recorded( array $data, $session_id ): void {
		$this->set_eligible_setup_cart();
		$validated = $data + array( 'validated_nonce' => 'ppc-create-setup-token' );
		$this->configure_paypal_request_data( $data );
		$this->session_verifier
			->expects( $this->once() )
			->method( 'verify_session' )
			->with( $session_id, PayPalCompat::SETUP_TOKEN_CREATION_SOURCE, 0, $validated )
			->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'response-session' );

		$this->run_setup_token_request();

		$this->assertNull( WC()->session->get( self::SETUP_TOKEN_RECORD_KEY ) );
	}

	/** @return array<string, array{array, mixed}> */
	public function unusable_session_id_provider(): array {
		return array(
			'missing'   => array( array(), '' ),
			'empty'     => array( array( SessionVerifier::SESSION_ID_FIELD => '' ), '' ),
			'malformed' => array( array( SessionVerifier::SESSION_ID_FIELD => array( 'invalid' ) ), array( 'invalid' ) ),
		);
	}

	/**
	 * @testdox A setup-token Block is still enforced when recording the verification throws.
	 */
	public function test_setup_token_block_is_enforced_when_recording_throws(): void {
		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'blocked-session' ) );
		$this->session_verifier->method( 'verify_session' )->willReturn( FraudDecision::Block );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'blocked-session' );
		$cart = $this->getMockBuilder( \WC_Cart::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'is_empty' ) )
			->getMock();
		$cart->method( 'is_empty' )->willThrowException( new \RuntimeException( 'cart unavailable' ) );
		WC()->cart                          = $cart;
		PayPalJsonResponseCapture::$enabled = true;

		$blocked = false;
		try {
			$this->run_setup_token_request();
		} catch ( \WPDieException $e ) {
			$blocked = true;
		}

		$this->assertTrue( $blocked, 'The block must still be enforced when recording the verification throws.' );
		$this->assertLogged(
			'warning',
			'Recording the PayPal request verification failed',
			array(
				'event_source'      => PayPalCompat::SETUP_TOKEN_CREATION_SOURCE,
				'session_id'        => 'blocked-session',
				'exception_class'   => 'RuntimeException',
				'exception_message' => 'cart unavailable',
			)
		);
	}

	/** @testdox A setup-token record failure retires an older record. */
	public function test_record_update_failure_retires_an_older_record(): void {
		WC()->session->set(
			self::SETUP_TOKEN_RECORD_KEY,
			array(
				'origin'     => PayPalCompat::SETUP_TOKEN_CREATION_SOURCE,
				'session_id' => 'old-session',
				'decision'   => FraudDecision::Allow,
				'used'       => false,
				'cart_hash'  => 'old-cart',
			)
		);
		$cart = $this->getMockBuilder( \WC_Cart::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'is_empty' ) )
			->getMock();
		$cart->method( 'is_empty' )->willThrowException( new \RuntimeException( 'cart unavailable' ) );
		WC()->cart = $cart;

		$this->configure_paypal_request_data( array( SessionVerifier::SESSION_ID_FIELD => 'browser-session' ) );
		$this->session_verifier->method( 'verify_session' )->willReturn( FraudDecision::Allow );
		$this->session_verifier->method( 'last_verified_session_id' )->willReturn( 'new-session' );

		$this->run_setup_token_request();

		$this->assertNull( WC()->session->get( self::SETUP_TOKEN_RECORD_KEY ) );
		$this->assertLogged(
			'warning',
			'Recording the PayPal request verification failed',
			array(
				'event_source'      => PayPalCompat::SETUP_TOKEN_CREATION_SOURCE,
				'session_id'        => 'new-session',
				'exception_class'   => 'RuntimeException',
				'exception_message' => 'cart unavailable',
			)
		);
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
	 * @param string $source       Verification source of the submission.
	 * @param array  $payment_data Payment data of the submission.
	 * @param string $gateway_id   Gateway of the submission.
	 * @return mixed The supplied decision, or false.
	 */
	private function supply( string $source, array $payment_data, string $gateway_id = 'ppcp-gateway' ) {
		return $this->gateway_request_verifier->supply_reused_decision(
			false,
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

	/** Configure an eligible zero-total cart for setup-token record storage. */
	private function set_eligible_setup_cart(): void {
		$cart = $this->getMockBuilder( \WC_Cart::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'is_empty', 'get_total', 'needs_payment', 'get_cart', 'get_cart_hash' ) )
			->getMock();
		$cart->method( 'is_empty' )->willReturn( false );
		$cart->method( 'get_total' )->willReturn( '0' );
		$cart->method( 'needs_payment' )->willReturn( true );
		$cart->method( 'get_cart' )->willReturn( array() );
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
