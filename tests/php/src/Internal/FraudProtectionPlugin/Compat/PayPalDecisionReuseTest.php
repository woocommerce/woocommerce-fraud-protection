<?php
/**
 * PayPalDecisionReuseTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\FraudProtectionPlugin\Compat;

use Automattic\WooCommerce\FraudProtection\FraudProtectionFeature;
use Automattic\WooCommerce\FraudProtection\Schemas\FraudDecision;
use Automattic\WooCommerce\FraudProtection\SessionIdNormalizer;
use Automattic\WooCommerce\FraudProtection\SuppliedDecision;
use Automattic\WooCommerce\FraudProtection\Tests\FraudProtectionUnitTestCase;
use Automattic\WooCommerce\FraudProtection\Tests\Support\FakeNativeGateway;
use Automattic\WooCommerce\FraudProtection\Tests\Support\FakePayPalOrder;
use Automattic\WooCommerce\FraudProtection\Tests\Support\PayPalSubscriptionsStub;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\GatewayNativeSupport;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\PayPalCompat;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\PayPalDecisionReuse;

/**
 * Tests for PayPal setup-token decision reuse.
 *
 * @covers \Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\PayPalDecisionReuse
 */
class PayPalDecisionReuseTest extends FraudProtectionUnitTestCase {

	/**
	 * WooCommerce session key of the setup-token record.
	 */
	private const RECORD_KEY = '_fraud_protection_paypal_verification';

	/** @var PayPalDecisionReuse Component under test. */
	private PayPalDecisionReuse $decision_reuse;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		if ( ! class_exists( 'WC_Subscriptions' ) ) {
			class_alias( PayPalSubscriptionsStub::class, 'WC_Subscriptions' );
		}
		$this->decision_reuse = new PayPalDecisionReuse();
		$this->decision_reuse->init( new SessionIdNormalizer(), new GatewayNativeSupport() );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		$session = $this->get_original_woocommerce_session();
		if ( $session ) {
			$session->set( 'ppcp', null );
			$session->set( self::RECORD_KEY, null );
			$session->set( '_fraud_protection_paypal_verified_session_id', null );
		}
		parent::tearDown();
	}

	/** Test supplied-decision filter registration. */
	public function test_register_hooks(): void {
		$this->decision_reuse->register();

		$this->assertSame(
			10,
			has_filter( 'woocommerce_fraud_protection_skip_session_verify', array( $this->decision_reuse, 'supply_decision_for_paypal_express' ) )
		);
	}

	/*
	|--------------------------------------------------------------------------
	| Native support
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox A setup-token decision is still reused while only native checkout support is declared, because PayPalCompat still verified that request.
	 */
	public function test_reuses_setup_token_decision_with_checkout_only_declaration(): void {
		$this->register_payment_gateways( new FakeNativeGateway( 'ppcp-gateway', array( FraudProtectionFeature::CHECKOUT ) ) );
		$this->record_setup_verification();

		$result = $this->decision_reuse->supply_decision_for_paypal_express( false, 'blocks_checkout', $this->request(), 'response-session' );

		$this->assertInstanceOf( SuppliedDecision::class, $result );
		$this->assertSame( FraudDecision::Allow, $result->decision );
	}

	/**
	 * @testdox A setup-token decision is still reused when only another PayPal gateway declares the feature that the main gateway lacks, as PayPalCompat still verified the request.
	 */
	public function test_reuses_setup_token_decision_when_only_another_paypal_gateway_completes_the_declarations(): void {
		$this->register_payment_gateways(
			new FakeNativeGateway( 'ppcp-gateway', array( FraudProtectionFeature::CHECKOUT ) ),
			new FakeNativeGateway( 'ppcp-credit-card-gateway', array( FraudProtectionFeature::ADD_PAYMENT_METHOD ) )
		);
		$this->record_setup_verification();

		$result = $this->decision_reuse->supply_decision_for_paypal_express( false, 'blocks_checkout', $this->request( 'ppcp-credit-card-gateway' ), 'response-session' );

		$this->assertInstanceOf( SuppliedDecision::class, $result );
		$this->assertSame( FraudDecision::Allow, $result->decision );
	}

	/**
	 * @testdox A setup-token decision is left alone once native checkout and add-payment-method support are both declared.
	 */
	public function test_stands_aside_for_setup_token_decision_when_both_features_are_declared(): void {
		$this->register_payment_gateways( new FakeNativeGateway( 'ppcp-gateway', array( FraudProtectionFeature::CHECKOUT, FraudProtectionFeature::ADD_PAYMENT_METHOD ) ) );
		$this->record_setup_verification();

		$this->assertFalse( $this->decision_reuse->supply_decision_for_paypal_express( false, 'blocks_checkout', $this->request(), 'response-session' ) );
		$record = WC()->session->get( self::RECORD_KEY );
		$this->assertIsArray( $record );
		$this->assertFalse( $record['used'] );
	}

	/*
	|--------------------------------------------------------------------------
	| Supplying the decision
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox The checkout that completes a setup-token request reuses its decision once, with the response-backed session ID.
	 *
	 * @dataProvider checkout_source_provider
	 *
	 * @param string $source        Source of the checkout.
	 * @param string $second_source Source of a later checkout.
	 */
	public function test_setup_record_supplies_once( string $source, string $second_source ): void {
		$this->record_setup_verification();

		$first = $this->decision_reuse->supply_decision_for_paypal_express( false, $source, $this->request(), 'response-session' );

		$this->assertInstanceOf( SuppliedDecision::class, $first );
		$this->assertSame( FraudDecision::Allow, $first->decision );
		$this->assertSame( 'response-session', $first->session_id_for_order );
		$this->assertFalse( $this->decision_reuse->supply_decision_for_paypal_express( false, $second_source, $this->request(), 'response-session' ) );
	}

	/** @return array<string, array{string, string}> */
	public function checkout_source_provider(): array {
		return array(
			'classic checkout' => array( 'shortcode_checkout', 'blocks_checkout' ),
			'block checkout'   => array( 'blocks_checkout', 'shortcode_checkout' ),
		);
	}

	/**
	 * @testdox The verifications of PayPal's own requests preserve an incoming decision and leave the setup-token record for the checkout.
	 *
	 * @dataProvider protected_paypal_request_source_provider
	 *
	 * @param string $source Source of PayPal's request.
	 */
	public function test_protected_paypal_request_sources_preserve_supplied_decision( string $source ): void {
		$this->record_setup_verification();
		$supplied = new SuppliedDecision( FraudDecision::Block );

		$this->assertSame( $supplied, $this->decision_reuse->supply_decision_for_paypal_express( $supplied, $source, $this->request(), 'response-session' ) );
		$this->assertInstanceOf( SuppliedDecision::class, $this->decision_reuse->supply_decision_for_paypal_express( false, 'blocks_checkout', $this->request(), 'response-session' ) );
	}

	/** @return array<string, array{string}> */
	public function protected_paypal_request_source_provider(): array {
		return array(
			'create order' => array( PayPalCompat::ORDER_CREATION_SOURCE ),
			'setup token'  => array( PayPalCompat::SETUP_TOKEN_CREATION_SOURCE ),
			'vault order'  => array( PayPalCompat::VAULT_ORDER_CREATION_SOURCE ),
		);
	}

	/**
	 * @testdox Setup records reject sources other than the checkout, and are retired.
	 *
	 * @dataProvider disallowed_setup_source_provider
	 *
	 * @param string $disallowed_source Test value.
	 */
	public function test_setup_record_rejects_non_checkout_sources( string $disallowed_source ): void {
		$this->record_setup_verification();

		$this->assert_incoming_decision_is_preserved( $disallowed_source, $this->request(), 'response-session' );
		$this->assertNull( WC()->session->get( self::RECORD_KEY ) );
	}

	/** @return array<string, array{string}> */
	public function disallowed_setup_source_provider(): array {
		return array(
			'pay for order'                => array( 'pay_for_order' ),
			'add payment method'           => array( 'add_payment_method' ),
			'subscriptions change payment' => array( 'subscriptions_change_payment' ),
		);
	}

	/**
	 * @testdox A record left by an earlier version for a PayPal order is not reused, and is retired.
	 */
	public function test_order_record_from_earlier_version_is_not_reused(): void {
		$this->set_setup_cart( 'cart-hash' );
		$this->set_verification_record( origin: PayPalCompat::ORDER_CREATION_SOURCE, session_id: 'response-session' );
		WC()->session->set( 'ppcp', array( 'order' => new FakePayPalOrder( 'PP-123' ) ) );

		$this->assertFalse( $this->decision_reuse->supply_decision_for_paypal_express( false, 'blocks_checkout', $this->request(), 'response-session' ) );
		$this->assertNull( WC()->session->get( self::RECORD_KEY ) );
	}

	/**
	 * @testdox A session ID that does not match the recorded one is not answered for.
	 */
	public function test_supply_defers_when_session_id_does_not_match(): void {
		$this->record_setup_verification();

		$this->assertFalse( $this->ask( 'blocks_checkout', 'ppcp-gateway', 'new-session' ) );
		$this->assertNull( WC()->session->get( self::RECORD_KEY ) );
	}

	/**
	 * @testdox Two empty session IDs are not a match.
	 */
	public function test_supply_defers_when_both_session_ids_are_empty(): void {
		$this->set_setup_cart( 'cart-hash' );
		$this->set_verification_record( session_id: '' );

		$this->assertFalse( $this->ask( 'blocks_checkout', 'ppcp-gateway', '' ) );
	}

	/**
	 * @testdox A ppcp-* flow with nothing recorded is not answered for.
	 */
	public function test_supply_defers_for_paypal_without_anything_recorded(): void {
		$this->assertFalse( $this->ask( 'blocks_checkout', 'ppcp-gateway', 'some-session-id' ) );
	}

	/**
	 * @testdox A record under the retired pre-0.1.6 session key is not read.
	 */
	public function test_supply_ignores_a_record_under_the_retired_session_key(): void {
		WC()->session->set( '_fraud_protection_paypal_verified_session_id', 'test-session-abc' );

		$this->assertFalse( $this->ask( 'blocks_checkout', 'ppcp-credit-card-gateway', 'test-session-abc' ) );
	}

	/**
	 * @testdox A record this code could not have written is not answered from.
	 */
	public function test_supply_defers_when_the_record_is_malformed(): void {
		WC()->session->set(
			self::RECORD_KEY,
			array(
				'session_id'  => 'some-session-id',
				'stand_downs' => 0,
				'decision'    => 'block',
			)
		);

		$this->assert_incoming_decision_is_preserved( 'blocks_checkout', $this->request(), 'some-session-id' );
	}

	/**
	 * @testdox A non-PayPal gateway is never answered for.
	 */
	public function test_supply_defers_for_non_paypal_gateway(): void {
		$this->record_setup_verification();

		$this->assertFalse( $this->ask( 'blocks_checkout', 'stripe', 'response-session' ) );
	}

	/**
	 * @testdox A non-string payment method defers and preserves the incoming value.
	 */
	public function test_supply_defers_for_non_string_payment_method(): void {
		$this->assert_incoming_decision_is_preserved( 'blocks_checkout', array( 'payment_method' => array( 'ppcp-gateway' ) ), 'some-session-id' );
	}

	/**
	 * @testdox An earlier consumer's decision is passed through when this class defers.
	 */
	public function test_supply_passes_an_earlier_decision_through_when_it_defers(): void {
		$this->assert_incoming_decision_is_preserved( 'blocks_checkout', array( 'payment_method' => 'stripe' ), 'some-session-id' );
	}

	/**
	 * @testdox The record answers at this callback's priority, over an earlier consumer's Allow.
	 */
	public function test_supply_answers_from_its_record_over_an_earlier_decision(): void {
		$this->set_setup_cart( 'cart-hash' );
		$this->set_verification_record( decision: FraudDecision::Block );

		$returned = $this->decision_reuse->supply_decision_for_paypal_express( new SuppliedDecision( FraudDecision::Allow ), 'blocks_checkout', $this->request(), 'response-session' );

		$this->assertInstanceOf( SuppliedDecision::class, $returned );
		$this->assertSame( FraudDecision::Block, $returned->decision );
	}

	/**
	 * @testdox A recorded Allow never replaces an earlier consumer's Block, and the record is used up.
	 */
	public function test_recorded_allow_keeps_an_earlier_block(): void {
		$this->record_setup_verification();
		$earlier = new SuppliedDecision( FraudDecision::Block );

		$this->assertSame( $earlier, $this->decision_reuse->supply_decision_for_paypal_express( $earlier, 'blocks_checkout', $this->request(), 'response-session' ) );
		$this->assertFalse( $this->decision_reuse->supply_decision_for_paypal_express( false, 'blocks_checkout', $this->request(), 'response-session' ), 'The record was used up' );
	}

	/** @testdox A final record read failure preserves the incoming decision and retires stored state. */
	public function test_supply_read_failure_preserves_incoming_decision_and_retires(): void {
		$session = $this->createMock( \WC_Session::class );
		$session->method( 'get' )->willThrowException( new \RuntimeException( 'session read unavailable' ) );
		$session->expects( $this->once() )->method( 'set' )->with( self::RECORD_KEY, null );
		WC()->session = $session;
		$incoming     = new SuppliedDecision( FraudDecision::Block );

		$returned = $this->decision_reuse->supply_decision_for_paypal_express( $incoming, 'blocks_checkout', $this->request(), 'response-session' );

		$this->assertSame( $incoming, $returned );
		$this->assertLogged(
			'warning',
			'Reading or consuming the PayPal request verification record failed',
			array(
				'event_source'      => 'blocks_checkout',
				'exception_class'   => 'RuntimeException',
				'exception_message' => 'session read unavailable',
			)
		);
	}

	/** @testdox A final used-state write failure preserves the incoming decision and retires stored state. */
	public function test_supply_write_failure_preserves_incoming_decision_and_retires(): void {
		$this->set_setup_cart( 'cart-hash' );
		$record                  = array(
			'origin'     => PayPalCompat::SETUP_TOKEN_CREATION_SOURCE,
			'session_id' => 'response-session',
			'decision'   => FraudDecision::Allow,
			'used'       => false,
			'cart_hash'  => 'cart-hash',
		);
		$expected_record         = $record;
		$expected_record['used'] = true;
		$session                 = $this->createMock( \WC_Session::class );
		$write_count             = 0;
		$session->method( 'get' )->willReturn( $record );
		$session->expects( $this->exactly( 2 ) )->method( 'set' )->willReturnCallback(
			function ( string $key, $value ) use ( $expected_record, &$write_count ): void {
				$this->assertSame( self::RECORD_KEY, $key );
				++$write_count;
				if ( 1 === $write_count ) {
					$this->assertSame( $expected_record, $value );
					throw new \RuntimeException( 'session write unavailable' );
				}

				$this->assertNull( $value );
			}
		);
		WC()->session = $session;
		$incoming     = new SuppliedDecision( FraudDecision::Block );

		$returned = $this->decision_reuse->supply_decision_for_paypal_express( $incoming, 'blocks_checkout', $this->request(), 'response-session' );

		$this->assertSame( $incoming, $returned );
		$this->assertLogged(
			'warning',
			'Reading or consuming the PayPal request verification record failed',
			array(
				'event_source'      => 'blocks_checkout',
				'session_id'        => 'response-session',
				'exception_class'   => 'RuntimeException',
				'exception_message' => 'session write unavailable',
			)
		);
	}

	/**
	 * @testdox A malformed value in the chain fails loudly instead of being silently ignored.
	 */
	public function test_supply_rejects_a_malformed_earlier_value_loudly(): void {
		$this->expectException( \TypeError::class );

		$this->decision_reuse->supply_decision_for_paypal_express( 'allow', 'blocks_checkout', $this->request(), 'some-session-id' );
	}

	/*
	|--------------------------------------------------------------------------
	| Recording the decision
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox The record uses the response-backed session ID, not the submitted one.
	 */
	public function test_record_uses_the_response_backed_session_id(): void {
		$this->set_setup_cart( 'cart-hash' );
		$this->decision_reuse->record_verification( 'resolved-session', FraudDecision::Allow, true );

		$record = WC()->session->get( self::RECORD_KEY );
		$this->assertIsArray( $record );
		$this->assertSame( 'resolved-session', $record['session_id'] );
		$this->assertSame( FraudDecision::Allow, $this->ask( 'blocks_checkout', 'ppcp-gateway', 'resolved-session' ) );
	}

	/**
	 * @testdox No record remains when the verification can't be matched later.
	 *
	 * @dataProvider unstorable_verification_provider
	 *
	 * @param string        $session_id       Response-backed session ID.
	 * @param FraudDecision $decision         Applied decision.
	 * @param bool          $can_store_result Whether the submitted session ID can identify the response.
	 */
	public function test_unstorable_verification_removes_the_record( string $session_id, FraudDecision $decision, bool $can_store_result ): void {
		$this->record_setup_verification();

		$this->assertFalse( $this->decision_reuse->record_verification( $session_id, $decision, $can_store_result ) );
		$this->assertNull( WC()->session->get( self::RECORD_KEY ) );
	}

	/** @return array<string, array{string, FraudDecision, bool}> */
	public function unstorable_verification_provider(): array {
		return array(
			'no response-backed session ID' => array( '', FraudDecision::Allow, true ),
			'unusable submitted session ID' => array( 'response-session', FraudDecision::Allow, false ),
			'non-actionable decision'       => array( 'response-session', FraudDecision::Challenge, true ),
		);
	}

	/**
	 * @testdox Exact-session replay normalizes a stored session ID written before the byte limit.
	 */
	public function test_exact_session_replay_normalizes_legacy_stored_session_id(): void {
		$normalized = str_repeat( 'a', 255 );
		$this->set_setup_cart( 'cart-hash' );
		$this->set_verification_record( session_id: $normalized . 'b', decision: FraudDecision::Block );

		$this->assertSame( FraudDecision::Block, $this->ask( 'blocks_checkout', 'ppcp-gateway', $normalized ) );
		$stored_record = WC()->session->get( self::RECORD_KEY );
		$this->assertSame( $normalized, $stored_record['session_id'] );
		$this->assertTrue( $stored_record['used'] );
	}

	/**
	 * @testdox Invalid stored session IDs do not match a submitted session ID.
	 *
	 * @dataProvider invalid_stored_session_id_provider
	 *
	 * @param string $stored_session_id    Test value.
	 * @param string $submitted_session_id Test value.
	 */
	public function test_invalid_stored_session_id_does_not_match_submitted_session( string $stored_session_id, string $submitted_session_id ): void {
		$this->set_setup_cart( 'cart-hash' );
		$this->set_verification_record( session_id: $stored_session_id );

		$incoming = '' === $submitted_session_id ? new SuppliedDecision( FraudDecision::Block ) : false;
		$returned = $this->decision_reuse->supply_decision_for_paypal_express( $incoming, 'blocks_checkout', $this->request(), $submitted_session_id );

		$this->assertSame( $incoming, $returned );
		$this->assertNull( WC()->session->get( self::RECORD_KEY ) );
	}

	/** @return array<string, array{string, string}> */
	public function invalid_stored_session_id_provider(): array {
		return array(
			'single dot'            => array( '.', 'wcfp-invalid-characters' ),
			'double dot'            => array( '..', 'wcfp-invalid-characters' ),
			'empty submitted value' => array( '.', '' ),
			'reserved marker'       => array( 'wcfp-invalid-array', '' ),
		);
	}

	/**
	 * @testdox Setup records require each material eligibility fact at final use.
	 *
	 * @dataProvider setup_eligibility_provider
	 *
	 * @param string $total         Test value.
	 * @param bool   $is_empty      Test value.
	 * @param bool   $needs_payment Test value.
	 * @param mixed  $plan_metadata PayPal plan metadata.
	 * @param string $cart_hash     Test value.
	 * @param bool   $can_store     Test value.
	 */
	public function test_setup_record_rechecks_material_eligibility( string $total, bool $is_empty, bool $needs_payment, $plan_metadata, string $cart_hash, bool $can_store ): void {
		unset( $can_store );
		$this->record_setup_verification();

		$this->set_setup_cart( $cart_hash, $this->setup_cart_items( $plan_metadata ), $needs_payment, $total, $is_empty );

		$this->assertFalse( $this->decision_reuse->supply_decision_for_paypal_express( false, 'blocks_checkout', $this->request(), 'response-session' ) );
	}

	/** @return array<string, array{string, bool, bool, mixed, string, bool}> */
	public function setup_eligibility_provider(): array {
		return array(
			'positive total'             => array( '1', false, true, null, 'cart-hash', false ),
			'empty cart'                 => array( '0', true, true, null, 'cart-hash', false ),
			'payment not needed'         => array( '0', false, false, null, 'cart-hash', false ),
			'scalar PayPal-managed plan' => array( '0', false, true, 'plan-id', 'cart-hash', false ),
			'array PayPal-managed plan'  => array( '0', false, true, array( 'plan-id' ), 'cart-hash', false ),
			'empty cart hash'            => array( '0', false, true, null, '', false ),
			'changed cart hash'          => array( '0', false, true, null, 'changed-hash', true ),
		);
	}

	/**
	 * @testdox Setup cart eligibility controls record storage.
	 *
	 * @dataProvider setup_eligibility_provider
	 *
	 * @param string $total         Test value.
	 * @param bool   $is_empty      Test value.
	 * @param bool   $needs_payment Test value.
	 * @param mixed  $plan_metadata PayPal plan metadata.
	 * @param string $cart_hash     Test value.
	 * @param bool   $can_store     Test value.
	 */
	public function test_setup_cart_eligibility_controls_record_storage( string $total, bool $is_empty, bool $needs_payment, $plan_metadata, string $cart_hash, bool $can_store ): void {
		$this->set_setup_cart( $cart_hash, $this->setup_cart_items( $plan_metadata ), $needs_payment, $total, $is_empty );
		$this->decision_reuse->record_verification( 'response-session', FraudDecision::Allow, true );

		$record = WC()->session->get( self::RECORD_KEY );
		if ( $can_store ) {
			$this->assertIsArray( $record );
			$this->assertSame( $cart_hash, $record['cart_hash'] );
		} else {
			$this->assertNull( $record );
		}
	}

	/** @testdox Setup record storage initializes the cart before checking its payment requirement. */
	public function test_setup_record_initializes_cart_totals(): void {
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

		$this->decision_reuse->record_verification( 'response-session', FraudDecision::Allow, true );

		$record = WC()->session->get( self::RECORD_KEY );
		$this->assertIsArray( $record );
		$this->assertSame( 'cart-hash', $record['cart_hash'] );
	}

	/**
	 * Drive the filter callback the way SessionVerifier does.
	 *
	 * @param string $source         Source identifier.
	 * @param string $payment_method Gateway id on the request.
	 * @param string $session_id     Blackbox session ID on the request.
	 * @return mixed A FraudDecision when answered, false when deferred.
	 */
	private function ask( string $source, string $payment_method, string $session_id ) {
		$supplied_decision = $this->decision_reuse->supply_decision_for_paypal_express( false, $source, $this->request( $payment_method ), $session_id );

		return $supplied_decision instanceof SuppliedDecision ? $supplied_decision->decision : false;
	}

	/**
	 * Assert that a deferral preserves the exact incoming decision object.
	 *
	 * @param string $source       Verification source.
	 * @param array  $request_data Request data.
	 * @param string $session_id   Submitted session ID.
	 */
	private function assert_incoming_decision_is_preserved( string $source, array $request_data, string $session_id ): void {
		$incoming = new SuppliedDecision( FraudDecision::Block );

		$this->assertSame(
			$incoming,
			$this->decision_reuse->supply_decision_for_paypal_express( $incoming, $source, $request_data, $session_id )
		);
	}

	/**
	 * Request data of a checkout paid with a PayPal gateway.
	 *
	 * @param string $payment_method The gateway.
	 * @return array
	 */
	private function request( string $payment_method = 'ppcp-gateway' ): array {
		return array( 'payment_method' => $payment_method );
	}

	/** Store a setup-token verification for an eligible cart. */
	private function record_setup_verification(): void {
		$this->set_setup_cart( 'cart-hash' );
		$this->decision_reuse->record_verification( 'response-session', FraudDecision::Allow, true );
	}

	/**
	 * Store a PayPal verification record directly.
	 *
	 * @param string        $origin     Verification origin.
	 * @param string        $session_id Response-backed session ID.
	 * @param FraudDecision $decision   Recorded decision.
	 * @param bool          $used       Whether the shared use is spent.
	 */
	private function set_verification_record(
		string $origin = PayPalCompat::SETUP_TOKEN_CREATION_SOURCE,
		string $session_id = 'response-session',
		FraudDecision $decision = FraudDecision::Allow,
		bool $used = false
	): void {
		WC()->session->set(
			self::RECORD_KEY,
			array(
				'origin'     => $origin,
				'session_id' => $session_id,
				'decision'   => $decision,
				'used'       => $used,
				'cart_hash'  => 'cart-hash',
			)
		);
	}

	/**
	 * Build cart items with controlled PayPal plan metadata.
	 *
	 * @param mixed $plan_metadata PayPal plan metadata.
	 * @return array<int, array{data: \WC_Product}>
	 */
	private function setup_cart_items( $plan_metadata ): array {
		if ( null === $plan_metadata ) {
			return array();
		}

		$product = $this->createMock( \WC_Product::class );
		$product->method( 'get_meta' )->with( 'ppcp_subscription_plan' )->willReturn( $plan_metadata );

		return array( array( 'data' => $product ) );
	}

	/**
	 * Set a controlled eligible setup cart.
	 *
	 * @param string $hash          Cart hash.
	 * @param array  $items         Cart items.
	 * @param bool   $needs_payment Whether the cart needs a payment method.
	 * @param mixed  $total         Cart total.
	 * @param bool   $is_empty      Whether the cart is empty.
	 */
	private function set_setup_cart( string $hash, array $items = array(), bool $needs_payment = true, $total = '0', bool $is_empty = false ): void {
		$cart = $this->getMockBuilder( \WC_Cart::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'is_empty', 'get_total', 'needs_payment', 'get_cart', 'get_cart_hash', 'calculate_totals' ) )
			->getMock();
		$cart->method( 'is_empty' )->willReturn( $is_empty );
		$cart->method( 'get_total' )->willReturn( $total );
		$cart->method( 'needs_payment' )->willReturn( $needs_payment );
		$cart->method( 'get_cart' )->willReturn( $items );
		$cart->method( 'get_cart_hash' )->willReturn( $hash );
		WC()->cart = $cart;
	}
}
