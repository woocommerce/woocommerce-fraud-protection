<?php
/**
 * SquarePaymentDataCompatTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\FraudProtectionPlugin\Compat;

use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\GatewayNativeSupport;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\SquarePaymentDataCompat;
use Automattic\WooCommerce\FraudProtection\FraudProtectionFeature;
use Automattic\WooCommerce\FraudProtection\GatewayPaymentData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentInstrumentData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentMethodData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentMode;
use Automattic\WooCommerce\FraudProtection\Tests\FraudProtectionUnitTestCase;
use Automattic\WooCommerce\FraudProtection\Tests\Support\FakeNativeGateway;

// Stub wc_square() in the global namespace if not loaded.
require_once __DIR__ . '/../../../../stubs/wc-square.php';

/**
 * Tests for the SquarePaymentDataCompat class.
 *
 * @covers \Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\SquarePaymentDataCompat
 */
class SquarePaymentDataCompatTest extends FraudProtectionUnitTestCase {

	/**
	 * The System Under Test.
	 *
	 * @var SquarePaymentDataCompat
	 */
	private SquarePaymentDataCompat $sut;

	/**
	 * The gateway payment data service that the compatibility layer registers with.
	 *
	 * @var GatewayPaymentData
	 */
	private GatewayPaymentData $gateway_payment_data;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->gateway_payment_data = new GatewayPaymentData();
		$this->gateway_payment_data->init( new GatewayNativeSupport() );

		$this->sut = new SquarePaymentDataCompat();
		$this->sut->init( $this->gateway_payment_data );
		$this->sut->register();
	}

	/**
	 * Clean up after each test.
	 */
	public function tearDown(): void {
		\WC_Square_Settings_Stub::set_sandbox( false );
		\WC_Square_Settings_Stub::set_location_id( null );
		\WC_Square_Settings_Stub::set_location_id_throws( false );
		parent::tearDown();
	}

	/**
	 * @testdox Stands aside for Cash App Pay when the main Square gateway declares native payment-data support.
	 */
	public function test_stands_aside_when_gateway_declares_native_payment_data(): void {
		$this->register_payment_gateways( new FakeNativeGateway( 'square_credit_card', array( FraudProtectionFeature::PAYMENT_DATA ) ) );
		$resolved = new PaymentMethodData( 'square_cash_app_pay' );

		$result = $this->resolve( $resolved, array() );

		$this->assertSame( $resolved, $result, 'The gateway resolves its own payment data' );
	}

	/**
	 * @testdox A declaration on the Cash App Pay gateway covers only Cash App Pay attempts.
	 */
	public function test_cash_app_pay_declaration_covers_only_its_attempts(): void {
		$this->register_payment_gateways( new FakeNativeGateway( 'square_cash_app_pay', array( FraudProtectionFeature::PAYMENT_DATA ) ) );
		$resolved = new PaymentMethodData( 'square_cash_app_pay' );

		$this->assertSame( $resolved, $this->resolve( $resolved, array() ) );
		$this->assertSame( 'card', $this->resolve( new PaymentMethodData( 'square_credit_card' ), $this->card_fields() )->to_array()['payment_type'] );
	}

	/**
	 * @testdox Stands aside for the gateway that Square's own resolver covers.
	 */
	public function test_stands_aside_for_square_resolver(): void {
		$this->gateway_payment_data->register_resolver( 'square_cash_app_pay', static fn( array $fields, PaymentMethodData $resolved ) => new PaymentMethodData( $resolved->get_gateway(), 'from_square' ) );

		$this->assertSame( 'from_square', $this->resolve( new PaymentMethodData( 'square_cash_app_pay' ), array() )->to_array()['payment_type'] );
		$this->assertSame( 'card', $this->resolve( new PaymentMethodData( 'square_credit_card' ), $this->card_fields() )->to_array()['payment_type'], 'The card gateway is not covered' );
	}

	/**
	 * @testdox Returns resolved for non-Square payment methods.
	 *
	 * @dataProvider non_square_gateway_provider
	 *
	 * @param string $gateway_id Gateway ID of the attempt.
	 */
	public function test_returns_resolved_for_non_square( string $gateway_id ): void {
		$resolved = new PaymentMethodData( $gateway_id, 'card' );

		$result = $this->resolve( $resolved, $this->card_fields() );

		$this->assertSame( $resolved, $result );
	}

	/**
	 * Gateways that are not Square's, including one whose ID starts with a Square gateway ID.
	 *
	 * @return array<string, array{string}>
	 */
	public function non_square_gateway_provider(): array {
		return array(
			'another gateway'                 => array( 'stripe' ),
			'starts with the card ID'         => array( 'square_credit_card_custom' ),
			'starts with the Cash App Pay ID' => array( 'square_cash_app_pay_custom' ),
		);
	}

	/**
	 * @testdox Extracts card details from payment_data keys.
	 */
	public function test_extracts_card_details(): void {
		$result = $this->resolve(
			new PaymentMethodData( 'square_credit_card' ),
			array(
				'wc-square-credit-card-card-type'        => 'visa',
				'wc-square-credit-card-last-four'        => '1234',
				'wc-square-credit-card-exp-month'        => '6',
				'wc-square-credit-card-exp-year'         => '2028',
				'wc-square-credit-card-payment-postcode' => '90210',
			)
		);

		$this->assertSame(
			array(
				'gateway'                  => 'square_credit_card',
				'payment_type'             => 'card',
				'is_saved_payment_method'  => false,
				'instrument'               => array(
					'brand'              => 'visa',
					'funding'            => null,
					'last4'              => '1234',
					'fingerprint'        => null,
					'country'            => null,
					'exp_month'          => 6,
					'exp_year'           => 2028,
					'billing_postcode'   => '90210',
					'wallet'             => null,
					'payer_email'        => null,
					'bank_code'          => null,
					'bin'                => null,
					'cvc_check'          => null,
					'avs_address_check'  => null,
					'avs_postcode_check' => null,
				),
				'transaction_mode'         => PaymentMode::Live->value,
				'merchant_identifier'      => null,
				'merchant_identifier_type' => 'location',
			),
			$result->to_array()
		);
	}

	/**
	 * @testdox Detects saved card via payment token presence.
	 */
	public function test_detects_saved_card(): void {
		$result = $this->resolve(
			new PaymentMethodData( 'square_credit_card' ),
			array(
				'wc-square-credit-card-payment-token' => 'token_abc123',
				'wc-square-credit-card-card-type'     => 'mastercard',
				'wc-square-credit-card-last-four'     => '9999',
			)
		);

		$this->assertTrue( $result->to_array()['is_saved_payment_method'] );
	}

	/**
	 * @testdox Marks as not saved when payment token is "new".
	 */
	public function test_not_saved_when_payment_token_is_new(): void {
		$result = $this->resolve(
			new PaymentMethodData( 'square_credit_card' ),
			array(
				'wc-square-credit-card-payment-token' => 'new',
				'wc-square-credit-card-card-type'     => 'visa',
				'wc-square-credit-card-last-four'     => '4242',
			)
		);

		$this->assertFalse( $result->to_array()['is_saved_payment_method'] );
	}

	/**
	 * @testdox Saved card with empty card keys preserves token data.
	 */
	public function test_saved_card_with_empty_keys_preserves_token_data(): void {
		\WC_Square_Settings_Stub::set_location_id( 'location_123' );
		$token_data = new PaymentMethodData(
			'square_credit_card',
			'card',
			true,
			PaymentInstrumentData::from_array(
				array(
					'brand'     => 'visa',
					'last4'     => '4242',
					'exp_month' => 12,
					'exp_year'  => 2028,
				)
			)
		);

		$result = $this->resolve(
			$token_data,
			array(
				'wc-square-credit-card-payment-token' => 'token_abc123',
			)
		);

		$this->assertNotSame( $token_data, $result );
		$array = $result->to_array();
		$this->assertSame( 'card', $array['payment_type'] );
		$this->assertTrue( $array['is_saved_payment_method'] );
		$this->assertSame( 'visa', $array['instrument']['brand'] );
		$this->assertSame( '4242', $array['instrument']['last4'] );
		$this->assertSame( 'location_123', $array['merchant_identifier'] );
		$this->assertSame( 'location', $array['merchant_identifier_type'] );
	}

	/**
	 * @testdox Saved card with empty card keys and sandbox mode sets test mode.
	 */
	public function test_saved_card_with_empty_keys_sets_mode(): void {
		\WC_Square_Settings_Stub::set_sandbox( true );

		$token_data = new PaymentMethodData(
			'square_credit_card',
			'card',
			true,
			PaymentInstrumentData::from_array(
				array(
					'brand'     => 'visa',
					'last4'     => '4242',
					'exp_month' => 12,
					'exp_year'  => 2028,
				)
			)
		);

		$result = $this->resolve(
			$token_data,
			array(
				'wc-square-credit-card-payment-token' => 'token_abc123',
			)
		);

		$this->assertNotSame( $token_data, $result );
		$array = $result->to_array();
		$this->assertSame( PaymentMode::Test->value, $array['transaction_mode'] );
		$this->assertSame( 'visa', $array['instrument']['brand'] );
		$this->assertSame( '4242', $array['instrument']['last4'] );
	}

	/**
	 * @testdox Includes test mode when Square is in sandbox.
	 */
	public function test_includes_test_mode(): void {
		\WC_Square_Settings_Stub::set_sandbox( true );

		$result = $this->resolve(
			new PaymentMethodData( 'square_credit_card' ),
			array(
				'wc-square-credit-card-card-type' => 'visa',
				'wc-square-credit-card-last-four' => '4242',
			)
		);

		$this->assertSame( PaymentMode::Test->value, $result->to_array()['transaction_mode'] );
	}

	/**
	 * @testdox Includes live mode when Square is in production.
	 */
	public function test_includes_live_mode(): void {
		\WC_Square_Settings_Stub::set_sandbox( false );

		$result = $this->resolve(
			new PaymentMethodData( 'square_credit_card' ),
			array(
				'wc-square-credit-card-card-type' => 'visa',
				'wc-square-credit-card-last-four' => '4242',
			)
		);

		$this->assertSame( PaymentMode::Live->value, $result->to_array()['transaction_mode'] );
	}

	/**
	 * @testdox Includes the configured location identifier for a full instrument result.
	 */
	public function test_includes_location_identifier(): void {
		\WC_Square_Settings_Stub::set_location_id( ' location_123 ' );

		$array = $this->resolve(
			new PaymentMethodData( 'square_credit_card' ),
			array(
				'wc-square-credit-card-card-type' => 'visa',
				'wc-square-credit-card-last-four' => '4242',
			)
		)->to_array();

		$this->assertSame( 'location_123', $array['merchant_identifier'] );
		$this->assertSame( 'location', $array['merchant_identifier_type'] );
	}

	/**
	 * @testdox Preserves saved-card data when the location lookup fails.
	 */
	public function test_preserves_saved_card_when_location_lookup_fails(): void {
		\WC_Square_Settings_Stub::set_location_id_throws( true );
		$resolved = new PaymentMethodData( 'square_credit_card', 'card', true, PaymentInstrumentData::from_array( array( 'last4' => '4242' ) ) );

		$array = $this->resolve(
			$resolved,
			array( 'wc-square-credit-card-payment-token' => 'token_123' )
		)->to_array();

		$this->assertSame( '4242', $array['instrument']['last4'] );
		$this->assertSame( PaymentMode::Live->value, $array['transaction_mode'] );
		$this->assertNull( $array['merchant_identifier'] );
		$this->assertSame( 'location', $array['merchant_identifier_type'] );
	}

	/**
	 * @testdox Omits a malformed location identifier while preserving payment data.
	 */
	public function test_omits_malformed_location_identifier(): void {
		\WC_Square_Settings_Stub::set_location_id( array( 'location_id' ) );

		$array = $this->resolve(
			new PaymentMethodData( 'square_credit_card' ),
			array(
				'wc-square-credit-card-card-type' => 'visa',
				'wc-square-credit-card-last-four' => '4242',
			)
		)->to_array();

		$this->assertSame( '4242', $array['instrument']['last4'] );
		$this->assertNull( $array['merchant_identifier'] );
		$this->assertSame( 'location', $array['merchant_identifier_type'] );
	}

	/**
	 * @testdox Normalizes Square digital wallet values on full card data.
	 *
	 * @dataProvider digital_wallet_provider
	 *
	 * @param string $submitted_wallet Submitted Square value.
	 * @param string $expected_wallet Expected wallet value.
	 */
	public function test_normalizes_digital_wallet_on_full_card_data( string $submitted_wallet, string $expected_wallet ): void {
		$array = $this->resolve(
			new PaymentMethodData( 'square_credit_card' ),
			array(
				'wc-square-credit-card-card-type' => 'visa',
				'wc-square-credit-card-last-four' => '4242',
				'wc-square-digital-wallet-type'   => $submitted_wallet,
			)
		)->to_array();

		$this->assertSame( $expected_wallet, $array['instrument']['wallet'] );
		$this->assertSame( '4242', $array['instrument']['last4'] );
	}

	/**
	 * Supported Square wallet values.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function digital_wallet_provider(): array {
		return array(
			'Apple Pay current'    => array( 'Apple Pay', 'apple_pay' ),
			'Apple Pay uppercase'  => array( 'APPLE PAY', 'apple_pay' ),
			'Google Pay current'   => array( 'Google Pay', 'google_pay' ),
			'Google Pay lowercase' => array( 'google pay', 'google_pay' ),
		);
	}

	/** @testdox Resolves the dedicated Cash App Pay gateway and preserves resolved data. */
	public function test_resolves_cash_app_pay_gateway(): void {
		\WC_Square_Settings_Stub::set_sandbox( true );
		\WC_Square_Settings_Stub::set_location_id( 'location_123' );
		$resolved = new PaymentMethodData(
			'square_cash_app_pay',
			'cash_app_pay',
			false,
			PaymentInstrumentData::from_array( array( 'payer_email' => 'payer@example.com' ) )
		);

		$array = $this->resolve( $resolved, array() )->to_array();

		$this->assertSame( 'cash_app_pay', $array['payment_type'] );
		$this->assertSame( 'cash_app_pay', $array['instrument']['wallet'] );
		$this->assertSame( 'payer@example.com', $array['instrument']['payer_email'] );
		$this->assertSame( PaymentMode::Test->value, $array['transaction_mode'] );
		$this->assertSame( 'location_123', $array['merchant_identifier'] );
		$this->assertSame( 'location', $array['merchant_identifier_type'] );
	}

	/**
	 * @testdox Adds a Square wallet while preserving saved token data.
	 */
	public function test_adds_wallet_to_preserved_saved_token_data(): void {
		$resolved = new PaymentMethodData(
			'square_credit_card',
			'card',
			true,
			PaymentInstrumentData::from_array(
				array(
					'brand' => 'visa',
					'last4' => '4242',
				)
			)
		);

		$array = $this->resolve(
			$resolved,
			array(
				'wc-square-credit-card-payment-token' => 'token_123',
				'wc-square-digital-wallet-type'       => 'Google Pay',
			)
		)->to_array();

		$this->assertTrue( $array['is_saved_payment_method'] );
		$this->assertSame( 'visa', $array['instrument']['brand'] );
		$this->assertSame( '4242', $array['instrument']['last4'] );
		$this->assertSame( 'google_pay', $array['instrument']['wallet'] );
	}

	/**
	 * @testdox Preserves an existing Square wallet over submitted data.
	 */
	public function test_preserves_existing_wallet(): void {
		$resolved = new PaymentMethodData(
			'square_credit_card',
			'card',
			false,
			PaymentInstrumentData::from_array( array( 'wallet' => 'existing_wallet' ) )
		);

		$array = $this->resolve(
			$resolved,
			array(
				'wc-square-credit-card-card-type' => 'visa',
				'wc-square-credit-card-last-four' => '4242',
				'wc-square-digital-wallet-type'   => 'APPLE PAY',
			)
		)->to_array();

		$this->assertSame( 'existing_wallet', $array['instrument']['wallet'] );
	}

	/**
	 * @testdox Ignores unsupported or malformed Square wallet values.
	 *
	 * @dataProvider invalid_digital_wallet_provider
	 *
	 * @param mixed $submitted_wallet Submitted Square value.
	 */
	public function test_ignores_invalid_digital_wallet( $submitted_wallet ): void {
		$array = $this->resolve(
			new PaymentMethodData( 'square_credit_card' ),
			array(
				'wc-square-credit-card-card-type' => 'visa',
				'wc-square-credit-card-last-four' => '4242',
				'wc-square-digital-wallet-type'   => $submitted_wallet,
			)
		)->to_array();

		$this->assertNull( $array['instrument']['wallet'] );
	}

	/**
	 * Invalid Square wallet values.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function invalid_digital_wallet_provider(): array {
		return array(
			'Apple Pay enum name'  => array( 'APPLE_PAY' ),
			'Google Pay enum name' => array( 'GOOGLE_PAY' ),
			'unknown'              => array( 'SAMSUNG_PAY' ),
			'empty'                => array( '' ),
			'array'                => array( array( 'Apple Pay' ) ),
			'object'               => array( new \stdClass() ),
		);
	}

	/**
	 * Resolve payment data through the gateway payment data service, as the resolved-payment-data filter does.
	 *
	 * @param PaymentMethodData $resolved       Previously resolved data.
	 * @param array             $payment_fields Payment fields of the attempt.
	 * @return PaymentMethodData
	 */
	private function resolve( PaymentMethodData $resolved, array $payment_fields ): PaymentMethodData {
		return $this->gateway_payment_data->apply_resolver( $resolved, $payment_fields );
	}

	/**
	 * Payment fields of a new card that the Square card gateway submits.
	 *
	 * @return array<string, string>
	 */
	private function card_fields(): array {
		return array(
			'wc-square-credit-card-card-type' => 'visa',
			'wc-square-credit-card-last-four' => '4242',
		);
	}
}
