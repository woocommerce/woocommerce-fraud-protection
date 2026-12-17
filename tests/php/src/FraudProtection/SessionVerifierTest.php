<?php
/**
 * SessionVerifierTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\FraudProtection;

use Automattic\WooCommerce\Internal\FraudProtectionPlugin\ApiClient;
use Automattic\WooCommerce\FraudProtection\Schemas\FraudDecision;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\DecisionHandler;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\PaymentDataResolver;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentInstrumentData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentMethodData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentMode;
use Automattic\WooCommerce\FraudProtection\SessionIdNormalizer;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionDataCollector;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionIdError;
use Automattic\WooCommerce\FraudProtection\SessionVerifier;
use Automattic\WooCommerce\FraudProtection\SuppliedDecision;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Schemas\Rule;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Schemas\VerifyResult;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionEventRecorder;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Rules\RuleEvaluator;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\AutomaticProtectionSetting;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\TestModeExemptionSetting;
use Automattic\WooCommerce\FraudProtection\Tests\FraudProtectionUnitTestCase;

/**
 * Tests for the SessionVerifier class.
 *
 * @covers \Automattic\WooCommerce\FraudProtection\SessionVerifier
 */
class SessionVerifierTest extends FraudProtectionUnitTestCase {

	/**
	 * The System Under Test.
	 *
	 * @var SessionVerifier
	 */
	private SessionVerifier $sut;

	/**
	 * Mock session data collector.
	 *
	 * @var SessionDataCollector&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $data_collector;

	/**
	 * Mock API client.
	 *
	 * @var ApiClient&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $api_client;

	/**
	 * Mock decision handler.
	 *
	 * @var DecisionHandler&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $decision_handler;

	/**
	 * Mock payment data resolver.
	 *
	 * @var PaymentDataResolver&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $payment_data_resolver;

	/**
	 * Session ID normalizer.
	 *
	 * @var SessionIdNormalizer
	 */
	private $session_id_normalizer;

	/**
	 * Session data that the rule evaluator of use_real_decision_handler() received.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $rule_evaluator_input = null;

	/**
	 * Prepared context returned by the decision handler mock.
	 *
	 * @var array{context: array<string, string>, matched_rule: ?Rule}
	 */
	private array $prepared_verification;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->data_collector        = $this->createMock( SessionDataCollector::class );
		$this->api_client            = $this->createMock( ApiClient::class );
		$this->decision_handler      = $this->createMock( DecisionHandler::class );
		$this->payment_data_resolver = $this->createMock( PaymentDataResolver::class );
		$this->session_id_normalizer = new SessionIdNormalizer();
		$this->prepared_verification = array(
			'context'      => array(),
			'matched_rule' => null,
		);

		$this->decision_handler
			->method( 'prepare_verification' )
			->willReturnCallback( fn() => $this->prepared_verification );

		$this->sut = new SessionVerifier();
		$this->sut->init(
			$this->data_collector,
			$this->api_client,
			$this->decision_handler,
			$this->payment_data_resolver,
			$this->session_id_normalizer
		);
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		// A test may have replaced the session with one that throws; restore it before using it.
		WC()->session = $this->get_original_woocommerce_session();
		if ( WC()->session ) {
			WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, null );
		}
		remove_all_filters( 'woocommerce_fraud_protection_skip_session_verify' );
		remove_all_actions( 'woocommerce_checkout_order_created' );

		parent::tearDown();
	}

	/*
	|--------------------------------------------------------------------------
	| Pipeline Tests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox verify_session() passes collected data, session_id, and request_data through the full pipeline.
	 */
	public function test_verify_session_wires_pipeline_correctly(): void {
		$session_id     = 'test-session-abc';
		$order_id       = 42;
		$collected_data = array(
			'wc_version'               => '11.1.0',
			'fraud_protection_version' => '0.2.4',
			'session'                  => array( 'wc_identity_id' => 'abc' ),
			'customer'                 => array(),
		);
		$request_data   = array(
			'billing_address' => array( 'first_name' => 'John' ),
			'payment_method'  => 'woocommerce_payments',
			'payment_data'    => array(),
			'create_account'  => false,
		);

		$this->data_collector
			->expects( $this->once() )
			->method( 'get_collected_data' )
			->with( $order_id )
			->willReturn( $collected_data );

		$resolved_payment = new PaymentMethodData( 'woocommerce_payments' );
		$matched_rule     = $this->matching_rule( FraudDecision::Allow );

		$prepared_verification = array(
			'context'      => array(
				'automatic_protection_status' => 'default_disabled',
				'automatic_protection_source' => 'none',
				'matched_rule_action'         => 'allow',
				'matched_rule_type'           => 'email',
			),
			'matched_rule' => $matched_rule,
		);

		$this->payment_data_resolver
			->expects( $this->once() )
			->method( 'resolve' )
			->with( 'woocommerce_payments', array() )
			->willReturn( $resolved_payment );
		$this->payment_data_resolver
			->expects( $this->once() )
			->method( 'resolve_gateway_plugin_version' )
			->with( 'woocommerce_payments' )
			->willReturn( '10.2.0' );

		$base_payload = array_merge(
			$collected_data,
			array(
				'source'                         => 'blocks_checkout',
				'payment'                        => $resolved_payment->to_array(),
				'payment_gateway_plugin_version' => '10.2.0',
			)
		);
		$payload      = array_merge(
			$base_payload,
			array(
				'automatic_protection_status' => 'default_disabled',
				'automatic_protection_source' => 'none',
				'matched_rule_action'         => 'allow',
				'matched_rule_type'           => 'email',
			)
		);

		$this->decision_handler = $this->createMock( DecisionHandler::class );
		$this->decision_handler
			->expects( $this->once() )
			->method( 'prepare_verification' )
			->with( $base_payload )
			->willReturn( $prepared_verification );
		$this->sut->init(
			$this->data_collector,
			$this->api_client,
			$this->decision_handler,
			$this->payment_data_resolver,
			$this->session_id_normalizer
		);

		$verify_result = VerifyResult::create( FraudDecision::Allow, $session_id );

		$this->api_client
			->expects( $this->once() )
			->method( 'verify' )
			->with( $session_id, $payload )
			->willReturn( $verify_result );

		$this->decision_handler
			->expects( $this->once() )
			->method( 'apply_decision' )
			->with( $verify_result, $payload, $matched_rule )
			->willReturn( FraudDecision::Allow );

		$result = $this->sut->verify_session( $session_id, 'blocks_checkout', $order_id, $request_data );

		$this->assertSame( FraudDecision::Allow, $result );
	}

	/**
	 * @testdox verify_session() continues the request and applies a matched rule when setting context fails.
	 */
	public function test_verify_session_continues_when_setting_context_fails(): void {
		$matched_rule   = $this->matching_rule();
		$rule_evaluator = $this->createMock( RuleEvaluator::class );
		$rule_evaluator->expects( $this->once() )->method( 'evaluate_for_session' )->willReturn( $matched_rule );

		$automatic_protection = $this->createMock( AutomaticProtectionSetting::class );
		$automatic_protection->expects( $this->once() )->method( 'get_status' )->willThrowException( new \RuntimeException( 'Broken option filter' ) );

		$decision_handler = new DecisionHandler();
		$decision_handler->init( $this->createMock( SessionEventRecorder::class ), $rule_evaluator, $automatic_protection, new TestModeExemptionSetting() );
		$this->sut->init(
			$this->data_collector,
			$this->api_client,
			$decision_handler,
			$this->payment_data_resolver,
			$this->session_id_normalizer
		);

		$this->data_collector->method( 'get_collected_data' )->willReturn( array() );
		$this->api_client
			->expects( $this->once() )
			->method( 'verify' )
			->with(
				'test-session',
				array(
					'source'                         => 'blocks_checkout',
					'payment'                        => array(),
					'payment_gateway_plugin_version' => '',
					'automatic_protection_status'    => 'default_disabled',
					'automatic_protection_source'    => 'none',
					'matched_rule_action'            => 'block',
					'matched_rule_type'              => 'email',
				)
			)
			->willReturn( VerifyResult::create( FraudDecision::Allow, 'test-session' ) );

		$this->assertSame( FraudDecision::Block, $this->sut->verify_session( 'test-session', 'blocks_checkout' ) );
	}

	/**
	 * @testdox verify_session() caps the source consistently at 32 characters.
	 */
	public function test_verify_session_caps_source_consistently(): void {
		$source          = str_repeat( 'a', 32 ) . 'b';
		$expected_source = str_repeat( 'a', 32 );
		$filter_source   = null;

		add_filter(
			'woocommerce_fraud_protection_skip_session_verify',
			function ( $supplied, string $filtered_source ) use ( &$filter_source ) {
				$filter_source = $filtered_source;
				return $supplied;
			},
			10,
			2
		);

		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array() );

		$expected_payload = array(
			'source'                         => $expected_source,
			'payment'                        => array(),
			'payment_gateway_plugin_version' => '',
		);
		$verify_result    = VerifyResult::create( FraudDecision::Allow, 'test-session' );

		$this->api_client
			->expects( $this->once() )
			->method( 'verify' )
			->with( 'test-session', $expected_payload )
			->willReturn( $verify_result );

		$this->decision_handler
			->expects( $this->once() )
			->method( 'apply_decision' )
			->with( $verify_result, $expected_payload )
			->willReturn( FraudDecision::Allow );

		$this->sut->verify_session( 'test-session', $source );

		$this->assertSame( $expected_source, $filter_source );
	}

	/**
	 * @testdox verify_session() passes the normalized submitted value to the API
	 */
	public function test_verify_session_uses_normalized_submitted_input(): void {
		$submitted  = array( 'malformed' );
		$normalized = 'normalized-by-helper';
		$normalizer = $this->createMock( SessionIdNormalizer::class );

		$normalizer
			->expects( $this->once() )
			->method( 'normalize' )
			->with( $submitted )
			->willReturn( $normalized );
		$this->sut->init(
			$this->data_collector,
			$this->api_client,
			$this->decision_handler,
			$this->payment_data_resolver,
			$normalizer
		);

		$this->data_collector->method( 'get_collected_data' )->willReturn( array() );
		$verify_result = VerifyResult::create( FraudDecision::Allow, '' );
		$this->api_client
			->expects( $this->once() )
			->method( 'verify' )
			->with( $normalized, $this->anything() )
			->willReturn( $verify_result );
		$this->decision_handler
			->expects( $this->once() )
			->method( 'apply_decision' )
			->with( $verify_result, $this->anything() )
			->willReturn( FraudDecision::Allow );

		$this->assertSame( FraudDecision::Allow, $this->sut->verify_session( $submitted, 'direct_caller' ) );
	}

	/**
	 * @testdox verify_session() adds why there is no session ID to the session context.
	 *
	 * @dataProvider session_id_error_provider
	 *
	 * @param array  $request_data Request data.
	 * @param string $expected     Reason sent in the session context.
	 */
	public function test_verify_session_adds_session_id_error_without_session_id( array $request_data, string $expected ): void {
		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array( 'session' => array( 'wc_identity_id' => 'identity-1' ) ) );

		$sent_payload = null;
		$this->api_client
			->expects( $this->once() )
			->method( 'verify' )
			->willReturnCallback(
				function ( string $session_id, array $payload ) use ( &$sent_payload ) {
					$this->assertSame( '', $session_id, 'No session ID should be sent' );
					$sent_payload = $payload;
					return VerifyResult::create( FraudDecision::Allow, 'new-session' );
				}
			);
		$this->decision_handler->method( 'apply_decision' )->willReturn( FraudDecision::Allow );

		$this->sut->verify_session( '', 'blocks_checkout', 0, $request_data );

		$this->assertSame(
			array(
				'wc_identity_id'   => 'identity-1',
				'session_id_error' => $expected,
			),
			$sent_payload['session'] ?? null
		);
	}

	/**
	 * Reported reasons and the reason sent for each.
	 *
	 * @return array<string, array{array, string}>
	 */
	public function session_id_error_provider(): array {
		$field = SessionIdError::FIELD;

		return array(
			'timeout'          => array( array( $field => 'timeout' ), 'timeout' ),
			'SDK error'        => array( array( $field => 'sdk_error' ), 'sdk_error' ),
			'SDK unavailable'  => array( array( $field => 'sdk_unavailable' ), 'sdk_unavailable' ),
			'not ready'        => array( array( $field => 'not_ready' ), 'not_ready' ),
			'reused'           => array( array( $field => 'reused' ), 'reused' ),
			'not submitted'    => array( array( $field => SessionIdError::NOT_SUBMITTED ), 'not_submitted' ),
			'no reason'        => array( array(), 'unknown' ),
			'unlisted reason'  => array( array( $field => 'blocked_by_extension' ), 'unknown' ),
			'non-string value' => array( array( $field => array( 'timeout' ) ), 'unknown' ),
		);
	}

	/**
	 * @testdox verify_session() sends no reason when a session ID or an invalid-value marker is sent.
	 *
	 * @dataProvider submitted_session_id_with_reason_provider
	 *
	 * @param mixed $submitted Submitted session ID.
	 */
	public function test_verify_session_sends_no_session_id_error_with_session_id( $submitted ): void {
		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array( 'session' => array( 'wc_identity_id' => 'identity-1' ) ) );

		$sent_payload = null;
		$this->api_client
			->expects( $this->once() )
			->method( 'verify' )
			->willReturnCallback(
				function ( string $session_id, array $payload ) use ( &$sent_payload ) {
					$sent_payload = $payload;
					return VerifyResult::create( FraudDecision::Allow, $session_id );
				}
			);
		$this->decision_handler->method( 'apply_decision' )->willReturn( FraudDecision::Allow );

		$this->sut->verify_session( $submitted, 'blocks_checkout', 0, array( SessionIdError::FIELD => 'timeout' ) );

		$this->assertSame( array( 'wc_identity_id' => 'identity-1' ), $sent_payload['session'] ?? null );
	}

	/**
	 * Submitted values that are sent as a session ID.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function submitted_session_id_with_reason_provider(): array {
		return array(
			'session ID'     => array( 'real-session' ),
			'invalid marker' => array( null ),
		);
	}

	/**
	 * Reserved submitted markers.
	 *
	 * @return array<string, array{string}>
	 */
	public function submitted_marker_provider(): array {
		return array(
			'boolean'    => array( 'wcfp-invalid-boolean' ),
			'null'       => array( 'wcfp-invalid-null' ),
			'array'      => array( 'wcfp-invalid-array' ),
			'object'     => array( 'wcfp-invalid-object' ),
			'resource'   => array( 'wcfp-invalid-resource' ),
			'characters' => array( 'wcfp-invalid-characters' ),
			'number'     => array( 'wcfp-invalid-number' ),
		);
	}

	/**
	 * @testdox verify_session() returns the filtered decision from apply_decision(), not from verify().
	 */
	public function test_verify_session_returns_filtered_decision(): void {
		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn(
				array(
					'session'  => array(),
					'customer' => array(),
				)
			);

		// API returns BLOCK, but a filter overrides to ALLOW.
		$this->api_client
			->method( 'verify' )
			->willReturn( VerifyResult::create( FraudDecision::Block, '' ) );

		$this->decision_handler
			->method( 'apply_decision' )
			->willReturn( FraudDecision::Allow );

		$result = $this->sut->verify_session( 'session-123', 'blocks_checkout', 99 );

		$this->assertSame( FraudDecision::Allow, $result );
	}

	/**
	 * @testdox verify_session() passes a fail-open verify result through to apply_decision() unchanged.
	 */
	public function test_verify_session_passes_fail_open_result_to_decision_handler(): void {
		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array() );

		$verify_result = VerifyResult::fail_open();

		$this->api_client
			->method( 'verify' )
			->willReturn( $verify_result );

		$this->decision_handler
			->expects( $this->once() )
			->method( 'apply_decision' )
			->with( $verify_result, $this->anything() )
			->willReturn( FraudDecision::Allow );

		$result = $this->sut->verify_session( 'session-123', 'blocks_checkout', 0 );

		$this->assertSame( FraudDecision::Allow, $result );
	}

	/*
	|--------------------------------------------------------------------------
	| Payment Data Resolution Tests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox verify_session() resolves payment data from request_data and includes it in the API payload.
	 */
	public function test_verify_session_resolves_payment_data(): void {
		$resolved = new PaymentMethodData(
			'stripe',
			'card',
			false,
			PaymentInstrumentData::from_array(
				array(
					'brand'   => 'visa',
					'funding' => 'credit',
					'last4'   => '4242',
				)
			),
			PaymentMode::Live,
			'acct_123',
			'account'
		);

		$request_data = array(
			'payment_method' => 'stripe',
			'payment_data'   => array( 'wc-stripe-payment-method' => 'pm_123' ),
		);

		$this->payment_data_resolver
			->expects( $this->once() )
			->method( 'resolve' )
			->with( 'stripe', array( 'wc-stripe-payment-method' => 'pm_123' ) )
			->willReturn( $resolved );

		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array() );

		$this->api_client
			->expects( $this->once() )
			->method( 'verify' )
			->with(
				'test-session',
				$this->callback(
					function ( $payload ) use ( $resolved ) {
						return $payload['payment'] === $resolved->to_array();
					}
				)
			)
			->willReturn( VerifyResult::create( FraudDecision::Allow, '' ) );

		$this->decision_handler
			->method( 'apply_decision' )
			->willReturn( FraudDecision::Allow );

		$this->sut->verify_session( 'test-session', 'blocks_checkout', 0, $request_data );
	}

	/**
	 * @testdox verify_session() fails open when payment resolution throws — verify still runs with null payment.
	 */
	public function test_verify_session_fails_open_when_resolver_throws(): void {
		$spy           = $this->spy_on_controller_logging();
		$error         = new \RuntimeException( 'Compat layer exploded with resolver-exception-marker' );
		$version_error = new \RuntimeException( 'Gateway version resolution failed' );

		$this->payment_data_resolver
			->method( 'resolve' )
			->willThrowException( $error );
		$this->payment_data_resolver
			->method( 'resolve_gateway_plugin_version' )
			->willThrowException( $version_error );

		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array() );

		$this->api_client
			->expects( $this->once() )
			->method( 'verify' )
			->with(
				'test-session',
				$this->callback(
					function ( $payload ) {
						return null === $payload['payment'];
					}
				)
			)
			->willReturn( VerifyResult::create( FraudDecision::Allow, '' ) );

		$this->decision_handler
			->method( 'apply_decision' )
			->willReturn( FraudDecision::Allow );

		$request_data = array(
			'payment_method' => 'stripe',
			'payment_data'   => array( 'card-token' => 'submitted-payment-value' ),
		);

		$result = $this->sut->verify_session( 'test-session', 'blocks_checkout', 0, $request_data );

		$this->assertSame( FraudDecision::Allow, $result );
		$this->assertLogged(
			'warning',
			'Payment data resolution failed',
			null,
			true
		);
		$this->assertSame(
			array(
				'event_source'      => 'blocks_checkout',
				'session_id'        => 'test-session',
				'order_id'          => 0,
				'payment_type'      => 'stripe',
				'hook'              => 'payment_data_resolution',
				'exception_class'   => \RuntimeException::class,
				'exception_message' => $error->getMessage(),
				'exception_file'    => $error->getFile(),
				'exception_line'    => $error->getLine(),
			),
			$spy->entries[0]['context']
		);
		$this->assertLogged(
			'warning',
			'Payment gateway plugin version resolution failed',
			array(
				'event_source'    => 'blocks_checkout',
				'session_id'      => 'test-session',
				'order_id'        => 0,
				'payment_type'    => 'stripe',
				'exception_class' => \RuntimeException::class,
			),
			false
		);
	}

	/**
	 * @testdox verify_session() does not copy a malformed payment method into the resolution error log.
	 */
	public function test_verify_session_excludes_malformed_payment_method_from_resolution_error_log(): void {
		$spy = $this->spy_on_controller_logging();
		$this->stub_successful_verification();

		$result = $this->sut->verify_session(
			'test-session',
			'blocks_checkout',
			0,
			array(
				'payment_method' => array( 'gateway' => 'submitted-request-value' ),
				'payment_data'   => array( 'card-token' => 'submitted-request-value' ),
			)
		);

		$this->assertSame( FraudDecision::Allow, $result );
		$this->assertLogged( 'warning', 'Payment data resolution failed', array( 'payment_type' => '' ), true );
		$entry = end( $spy->entries );
		$this->assertIsArray( $entry );
		$this->assertArrayNotHasKey( 'verify_context', $entry['context'] );
		$this->assertStringNotContainsString( 'submitted-request-value', (string) wp_json_encode( $entry ) );
	}

	/*
	|--------------------------------------------------------------------------
	| Fail-Open Tests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox verify_session() fails open when api_client->verify() throws.
	 */
	public function test_verify_session_fails_open_when_api_throws(): void {
		$spy   = $this->spy_on_controller_logging();
		$error = new \RuntimeException( 'API call failed with api-exception-marker' );

		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array() );

		$this->api_client
			->method( 'verify' )
			->willThrowException( $error );

		$request_data = array( 'payment_data' => array( 'card-token' => 'submitted-payment-value' ) );

		$result = $this->sut->verify_session( 'test-session', 'blocks_checkout', 0, $request_data );

		$this->assertSame( FraudDecision::Allow, $result );
		$this->assertLogged(
			'error',
			'Session verification failed, allowing',
			null,
			true
		);
		$this->assertSame(
			array(
				'event_source'      => 'blocks_checkout',
				'session_id'        => 'test-session',
				'order_id'          => 0,
				'hook'              => 'session_verify',
				'exception_class'   => \RuntimeException::class,
				'exception_message' => $error->getMessage(),
				'exception_file'    => $error->getFile(),
				'exception_line'    => $error->getLine(),
			),
			$spy->entries[0]['context']
		);
	}

	/**
	 * @testdox verify_session() clears empty-result associations before failing open when the decision handler throws.
	 */
	public function test_verify_session_fails_open_when_decision_handler_throws(): void {
		$order = \WC_Helper_Order::create_order();
		$order->update_meta_data( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, 'prior-order-id' );
		$order->save_meta_data();
		WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, 'prior-session-id' );

		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array() );

		$this->api_client
			->method( 'verify' )
			->willReturn( VerifyResult::create( FraudDecision::Block, '' ) );

		$this->decision_handler
			->method( 'apply_decision' )
			->willThrowException( new \RuntimeException( 'Decision handler exploded' ) );

		$result = $this->sut->verify_session( 'test-session', 'blocks_checkout', $order->get_id() );

		$this->assertSame( FraudDecision::Allow, $result );
		$this->assertSame( '', WC()->session->get( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ) );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ) );
		$this->assertSame( '', $this->sut->last_verified_session_id() );
		$this->assertLogged( 'error', 'Session verification failed, allowing' );
	}

	/**
	 * @testdox verify_session() returns the action of a matched merchant rule when applying it throws: $_dataName.
	 *
	 * @dataProvider rule_over_opposite_service_decision_provider
	 *
	 * @param FraudDecision $rule_action      The matched rule's action.
	 * @param FraudDecision $service_decision The decision the service returns.
	 */
	public function test_verify_session_applies_a_matched_rule_when_deciding_throws( FraudDecision $rule_action, FraudDecision $service_decision ): void {
		$this->spy_on_controller_logging();
		$event_recorder = $this->createMock( SessionEventRecorder::class );
		$event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->willThrowException( new \RuntimeException( 'Recorder exploded' ) );
		$this->use_real_decision_handler( $this->matching_rule( $rule_action ), $event_recorder );

		$this->data_collector->method( 'get_collected_data' )->willReturn( array() );
		$this->api_client->method( 'verify' )->willReturn( VerifyResult::create( $service_decision, 'resolved-id' ) );

		$this->assertSame( $rule_action, $this->sut->verify_session( 'test-session', 'blocks_checkout' ) );
		$this->assertSame( '', $this->sut->last_verified_session_id() );
		$this->assertLogged(
			'error',
			'Session verification failed, applying the matched merchant rule',
			array(
				'event_source'    => 'blocks_checkout',
				'session_id'      => 'test-session',
				'hook'            => 'session_verify',
				'matched_rule_id' => 7,
				'final_decision'  => $rule_action->value,
				'exception_class' => \RuntimeException::class,
			),
			true
		);
	}

	/**
	 * Data provider: a matched rule's action and the opposite service decision.
	 *
	 * @return array<string, array{FraudDecision, FraudDecision}>
	 */
	public function rule_over_opposite_service_decision_provider(): array {
		return array(
			'block rule over allow' => array( FraudDecision::Block, FraudDecision::Allow ),
			'allow rule over block' => array( FraudDecision::Allow, FraudDecision::Block ),
		);
	}

	/**
	 * @testdox verify_session() returns the action of a matched merchant rule when the API client throws.
	 */
	public function test_verify_session_applies_a_matched_rule_when_api_throws(): void {
		$this->spy_on_controller_logging();
		$this->use_real_decision_handler( $this->matching_rule() );

		$this->data_collector->method( 'get_collected_data' )->willReturn( array() );
		$this->api_client->method( 'verify' )->willThrowException( new \RuntimeException( 'API call failed' ) );

		$this->assertSame( FraudDecision::Block, $this->sut->verify_session( 'test-session', 'blocks_checkout' ) );
		$this->assertLogged( 'error', 'Session verification failed, applying the matched merchant rule' );
	}

	/**
	 * @testdox verify_session() applies, records and announces a matched merchant rule when storing the session ID throws.
	 */
	public function test_verify_session_applies_a_matched_rule_when_storing_the_session_id_throws(): void {
		$this->spy_on_controller_logging();
		$this->use_throwing_wc_session();
		$rule           = $this->matching_rule();
		$event_recorder = $this->createMock( SessionEventRecorder::class );
		$event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( VerifyResult::create( FraudDecision::Allow, 'resolved-id' ), FraudDecision::Block, $this->anything(), $rule );
		$this->use_real_decision_handler( $rule, $event_recorder );

		$this->data_collector->method( 'get_collected_data' )->willReturn( array() );
		$this->api_client->method( 'verify' )->willReturn( VerifyResult::create( FraudDecision::Allow, 'resolved-id' ) );
		$announcements = did_action( 'woocommerce_fraud_protection_rule_applied' );

		$this->assertSame( FraudDecision::Block, $this->sut->verify_session( 'test-session', 'blocks_checkout' ) );
		$this->assertSame( $announcements + 1, did_action( 'woocommerce_fraud_protection_rule_applied' ) );
		$this->assertLogged( 'info', 'Merchant rule 7 decided the session: "block" (received decision was "allow").' );
	}

	/**
	 * @testdox verify_session() stores the session ID on the order and applies the service decision when storing it in the WooCommerce session throws.
	 */
	public function test_verify_session_continues_when_storing_the_session_id_in_the_wc_session_throws(): void {
		$this->spy_on_controller_logging();
		// Creating the order reads the WooCommerce session, so it comes first.
		$order = \WC_Helper_Order::create_order();
		$this->use_throwing_wc_session();

		$this->data_collector->method( 'get_collected_data' )->willReturn( array() );
		$verify_result = VerifyResult::create( FraudDecision::Block, 'resolved-id' );
		$this->api_client->method( 'verify' )->willReturn( $verify_result );
		$this->decision_handler
			->expects( $this->once() )
			->method( 'apply_decision' )
			->with( $verify_result, $this->anything(), null )
			->willReturn( FraudDecision::Block );

		$this->assertSame( FraudDecision::Block, $this->sut->verify_session( 'test-session', 'blocks_checkout', $order->get_id() ) );
		$this->assertSame( 'resolved-id', $this->sut->last_verified_session_id() );
		$this->assertSame( 'resolved-id', wc_get_order( $order->get_id() )->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ) );
		$this->assertLogged(
			'error',
			'Storing the verified session ID in the WooCommerce session failed; continuing verification',
			array(
				'event_source'    => 'blocks_checkout',
				'session_id'      => 'resolved-id',
				'order_id'        => $order->get_id(),
				'hook'            => 'session_id_association',
				'exception_class' => \RuntimeException::class,
			),
			true
		);
	}

	/**
	 * @testdox verify_session() stores the session ID in the WooCommerce session and applies the service decision when storing it on the order throws.
	 */
	public function test_verify_session_continues_when_storing_the_session_id_on_the_order_throws(): void {
		$this->spy_on_controller_logging();
		$order       = \WC_Helper_Order::create_order();
		$throw_on_id = function ( $meta_id, $object_id, $meta_key ): void {
			if ( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY === $meta_key ) {
				throw new \RuntimeException( 'Order meta storage exploded' );
			}
		};

		$this->data_collector->method( 'get_collected_data' )->willReturn( array() );
		$this->api_client->method( 'verify' )->willReturn( VerifyResult::create( FraudDecision::Block, 'resolved-id' ) );
		$this->decision_handler
			->expects( $this->once() )
			->method( 'apply_decision' )
			->willReturn( FraudDecision::Block );

		add_action( 'added_order_meta', $throw_on_id, 10, 3 );
		try {
			$result = $this->sut->verify_session( 'test-session', 'blocks_checkout', $order->get_id() );
		} finally {
			remove_action( 'added_order_meta', $throw_on_id, 10 );
		}

		$this->assertSame( FraudDecision::Block, $result );
		$this->assertSame( 'resolved-id', WC()->session->get( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ) );
		$this->assertLogged(
			'error',
			'Storing the verified session ID on the order failed; continuing verification',
			array(
				'order_id'        => $order->get_id(),
				'hook'            => 'session_id_association',
				'exception_class' => \RuntimeException::class,
			),
			true
		);
	}

	/*
	|--------------------------------------------------------------------------
	| Session ID Persistence Tests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox verify_session() persists session ID to order meta when order_id > 0.
	 */
	public function test_verify_session_persists_session_id_to_order_meta(): void {
		$order = \WC_Helper_Order::create_order();

		$this->stub_successful_verification();

		$this->sut->verify_session( 'bb-session-xyz', 'blocks_checkout', $order->get_id() );

		// Re-read from DB to ensure it was saved.
		$saved_order = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $saved_order );
		$this->assertSame(
			'bb-session-xyz',
			$saved_order->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
	}

	/**
	 * @testdox verify_session() overwrites session ID on order meta when called again.
	 */
	public function test_verify_session_overwrites_session_id_on_order_meta(): void {
		$order = \WC_Helper_Order::create_order();

		$this->stub_successful_verification();

		$this->sut->verify_session( 'first-session', 'blocks_checkout', $order->get_id() );
		$this->sut->verify_session( 'second-session', 'blocks_checkout', $order->get_id() );

		$saved_order = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $saved_order );
		$this->assertSame(
			'second-session',
			$saved_order->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
	}

	/**
	 * @testdox verify_session() stores session ID in WC session when order_id is 0.
	 */
	public function test_verify_session_stores_session_id_in_wc_session(): void {
		$this->stub_successful_verification();

		$this->sut->verify_session( 'bb-session-deferred', 'shortcode_checkout', 0 );

		$this->assertSame(
			'bb-session-deferred',
			WC()->session->get( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
	}

	/**
	 * @testdox persist_session_id_to_order() copies session ID from WC session to order meta.
	 */
	public function test_persist_session_id_to_order_copies_from_session(): void {
		$order = \WC_Helper_Order::create_order();

		// Simulate shortcode checkout: session ID stored in WC session.
		WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, 'deferred-session-abc' );

		$this->sut->persist_session_id_to_order( $order );

		$saved_order = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $saved_order );
		$this->assertSame(
			'deferred-session-abc',
			$saved_order->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
	}

	/** @testdox An explicit response-backed session ID is persisted on the supplied order. */
	public function test_persist_verified_session_id_to_order_uses_explicit_id(): void {
		$order = \WC_Helper_Order::create_order();
		WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, 'unrelated-session' );

		$this->sut->persist_verified_session_id_to_order( 'response-session', $order );

		$saved_order = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $saved_order );
		$this->assertSame(
			'response-session',
			$saved_order->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
		$this->assertSame( 'unrelated-session', WC()->session->get( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ) );
	}

	/**
	 * @testdox persist_session_id_to_order() preserves an existing invalid marker
	 *
	 * @dataProvider submitted_marker_provider
	 *
	 * @param string $marker Stored legacy association.
	 */
	public function test_persist_session_id_to_order_preserves_existing_invalid_marker( string $marker ): void {
		$order = \WC_Helper_Order::create_order();
		WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, $marker );

		$this->sut->persist_session_id_to_order( $order );

		$this->assertSame( $marker, wc_get_order( $order->get_id() )->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ) );
	}

	/**
	 * @testdox persist_session_id_to_order() does nothing when WC session has no session ID.
	 */
	public function test_persist_session_id_to_order_skips_when_session_empty(): void {
		$order = \WC_Helper_Order::create_order();

		$this->sut->persist_session_id_to_order( $order );

		$saved_order = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $saved_order );
		$this->assertSame(
			'',
			$saved_order->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
	}

	/**
	 * @testdox verify_session() gracefully handles invalid order ID when wc_get_order() returns false.
	 */
	public function test_verify_session_handles_invalid_order_id(): void {
		$this->stub_successful_verification();

		$this->sut->verify_session( 'bb-session-invalid-order', 'blocks_checkout', 99999 );

		// Session ID should still be stored in WC session despite invalid order ID.
		$this->assertSame(
			'bb-session-invalid-order',
			WC()->session->get( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
	}

	/**
	 * @testdox verify_session() does not persist session ID when verification fails open.
	 */
	public function test_verify_session_does_not_persist_when_verification_fails(): void {
		$order = \WC_Helper_Order::create_order();
		$order->update_meta_data( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, 'prior-order-id' );
		$order->save_meta_data();
		WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, 'prior-session-id' );

		$this->data_collector
			->method( 'get_collected_data' )
			->willThrowException( new \RuntimeException( 'Collector exploded' ) );

		$this->sut->verify_session( 'bb-session-fail', 'blocks_checkout', $order->get_id() );

		$saved_order = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $saved_order );
		$this->assertSame(
			'prior-order-id',
			$saved_order->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
		$this->assertSame( 'prior-session-id', WC()->session->get( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ) );
	}

	/**
	 * @testdox verify_session() persists the Blackbox-returned session ID on the no-session path.
	 */
	public function test_verify_session_persists_returned_session_id_on_no_session_path(): void {
		$order = \WC_Helper_Order::create_order();

		$this->stub_verification_with_returned_id( 'bb-generated-noss' );

		// No collect ID was sent (collect failed / timed out); Blackbox generated one.
		$this->sut->verify_session( '', 'shortcode_checkout', $order->get_id() );

		$saved_order = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $saved_order );
		$this->assertSame(
			'bb-generated-noss',
			$saved_order->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
		$this->assertSame(
			'bb-generated-noss',
			WC()->session->get( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
	}

	/**
	 * @testdox verify_session() prefers the Blackbox-returned session ID over the request ID (degraded verify).
	 */
	public function test_verify_session_prefers_returned_session_id_over_request_id(): void {
		$order = \WC_Helper_Order::create_order();

		$this->stub_verification_with_returned_id( 'bb-returned-xyz' );

		$this->sut->verify_session( 'collect-abc', 'blocks_checkout', $order->get_id() );

		$saved_order = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $saved_order );
		$this->assertSame(
			'bb-returned-xyz',
			$saved_order->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
		$this->assertSame(
			'bb-returned-xyz',
			WC()->session->get( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
	}

	/**
	 * @testdox verify_session() persists the returned session ID and returns the block on a blocked degraded verify.
	 */
	public function test_verify_session_persists_returned_id_under_block_verdict(): void {
		$order = \WC_Helper_Order::create_order();

		// A tampered request ID degrades; Blackbox creates a new session and blocks it.
		$this->stub_verification_with_returned_id( 'bb-degraded-block', FraudDecision::Block );

		$result = $this->sut->verify_session( 'tampered-collect-id', 'blocks_checkout', $order->get_id() );

		$this->assertSame( FraudDecision::Block, $result );

		// The Blackbox-created ID is what /report must correlate against, not the tampered one.
		$saved_order = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $saved_order );
		$this->assertSame(
			'bb-degraded-block',
			$saved_order->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
		$this->assertSame(
			'bb-degraded-block',
			WC()->session->get( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
	}

	/**
	 * @testdox verify_session() does not attach a prior checkout's session ID to a new order when the current verify has none.
	 */
	public function test_verify_session_does_not_attach_stale_session_id_to_new_order(): void {
		$this->sut->register();

		// A prior checkout left an ID in the WC session.
		WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, 'stale-prior-id' );

		// A no-session verify for the new checkout returns no ID.
		$this->stub_verification_with_returned_id( '' );
		$this->sut->verify_session( '', 'shortcode_checkout', 0 );

		// The new order must not inherit the stale ID.
		$order = \WC_Helper_Order::create_order();
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Test invokes the hook.
		do_action( 'woocommerce_checkout_order_created', $order );

		$saved_order = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $saved_order );
		$this->assertSame(
			'',
			$saved_order->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
	}

	/**
	 * @testdox verify_session() clears current WC and order associations for an empty current result
	 */
	public function test_verify_session_clears_current_associations_for_empty_result(): void {
		$order = \WC_Helper_Order::create_order();
		$order->update_meta_data( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, 'prior-order-id' );
		$order->save_meta_data();
		WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, 'prior-session-id' );

		$this->stub_verification_with_returned_id( '' );

		$this->assertSame( FraudDecision::Allow, $this->sut->verify_session( 'submitted-id', 'blocks_checkout', $order->get_id() ) );
		$this->assertSame( '', WC()->session->get( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ) );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ) );
		$this->assertSame( '', $this->sut->last_verified_session_id() );
	}

	/**
	 * @testdox No-session generated ID survives to order meta via the deferred order-created hook.
	 */
	public function test_no_session_generated_id_reaches_order_meta_via_deferred_hook(): void {
		$this->sut->register();

		$this->stub_verification_with_returned_id( 'bb-generated-deferred' );

		// Shortcode checkout no-session verify: empty collect ID, no order yet.
		$this->sut->verify_session( '', 'shortcode_checkout', 0 );

		// Generated ID landed in the WC session.
		$this->assertSame(
			'bb-generated-deferred',
			WC()->session->get( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);

		// Order is created; the deferred hook copies the ID to order meta for reporting.
		$order = \WC_Helper_Order::create_order();
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Test invokes the hook.
		do_action( 'woocommerce_checkout_order_created', $order );

		$saved_order = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $saved_order );
		$this->assertSame(
			'bb-generated-deferred',
			$saved_order->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY )
		);
	}

	/**
	 * @testdox register() hooks persist_session_id_to_order to woocommerce_checkout_order_created.
	 */
	public function test_register_hooks_deferred_persistence(): void {
		$this->sut->register();

		$this->assertNotFalse(
			has_action( 'woocommerce_checkout_order_created', array( $this->sut, 'persist_session_id_to_order' ) )
		);
	}

	/**
	 * Stub a successful verification pipeline (data collector, API, decision handler).
	 *
	 * The API client stub returns the requested string as response-backed test
	 * data. Production association state still comes only from the result.
	 */
	private function stub_successful_verification(): void {
		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array() );

		$this->api_client
			->method( 'verify' )
			->willReturnCallback(
				function ( string $session_id ) {
					return VerifyResult::create( FraudDecision::Allow, $session_id );
				}
			);

		$this->decision_handler
			->method( 'apply_decision' )
			->willReturn( FraudDecision::Allow );
	}

	/**
	 * Stub a verification pipeline whose verify result carries a specific session ID.
	 *
	 * @param string        $returned_session_id The effective session ID carried in the verify result.
	 * @param FraudDecision $decision            The decision returned by both verify() and apply_decision().
	 */
	private function stub_verification_with_returned_id( string $returned_session_id, FraudDecision $decision = FraudDecision::Allow ): void {
		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array() );

		$this->api_client
			->method( 'verify' )
			->willReturn( VerifyResult::create( $decision, $returned_session_id ) );

		$this->decision_handler
			->method( 'apply_decision' )
			->willReturn( $decision );
	}

	/*
	|--------------------------------------------------------------------------
	| Should Verify Filter Tests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox verify_session() applies a supplied ALLOW and stores its session ID on the order.
	 */
	public function test_verify_session_applies_an_allow_supplied_by_the_filter(): void {
		$order = \WC_Helper_Order::create_order();
		$order->update_meta_data( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, 'prior-order-id' );
		$order->save_meta_data();
		WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, 'prior-session-id' );

		add_filter(
			'woocommerce_fraud_protection_skip_session_verify',
			function () {
				return new SuppliedDecision( FraudDecision::Allow, 'response-session-id' );
			}
		);

		$this->api_client
			->expects( $this->never() )
			->method( 'verify' );

		$result = $this->sut->verify_session( 'test-session', 'blocks_checkout', $order->get_id() );

		$this->assertSame( FraudDecision::Allow, $result );
		$this->assertSame( 'prior-session-id', WC()->session->get( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ) );
		$this->assertSame( 'response-session-id', wc_get_order( $order->get_id() )->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ) );
		$this->assertSame( '', $this->sut->last_verified_session_id() );
		$this->assertLogged( 'info', 'Decision supplied by `woocommerce_fraud_protection_skip_session_verify` filter for source: blocks_checkout' );
	}

	/**
	 * @testdox verify_session() applies a BLOCK supplied by the filter without calling the API.
	 *
	 * The whole reason this filter carries a decision rather than a boolean: a
	 * consumer that already scored this attempt and got a block must be able to say
	 * so. A boolean could only ever mean "do not verify", which reads as allow.
	 */
	public function test_verify_session_applies_a_block_supplied_by_the_filter(): void {
		add_filter(
			'woocommerce_fraud_protection_skip_session_verify',
			function () {
				return new SuppliedDecision( FraudDecision::Block );
			}
		);

		$this->api_client
			->expects( $this->never() )
			->method( 'verify' );

		$result = $this->sut->verify_session( 'test-session', 'blocks_checkout' );

		$this->assertSame( FraudDecision::Block, $result );
	}

	/**
	 * @testdox verify_session() applies a merchant rule that matches the current request instead of a supplied decision, without calling the API.
	 *
	 * The earlier verification can run before the shopper enters the billing email
	 * that a rule matches, such as a payment request sent from the cart.
	 */
	public function test_verify_session_applies_a_matching_rule_instead_of_a_supplied_decision(): void {
		$order = \WC_Helper_Order::create_order();
		$rule  = $this->matching_rule();
		$this->use_real_decision_handler( $rule );
		add_filter(
			'woocommerce_fraud_protection_skip_session_verify',
			fn() => new SuppliedDecision( FraudDecision::Allow, 'response-session-id' )
		);

		$this->data_collector
			->expects( $this->once() )
			->method( 'get_collected_data' )
			->with( $order->get_id() )
			->willReturn( array( 'customer' => array( 'billing_email' => 'someone@example.com' ) ) );
		$this->api_client->expects( $this->never() )->method( 'verify' );

		$result = $this->sut->verify_session( 'test-session', 'blocks_checkout', $order->get_id(), array( 'payment_method' => 'my_gateway' ) );

		$this->assertSame( FraudDecision::Block, $result );
		$this->assertSame(
			array(
				'customer' => array( 'billing_email' => 'someone@example.com' ),
				'source'   => 'blocks_checkout',
				'payment'  => array( 'gateway' => 'my_gateway' ),
			),
			$this->rule_evaluator_input
		);
		$this->assertSame( 'response-session-id', wc_get_order( $order->get_id() )->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ), 'The supplied session ID is still stored on the order' );
		$this->assertLogged( 'info', 'Merchant rule 7 decided the session: "block" (received decision was "allow").' );
	}

	/**
	 * @testdox verify_session() records a rule that replaces a supplied decision without a response-backed session ID with no session ID, not the submitted one.
	 */
	public function test_verify_session_records_no_session_id_for_a_rule_over_a_supplied_decision_without_one(): void {
		$rule           = $this->matching_rule();
		$event_recorder = $this->createMock( SessionEventRecorder::class );
		$event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( VerifyResult::create( FraudDecision::Allow, '' ), FraudDecision::Block, $this->anything(), $rule );
		$this->use_real_decision_handler( $rule, $event_recorder );
		add_filter(
			'woocommerce_fraud_protection_skip_session_verify',
			fn() => new SuppliedDecision( FraudDecision::Allow )
		);
		$this->data_collector->method( 'get_collected_data' )->willReturn( array() );

		$this->assertSame( FraudDecision::Block, $this->sut->verify_session( 'submitted-session', 'add_payment_method' ) );
	}

	/**
	 * @testdox verify_session() applies a merchant rule that matches the current request instead of a supplied decision when applying the rule throws.
	 */
	public function test_verify_session_applies_a_matching_rule_instead_of_a_supplied_decision_when_applying_it_throws(): void {
		$event_recorder = $this->createMock( SessionEventRecorder::class );
		$event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->willThrowException( new \RuntimeException( 'Recorder exploded' ) );
		$this->use_real_decision_handler( $this->matching_rule(), $event_recorder );
		add_filter(
			'woocommerce_fraud_protection_skip_session_verify',
			fn() => new SuppliedDecision( FraudDecision::Allow, 'response-session-id' )
		);
		$this->data_collector->method( 'get_collected_data' )->willReturn( array() );
		$this->api_client->expects( $this->never() )->method( 'verify' );

		$this->assertSame( FraudDecision::Block, $this->sut->verify_session( 'test-session', 'blocks_checkout' ) );
	}

	/**
	 * @testdox verify_session() keeps a supplied decision when no merchant rule matches.
	 */
	public function test_verify_session_keeps_a_supplied_decision_without_a_matching_rule(): void {
		$this->use_real_decision_handler( null );
		add_filter(
			'woocommerce_fraud_protection_skip_session_verify',
			fn() => new SuppliedDecision( FraudDecision::Block )
		);
		$this->data_collector->method( 'get_collected_data' )->willReturn( array() );
		$this->api_client->expects( $this->never() )->method( 'verify' );

		$this->assertSame( FraudDecision::Block, $this->sut->verify_session( 'test-session', 'blocks_checkout' ) );
	}

	/**
	 * @testdox verify_session() applies a supplied decision created without merchant rules, such as a point-of-sale tender, even when a rule matches.
	 */
	public function test_verify_session_applies_a_supplied_decision_without_merchant_rules(): void {
		$this->use_real_decision_handler(
			$this->matching_rule()
		);
		add_filter(
			'woocommerce_fraud_protection_skip_session_verify',
			fn() => new SuppliedDecision( FraudDecision::Allow, null, false )
		);
		$this->data_collector->expects( $this->never() )->method( 'get_collected_data' );
		$this->api_client->expects( $this->never() )->method( 'verify' );

		$this->assertSame( FraudDecision::Allow, $this->sut->verify_session( 'test-session', 'pay_for_order' ) );
		$this->assertNull( $this->rule_evaluator_input, 'The rules are not evaluated' );
	}

	/**
	 * @testdox verify_session() keeps a supplied decision and logs a forwarded warning when the merchant rules cannot be applied.
	 *
	 * A Block, so that keeping the supplied decision differs from failing open.
	 */
	public function test_verify_session_keeps_a_supplied_decision_when_rules_cannot_be_applied(): void {
		add_filter(
			'woocommerce_fraud_protection_skip_session_verify',
			fn() => new SuppliedDecision( FraudDecision::Block )
		);
		$this->data_collector->method( 'get_collected_data' )->willThrowException( new \RuntimeException( 'Broken collector' ) );
		$this->api_client->expects( $this->never() )->method( 'verify' );

		$this->assertSame( FraudDecision::Block, $this->sut->verify_session( 'test-session', 'blocks_checkout' ) );
		$this->assertLogged( 'warning', 'Applying merchant rules to a supplied decision failed; keeping the supplied decision', null, true );
	}

	/**
	 * @testdox verify_session() verifies normally when the filter passes its default through.
	 *
	 * The standard WordPress shape for a consumer with nothing to say: return the
	 * value received. Skipping takes a decision; not skipping takes nothing.
	 */
	public function test_verify_session_proceeds_when_filter_passes_the_default_through(): void {
		add_filter(
			'woocommerce_fraud_protection_skip_session_verify',
			function ( $decision ) {
				return $decision;
			}
		);

		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array() );

		$this->api_client
			->expects( $this->once() )
			->method( 'verify' )
			->willReturn( VerifyResult::create( FraudDecision::Allow, '' ) );

		$this->decision_handler
			->method( 'apply_decision' )
			->willReturn( FraudDecision::Allow );

		$result = $this->sut->verify_session( 'test-session', 'blocks_checkout' );

		$this->assertSame( FraudDecision::Allow, $result );
	}

	/**
	 * @testdox verify_session() ignores a malformed filter return and verifies.
	 *
	 * A bool is the shape this filter's pre-0.1.6 contract used. It must not be
	 * honoured: `true` would otherwise mean "allow", which is the conflation the
	 * decision-carrying contract removed. Null is not a signal either — a
	 * consumer with nothing to say passes the default through instead.
	 *
	 * @dataProvider malformed_filter_returns
	 *
	 * @param mixed $returned What the filter hands back.
	 */
	public function test_verify_session_ignores_a_malformed_filter_return( $returned ): void {
		add_filter(
			'woocommerce_fraud_protection_skip_session_verify',
			function () use ( $returned ) {
				return $returned;
			}
		);

		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array() );

		$this->api_client
			->expects( $this->once() )
			->method( 'verify' )
			->willReturn( VerifyResult::create( FraudDecision::Allow, '' ) );

		$this->decision_handler
			->method( 'apply_decision' )
			->willReturn( FraudDecision::Allow );

		$this->assertSame( FraudDecision::Allow, $this->sut->verify_session( 'test-session', 'blocks_checkout' ) );
	}

	/**
	 * @testdox verify_session() warns about a malformed filter return, wherever in the chain it was made.
	 *
	 * The typed PayPalCompat callback already fails loudly for garbage put in
	 * the chain before it; this warning covers the rest of the chain, so a
	 * miscalling consumer is named in the log regardless of its priority.
	 */
	public function test_verify_session_warns_about_a_malformed_filter_return(): void {
		add_filter(
			'woocommerce_fraud_protection_skip_session_verify',
			function () {
				return 'allow';
			}
		);

		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array() );

		$this->api_client
			->expects( $this->once() )
			->method( 'verify' )
			->willReturn( VerifyResult::create( FraudDecision::Allow, '' ) );

		$this->decision_handler
			->method( 'apply_decision' )
			->willReturn( FraudDecision::Allow );

		$this->sut->verify_session( 'test-session', 'blocks_checkout' );

		$this->assertLogged(
			'warning',
			'`woocommerce_fraud_protection_skip_session_verify` filter returned a non-decision',
			array( 'returned' => 'string' )
		);
	}

	/**
	 * @testdox verify_session() does not warn when the filter chain passes the default through.
	 *
	 * The untouched `false` seed is the one non-decision that is not a miscall;
	 * warning on it would flag every unfiltered checkout.
	 */
	public function test_verify_session_does_not_warn_about_the_untouched_default(): void {
		$spy = $this->spy_on_controller_logging();

		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array() );

		$this->api_client
			->expects( $this->once() )
			->method( 'verify' )
			->willReturn( VerifyResult::create( FraudDecision::Allow, '' ) );

		$this->decision_handler
			->method( 'apply_decision' )
			->willReturn( FraudDecision::Allow );

		$this->sut->verify_session( 'test-session', 'blocks_checkout' );

		$warnings = array_filter(
			$spy->entries,
			function ( array $entry ): bool {
				return false !== strpos( $entry['message'], 'returned a non-decision' );
			}
		);

		$this->assertSame( array(), $warnings, 'The false seed must not be reported as a miscall.' );
	}

	/**
	 * Returns that must never stand in for a verdict.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function malformed_filter_returns(): array {
		return array(
			'true (the pre-0.1.6 skip shape)'  => array( true ),
			'false'                            => array( false ),
			'null'                             => array( null ),
			'the decision as a string'         => array( 'allow' ),
			'a non-actionable decision'        => array( FraudDecision::Challenge ),
			'a non-actionable supplied result' => array( new SuppliedDecision( FraudDecision::Challenge ) ),
			'an unrelated object'              => array( new \stdClass() ),
		);
	}

	/**
	 * @testdox verify_session() proceeds normally when filter callback throws (fail-open).
	 */
	public function test_verify_session_proceeds_when_filter_throws(): void {
		add_filter( // @phpstan-ignore return.missing
			'woocommerce_fraud_protection_skip_session_verify',
			function () {
				throw new \RuntimeException( 'Filter exploded' );
			}
		);

		$this->data_collector // @phpstan-ignore deadCode.unreachable
			->method( 'get_collected_data' )
			->willReturn( array() );

		$this->api_client
			->expects( $this->once() )
			->method( 'verify' )
			->willReturn( VerifyResult::create( FraudDecision::Allow, '' ) );

		$this->decision_handler
			->method( 'apply_decision' )
			->willReturn( FraudDecision::Allow );

		$result = $this->sut->verify_session( 'test-session', 'blocks_checkout' );

		$this->assertSame( FraudDecision::Allow, $result );
		$this->assertLogged( 'warning', '`woocommerce_fraud_protection_skip_session_verify` filter threw' );
	}

	/*
	|--------------------------------------------------------------------------
	| last_verified_session_id() Tests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox last_verified_session_id() carries the effective ID of a completed verification.
	 *
	 * The effective ID is the one the verify resolved — which need not be the
	 * one the caller sent — and the one a caller recording the verification
	 * must key its record by.
	 */
	public function test_last_verified_session_id_returns_the_resolved_id(): void {
		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array() );

		$this->api_client
			->method( 'verify' )
			->willReturn( VerifyResult::create( FraudDecision::Allow, 'resolved-id' ) );

		$this->decision_handler
			->method( 'apply_decision' )
			->willReturn( FraudDecision::Allow );

		$this->sut->verify_session( 'sent-id', 'blocks_checkout' );

		$this->assertSame( 'resolved-id', $this->sut->last_verified_session_id() );
	}

	/**
	 * @testdox last_verified_session_id() is empty after a supplied decision, not a stale earlier ID.
	 */
	public function test_last_verified_session_id_is_empty_after_a_supplied_decision(): void {
		$this->data_collector
			->method( 'get_collected_data' )
			->willReturn( array() );

		$this->api_client
			->method( 'verify' )
			->willReturn( VerifyResult::create( FraudDecision::Allow, 'resolved-id' ) );

		$this->decision_handler
			->method( 'apply_decision' )
			->willReturn( FraudDecision::Allow );

		// A completed verification first, so a stale ID would be there to leak.
		$this->sut->verify_session( 'sent-id', 'blocks_checkout' );

		add_filter(
			'woocommerce_fraud_protection_skip_session_verify',
			function () {
				return new SuppliedDecision( FraudDecision::Block );
			}
		);

		$this->sut->verify_session( 'another-id', 'blocks_checkout' );

		$this->assertSame( '', $this->sut->last_verified_session_id() );
	}

	/**
	 * @testdox last_verified_session_id() is empty after a verification that failed open.
	 */
	public function test_last_verified_session_id_is_empty_after_a_failed_verification(): void {
		$this->data_collector
			->method( 'get_collected_data' )
			->will(
				$this->onConsecutiveCalls(
					$this->returnValue( array() ),
					$this->throwException( new \RuntimeException( 'Collector exploded' ) )
				)
			);

		$this->api_client
			->method( 'verify' )
			->willReturn( VerifyResult::create( FraudDecision::Allow, 'resolved-id' ) );

		$this->decision_handler
			->method( 'apply_decision' )
			->willReturn( FraudDecision::Allow );

		// A completed verification first, so a stale ID would be there to leak.
		$this->sut->verify_session( 'sent-id', 'blocks_checkout' );

		$this->assertSame( FraudDecision::Allow, $this->sut->verify_session( 'another-id', 'blocks_checkout' ) );
		$this->assertSame( '', $this->sut->last_verified_session_id() );
	}

	/**
	 * Get an active merchant rule with id 7 that matches the email someone@example.com.
	 *
	 * @param FraudDecision $action The rule's action.
	 * @return Rule
	 */
	private function matching_rule( FraudDecision $action = FraudDecision::Block ): Rule {
		return Rule::from_row(
			array(
				'id'         => 7,
				'action'     => $action->value,
				'status'     => 'active',
				'position'   => 1,
				'conditions' => '{"field":"email","operator":"equals","value":"someone@example.com"}',
				'created_at' => '2026-09-09 00:00:00',
			)
		);
	}

	/**
	 * Replace the WooCommerce session with one that throws when a value is stored.
	 *
	 * The original session is restored in tearDown().
	 */
	private function use_throwing_wc_session(): void {
		$session = $this->createMock( \WC_Session::class );
		$session->method( 'set' )->willThrowException( new \RuntimeException( 'Session storage exploded' ) );
		WC()->session = $session;
	}

	/**
	 * Verify with a real decision handler whose rule evaluator returns the given rule.
	 *
	 * @param ?Rule                 $matched_rule   The rule the evaluator matches, or null for none.
	 * @param ?SessionEventRecorder $event_recorder The recorder of the decisions, or null for a stub.
	 */
	private function use_real_decision_handler( ?Rule $matched_rule, ?SessionEventRecorder $event_recorder = null ): void {
		$rule_evaluator = $this->createMock( RuleEvaluator::class );
		$rule_evaluator->method( 'evaluate_for_session' )->willReturnCallback(
			function ( array $session_data ) use ( $matched_rule ) {
				$this->rule_evaluator_input = $session_data;
				return $matched_rule;
			}
		);

		$decision_handler = new DecisionHandler();
		$decision_handler->init( $event_recorder ?? $this->createMock( SessionEventRecorder::class ), $rule_evaluator, $this->createMock( AutomaticProtectionSetting::class ), new TestModeExemptionSetting() );
		$this->sut->init(
			$this->data_collector,
			$this->api_client,
			$decision_handler,
			$this->payment_data_resolver,
			$this->session_id_normalizer
		);
	}
}
