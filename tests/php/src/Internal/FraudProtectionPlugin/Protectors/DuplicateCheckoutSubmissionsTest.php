<?php
/**
 * DuplicateCheckoutSubmissionsTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\FraudProtectionPlugin\Protectors;

use Automattic\WooCommerce\FraudProtection\Schemas\FraudDecision;
use Automattic\WooCommerce\FraudProtection\SessionIdNormalizer;
use Automattic\WooCommerce\FraudProtection\SessionVerifier;
use Automattic\WooCommerce\FraudProtection\SuppliedDecision;
use Automattic\WooCommerce\FraudProtection\Tests\FraudProtectionUnitTestCase;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\ApiClient;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\DecisionHandler;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\PaymentDataResolver;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Protectors\DuplicateCheckoutSubmissions;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Schemas\VerifyResult;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionDataCollector;

/**
 * Tests for the DuplicateCheckoutSubmissions class.
 *
 * @covers \Automattic\WooCommerce\Internal\FraudProtectionPlugin\Protectors\DuplicateCheckoutSubmissions
 */
class DuplicateCheckoutSubmissionsTest extends FraudProtectionUnitTestCase {

	/**
	 * The System Under Test.
	 *
	 * @var DuplicateCheckoutSubmissions
	 */
	private DuplicateCheckoutSubmissions $sut;

	/**
	 * Session verifier that calls the mocked service client.
	 *
	 * @var SessionVerifier
	 */
	private SessionVerifier $session_verifier;

	/**
	 * Mock decision handler.
	 *
	 * @var DecisionHandler&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $decision_handler;

	/**
	 * Calls that reached the service client.
	 *
	 * @var int
	 */
	private int $verifications = 0;

	/**
	 * Decision the service returns.
	 *
	 * @var FraudDecision
	 */
	private FraudDecision $service_decision = FraudDecision::Allow;

	/**
	 * Session ID the service returns, or null to return the one it receives.
	 *
	 * @var string|null
	 */
	private ?string $response_session_id = null;

	/**
	 * Whether the service client throws.
	 *
	 * @var bool
	 */
	private bool $service_fails = false;

	/**
	 * Products created by the test.
	 *
	 * @var \WC_Product[]
	 */
	private array $products = array();

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		$api_client = $this->createMock( ApiClient::class );
		$api_client->method( 'verify' )->willReturnCallback(
			function ( string $session_id ): VerifyResult {
				++$this->verifications;
				if ( $this->service_fails ) {
					throw new \RuntimeException( 'Service unavailable' );
				}
				return VerifyResult::create( $this->service_decision, $this->response_session_id ?? $session_id );
			}
		);

		$this->decision_handler = $this->createMock( DecisionHandler::class );
		$this->decision_handler->method( 'prepare_verification' )->willReturn(
			array(
				'context'      => array(),
				'matched_rule' => null,
			)
		);
		$this->decision_handler->method( 'apply_decision' )->willReturnCallback(
			fn( VerifyResult $result ): FraudDecision => $result->decision
		);

		$this->session_verifier = new SessionVerifier();
		$this->session_verifier->init(
			$this->createMock( SessionDataCollector::class ),
			$api_client,
			$this->decision_handler,
			$this->createMock( PaymentDataResolver::class ),
			new SessionIdNormalizer()
		);

		$this->sut = new DuplicateCheckoutSubmissions();
		$this->sut->init( new SessionIdNormalizer(), $this->session_verifier );
		$this->sut->register();

		$this->add_product_to_cart();
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		remove_all_filters( 'woocommerce_fraud_protection_skip_session_verify' );
		WC()->cart->empty_cart();
		WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, null );
		foreach ( $this->products as $product ) {
			$product->delete( true );
		}

		parent::tearDown();
	}

	/**
	 * Decisions a checkout submission can get.
	 *
	 * @return array<string, array{FraudDecision}>
	 */
	public function decision_provider(): array {
		return array(
			'allow' => array( FraudDecision::Allow ),
			'block' => array( FraudDecision::Block ),
		);
	}

	/**
	 * @testdox The same checkout submission arriving again gets the first decision without a new verification.
	 * @dataProvider decision_provider
	 *
	 * @param FraudDecision $decision The decision of the first verification.
	 */
	public function test_repeated_submission_reuses_decision( FraudDecision $decision ): void {
		$this->service_decision = $decision;

		$first = $this->submit( 'session-1' );

		$this->service_decision = FraudDecision::Allow === $decision ? FraudDecision::Block : FraudDecision::Allow;
		$second                 = $this->submit( 'session-1' );

		$this->assertSame( $decision, $first );
		$this->assertSame( $decision, $second, 'The repeated submission should get the first decision' );
		$this->assertSame( 1, $this->verifications, 'The repeated submission should not reach the service' );
		$this->assertLogged( 'info', 'already verified for the same attempt' );
	}

	/**
	 * @testdox A kept decision is reused once only.
	 */
	public function test_kept_decision_is_reused_once(): void {
		$this->submit( 'session-1' );
		$this->submit( 'session-1' );
		$this->submit( 'session-1' );

		$this->assertSame( 2, $this->verifications, 'The third submission should be verified' );
	}

	/**
	 * @testdox A kept decision that another request claimed after this one read it is not reused.
	 */
	public function test_kept_decision_claimed_by_another_request_is_not_reused(): void {
		$transient_name = 'wc_fraud_protection_checkout_decision_' . md5( 'session-1' );
		$this->submit( 'session-1' );
		$record = get_transient( $transient_name );
		// The other request deletes the record after this one read it.
		delete_transient( $transient_name );
		$read_before_claim = fn() => $record;
		add_filter( "pre_transient_{$transient_name}", $read_before_claim );

		try {
			$this->submit( 'session-1' );
		} finally {
			remove_filter( "pre_transient_{$transient_name}", $read_before_claim );
		}

		$this->assertSame( 2, $this->verifications, 'The submission should be verified' );
		$this->assertLogged( 'info', 'Kept checkout decision not reused', array( 'reason' => 'claimed' ) );
	}

	/**
	 * @testdox The reused decision links the attempt's session ID to the WooCommerce session and the order.
	 */
	public function test_reused_decision_links_session_id(): void {
		$order = \WC_Helper_Order::create_order();

		$this->submit( 'session-1', 'blocks_checkout', 'cheque', $order->get_id() );
		WC()->session->set( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY, 'earlier-session' );
		$order->delete_meta_data( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY );
		$order->save_meta_data();

		$this->submit( 'session-1', 'blocks_checkout', 'cheque', $order->get_id() );

		$this->assertSame( 1, $this->verifications );
		$this->assertSame( 'session-1', WC()->session->get( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ) );
		$this->assertSame( 'session-1', wc_get_order( $order->get_id() )->get_meta( SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY ) );
	}

	/**
	 * @testdox The kept decision is still reused when storing its session ID in the WooCommerce session fails.
	 */
	public function test_reused_decision_survives_session_storage_failure(): void {
		$this->submit( 'session-1' );

		$original_session = WC()->session;
		// The same customer's session, restored in the finally block below.
		WC()->session = new class( $original_session->get_customer_id() ) extends \WC_Session_Handler {
			/**
			 * Customer ID of the session.
			 *
			 * @var string
			 */
			private string $session_customer_id;

			/**
			 * Create a session of the given customer.
			 *
			 * @param string $customer_id Customer ID of the session.
			 */
			public function __construct( string $customer_id ) {
				parent::__construct();
				$this->session_customer_id = $customer_id;
			}

			/**
			 * Get the customer ID.
			 *
			 * @return string The customer ID.
			 */
			public function get_customer_id() {
				return $this->session_customer_id;
			}

			/**
			 * Fail to store any value.
			 *
			 * @param string $key   Session key.
			 * @param mixed  $value Value.
			 * @throws \RuntimeException Always.
			 */
			public function set( $key, $value ) {
				throw new \RuntimeException( 'Session storage failed' );
			}
		};

		try {
			$decision = $this->submit( 'session-1' );
		} finally {
			WC()->session = $original_session;
		}

		$this->assertSame( FraudDecision::Allow, $decision );
		$this->assertSame( 1, $this->verifications, 'The repeated submission should not reach the service' );
		$this->assertLogged( 'error', 'Storing the reused session ID in the WooCommerce session failed' );
	}

	/**
	 * @testdox A matching merchant rule still applies to the reused decision.
	 */
	public function test_merchant_rule_applies_to_reused_decision(): void {
		$this->submit( 'session-1' );

		$this->decision_handler
			->expects( $this->once() )
			->method( 'apply_rules_to_supplied_decision' )
			->with( FraudDecision::Allow, 'session-1', $this->anything() )
			->willReturn( FraudDecision::Block );

		$this->assertSame( FraudDecision::Block, $this->submit( 'session-1' ) );
	}

	/**
	 * Changes that make a submission a different attempt.
	 *
	 * @return array<string, array{string}>
	 */
	public function different_attempt_provider(): array {
		return array(
			'other source'     => array( 'source' ),
			'other gateway'    => array( 'gateway' ),
			'other cart items' => array( 'cart' ),
			'other customer'   => array( 'customer' ),
			'other details'    => array( 'details' ),
		);
	}

	/**
	 * @testdox A submission of a different attempt is verified, and uses up the kept decision.
	 * @dataProvider different_attempt_provider
	 *
	 * @param string $change What differs from the first submission.
	 */
	public function test_different_attempt_is_verified( string $change ): void {
		$this->submit( 'session-1' );

		$original_session = WC()->session;
		// The service doesn't return a session ID that was already verified.
		$this->response_session_id = 'new-session';

		try {
			if ( 'cart' === $change ) {
				$this->add_product_to_cart();
			} elseif ( 'customer' === $change ) {
				// A new session without a cookie gets a new guest customer ID.
				WC()->session = new \WC_Session_Handler();
				WC()->session->init_session_cookie();
			}

			$this->submit(
				'session-1',
				'source' === $change ? 'blocks_checkout' : 'shortcode_checkout',
				'gateway' === $change ? 'bacs' : 'cheque',
				0,
				'details' === $change ? 'other@example.com' : 'shopper@example.com'
			);
		} finally {
			WC()->session = $original_session;
		}

		$this->assertSame( 2, $this->verifications, 'The different attempt should be verified' );
		$this->assertLogged( 'info', 'Kept checkout decision not reused', array( 'reason' => $change ) );
		$this->assertFalse( get_transient( 'wc_fraud_protection_checkout_decision_' . md5( 'session-1' ) ), 'The different attempt should use up the kept decision' );

		if ( 'cart' === $change ) {
			WC()->cart->remove_cart_item( (string) array_key_last( WC()->cart->get_cart() ) );
		}
		$this->submit( 'session-1' );

		$this->assertSame( 3, $this->verifications, 'A repeat of the first attempt should be verified once the kept decision is used up' );
	}

	/**
	 * @testdox A repeat after the cart changed is verified, also when a cart quantity can't be encoded.
	 */
	public function test_cart_change_with_unencodable_quantity_is_verified(): void {
		$contents = WC()->cart->get_cart_contents();
		$contents[ array_key_first( $contents ) ]['quantity'] = INF;
		WC()->cart->set_cart_contents( $contents );
		$this->submit( 'session-1' );

		$contents['another-item'] = array_merge( reset( $contents ), array( 'quantity' => 1 ) );
		WC()->cart->set_cart_contents( $contents );
		// The service doesn't return a session ID that was already verified.
		$this->response_session_id = 'new-session';
		$this->submit( 'session-1' );

		$this->assertSame( 2, $this->verifications, 'The changed cart should be verified' );
		$this->assertLogged( 'info', 'Kept checkout decision not reused', array( 'reason' => 'cart' ) );
	}

	/**
	 * @testdox A gateway that posts the checkout again after its own step reuses the decision.
	 */
	public function test_gateway_post_after_its_own_step_reuses_decision(): void {
		$this->submit( 'session-1' );

		$this->submit( 'session-1', 'shortcode_checkout', 'cheque', 0, 'shopper@example.com', array( 'gateway_payment_id' => 'pay_123' ) );

		$this->assertSame( 1, $this->verifications );
	}

	/**
	 * @testdox No decision is kept when the service returns another session ID than the browser sent.
	 */
	public function test_decision_not_kept_for_other_response_session_id(): void {
		$this->response_session_id = 'session-2';

		$this->submit( 'session-1' );
		$this->submit( 'session-1' );

		$this->assertSame( 2, $this->verifications );
	}

	/**
	 * @testdox A failure to keep the decision is forwarded to the platform log, and the decision stands.
	 */
	public function test_keep_failure_is_forwarded(): void {
		$transient_name = 'wc_fraud_protection_checkout_decision_' . md5( 'session-1' );
		$fail           = function (): void {
			throw new \RuntimeException( 'Storage unavailable' );
		};
		add_filter( "pre_set_transient_{$transient_name}", $fail );

		try {
			$decision = $this->submit( 'session-1' );
		} finally {
			remove_filter( "pre_set_transient_{$transient_name}", $fail );
		}

		$this->assertSame( FraudDecision::Allow, $decision );
		$this->assertLogged( 'warning', 'Keeping a checkout decision for a repeated submission failed', null, true );
	}

	/**
	 * @testdox A decision that can't be stored is logged, and the decision stands.
	 */
	public function test_store_failure_is_logged(): void {
		$transient_name = 'wc_fraud_protection_checkout_decision_' . md5( 'session-1' );
		// The database refuses to insert the record.
		$refuse = fn( string $query ): string => str_starts_with( $query, 'INSERT' ) && str_contains( $query, $transient_name ) ? '' : $query;
		add_filter( 'query', $refuse );

		try {
			$decision = $this->submit( 'session-1' );
		} finally {
			remove_filter( 'query', $refuse );
		}

		$this->assertSame( FraudDecision::Allow, $decision );
		$this->assertLogged( 'warning', 'Storing a checkout decision for a repeated submission failed', null, false );
	}

	/**
	 * @testdox No decision is kept when the verification fails open.
	 */
	public function test_decision_not_kept_after_fail_open(): void {
		$this->service_fails = true;
		$this->submit( 'session-1' );
		$this->service_fails = false;

		$this->submit( 'session-1' );

		$this->assertSame( 2, $this->verifications );
	}

	/**
	 * @testdox A decision that a callback at the default priority supplies, such as a gateway request's, stands, and leaves the kept decision for the next repeat.
	 */
	public function test_earlier_supplied_decision_stands(): void {
		$this->submit( 'session-1' );
		$gateway_decision = fn() => new SuppliedDecision( FraudDecision::Block );
		add_filter( 'woocommerce_fraud_protection_skip_session_verify', $gateway_decision );

		try {
			$first_repeat = $this->submit( 'session-1' );
		} finally {
			remove_filter( 'woocommerce_fraud_protection_skip_session_verify', $gateway_decision );
		}

		$this->assertSame( FraudDecision::Block, $first_repeat, 'The earlier callback\'s decision should stand' );
		$this->assertSame( FraudDecision::Allow, $this->submit( 'session-1' ), 'The next repeat should reuse the kept decision' );
		$this->assertSame( 1, $this->verifications );
	}

	/**
	 * Stored records that can't be used.
	 *
	 * @return array<string, array{callable(array): mixed}>
	 */
	public function unusable_record_provider(): array {
		return array(
			'not an array'       => array( fn( array $record ): string => $record['decision'] ),
			'no gateway'         => array(
				function ( array $record ): array {
					unset( $record['gateway'] );
					return $record;
				},
			),
			'no cart hash'       => array(
				function ( array $record ): array {
					unset( $record['cart_hash'] );
					return $record;
				},
			),
			'non-string source'  => array( fn( array $record ): array => array_merge( $record, array( 'source' => 1 ) ) ),
			'unknown decision'   => array( fn( array $record ): array => array_merge( $record, array( 'decision' => 'maybe' ) ) ),
			'non-string details' => array( fn( array $record ): array => array_merge( $record, array( 'details' => array() ) ) ),
		);
	}

	/**
	 * @testdox An unusable stored record is dropped and the submission is verified.
	 * @dataProvider unusable_record_provider
	 *
	 * @param callable $spoil Turns the kept record into an unusable one.
	 */
	public function test_unusable_record_is_verified( callable $spoil ): void {
		$transient_name = 'wc_fraud_protection_checkout_decision_' . md5( 'session-1' );
		$this->submit( 'session-1' );
		set_transient( $transient_name, $spoil( get_transient( $transient_name ) ), MINUTE_IN_SECONDS );
		// The service doesn't return a session ID that was already verified.
		$this->response_session_id = 'new-session';

		$this->submit( 'session-1' );

		$this->assertSame( 2, $this->verifications, 'The submission should be verified' );
		$this->assertLogged( 'info', 'Kept checkout decision not reused', array( 'reason' => 'invalid_record' ) );
		$this->assertFalse( get_transient( $transient_name ), 'The unusable record should be dropped' );
	}

	/**
	 * Verify a checkout submission and keep its decision, as the checkout protectors do.
	 *
	 * @param string $session_id   Session ID the browser sent.
	 * @param string $source       Verification source.
	 * @param string $gateway      Gateway ID.
	 * @param int    $order_id     Order ID, or 0 before the order exists.
	 * @param string $email        Billing email.
	 * @param array  $payment_data The gateway's payment fields.
	 * @return FraudDecision The decision.
	 */
	private function submit( string $session_id, string $source = 'shortcode_checkout', string $gateway = 'cheque', int $order_id = 0, string $email = 'shopper@example.com', array $payment_data = array() ): FraudDecision {
		$request_data = array(
			'payment_method'   => $gateway,
			'payment_data'     => $payment_data,
			'billing_address'  => array(
				'first_name' => 'Jane',
				'email'      => $email,
				'country'    => 'US',
			),
			'shipping_address' => array(
				'first_name' => 'Jane',
				'country'    => 'US',
			),
		);
		$decision     = $this->session_verifier->verify_session( $session_id, $source, $order_id, $request_data );
		$this->sut->keep_decision( $source, $session_id, $decision, $request_data );

		return $decision;
	}

	/**
	 * Add a new product to the cart.
	 */
	private function add_product_to_cart(): void {
		$product          = \WC_Helper_Product::create_simple_product();
		$this->products[] = $product;
		WC()->cart->add_to_cart( $product->get_id() );
	}
}
