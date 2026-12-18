<?php
/**
 * StripePaymentDataCompatTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\FraudProtectionPlugin\Compat;

use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\GatewayNativeSupport;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\StripePaymentDataCompat;
use Automattic\WooCommerce\FraudProtection\FraudProtectionFeature;
use Automattic\WooCommerce\FraudProtection\GatewayPaymentData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentInstrumentData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentMethodData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentMode;
use Automattic\WooCommerce\FraudProtection\Tests\FraudProtectionUnitTestCase;
use Automattic\WooCommerce\FraudProtection\Tests\Support\FakeNativeGateway;

require_once __DIR__ . '/../../../../stubs/wc-stripe-api.php';

// The following classes keep the names of the external API that they model.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Classes.ClassFileName.NoMatch, Squiz.Classes.ValidClassName.NotCamelCaps

// Stub WC_Stripe_Mode if the real class isn't loaded.
if ( ! class_exists( '\WC_Stripe_Mode', false ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	/** Stripe mode test stub. */
	class WC_Stripe_Mode_Stub {

		/**
		 * Whether Stripe is in live mode.
		 *
		 * @var bool
		 */
		private static bool $live = true;

		/**
		 * Set the live state for testing.
		 *
		 * @param bool $live True = live, false = test.
		 * @return void
		 */
		public static function set_live( bool $live ): void {
			self::$live = $live;
		}

		/**
		 * Whether Stripe is in live mode.
		 *
		 * @return bool
		 */
		public static function is_live(): bool {
			return self::$live;
		}
	}

	class_alias( __NAMESPACE__ . '\WC_Stripe_Mode_Stub', 'WC_Stripe_Mode' );
}

// Stub the base classes of the Stripe plugin's own gateways if the real classes aren't loaded.
if ( ! class_exists( '\WC_Stripe_Payment_Gateway', false ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	/** Stripe main gateway test stub. */
	class WC_Stripe_Payment_Gateway_Stub extends \WC_Payment_Gateway {

		/**
		 * Constructor.
		 *
		 * @param string $id Gateway ID.
		 */
		public function __construct( string $id ) {
			$this->id      = $id;
			$this->enabled = 'yes';
		}
	}

	class_alias( __NAMESPACE__ . '\WC_Stripe_Payment_Gateway_Stub', 'WC_Stripe_Payment_Gateway' );
}

if ( ! class_exists( '\WC_Stripe_UPE_Payment_Method', false ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	/** Stripe payment method gateway test stub. */
	class WC_Stripe_UPE_Payment_Method_Stub extends \WC_Payment_Gateway {

		/**
		 * Constructor.
		 *
		 * @param string $id Gateway ID.
		 */
		public function __construct( string $id ) {
			$this->id      = $id;
			$this->enabled = 'yes';
		}
	}

	class_alias( __NAMESPACE__ . '\WC_Stripe_UPE_Payment_Method_Stub', 'WC_Stripe_UPE_Payment_Method' );
}

// Stub WC_Stripe and its account service if the real class isn't loaded.
if ( ! class_exists( '\WC_Stripe', false ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	/** Stripe account test stub. */
	class WC_Stripe_Account_Stub {

		/**
		 * Mock account response.
		 *
		 * @var mixed
		 */
		private static $account_data;

		/**
		 * Whether the account lookup should throw.
		 *
		 * @var bool
		 */
		private static bool $throws = false;

		/**
		 * Provide the set_account_data() test stub.
		 *
		 * @param mixed $account_data Test value.
		 */
		public static function set_account_data( $account_data ): void {
			self::$account_data = $account_data;
		}

		/**
		 * Provide the set_throws() test stub.
		 *
		 * @param bool $throws Test value.
		 */
		public static function set_throws( bool $throws ): void {
			self::$throws = $throws;
		}

		/**
		 * Provide the reset() test stub.
		 */
		public static function reset(): void {
			self::$account_data = null;
			self::$throws       = false;
		}

		/**
		 * Provide the get_cached_account_data() test stub.
		 */
		public function get_cached_account_data() {
			if ( self::$throws ) {
				throw new \RuntimeException( 'Account lookup failed' );
			}

			return self::$account_data;
		}
	}

	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	/** Stripe plugin test stub. */
	class WC_Stripe_Stub {
		/** @var WC_Stripe_Account_Stub Stripe account service. */
		public WC_Stripe_Account_Stub $account;

		/**
		 * Provide the __construct() test stub.
		 */
		public function __construct() {
			$this->account = new WC_Stripe_Account_Stub();
		}

		/**
		 * Provide the get_instance() test stub.
		 */
		public static function get_instance(): self {
			static $instance;

			if ( ! $instance ) {
				$instance = new self();
			}

			return $instance;
		}
	}

	class_alias( __NAMESPACE__ . '\WC_Stripe_Account_Stub', 'WC_Stripe_Account' );
	class_alias( __NAMESPACE__ . '\WC_Stripe_Stub', 'WC_Stripe' );
}

// phpcs:enable Squiz.Classes.ClassFileName.NoMatch, Squiz.Classes.ValidClassName.NotCamelCaps

/**
 * Tests for the StripePaymentDataCompat class.
 *
 * @covers \Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\StripePaymentDataCompat
 */
class StripePaymentDataCompatTest extends FraudProtectionUnitTestCase {

	/**
	 * The System Under Test.
	 *
	 * @var StripePaymentDataCompat
	 */
	private StripePaymentDataCompat $sut;

	/**
	 * The gateway payment data service that the compatibility layer registers with.
	 *
	 * @var GatewayPaymentData
	 */
	private GatewayPaymentData $gateway_payment_data;

	/**
	 * Filter that WooCommerce applies before the gateway saves an add-payment-method form post.
	 */
	private const ADD_PAYMENT_METHOD_FORM_FILTER = 'woocommerce_add_payment_method_form_is_valid';

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->gateway_payment_data = new GatewayPaymentData();
		$this->gateway_payment_data->init( new GatewayNativeSupport() );

		$this->sut = new StripePaymentDataCompat();
		$this->sut->init( $this->gateway_payment_data );
		$this->sut->register();

		// The Stripe plugin's own gateways, whose payments get the plugin's transaction mode.
		$this->register_payment_gateways( new \WC_Stripe_Payment_Gateway( 'stripe' ), new \WC_Stripe_UPE_Payment_Method( 'stripe_sepa_debit' ) );
	}

	/**
	 * Clean up after each test.
	 */
	public function tearDown(): void {
		\WC_Stripe_API::reset();
		if ( class_exists( __NAMESPACE__ . '\\WC_Stripe_Account_Stub', false ) ) {
			WC_Stripe_Account_Stub::reset();
		}
		WC_Stripe_Mode_Stub::set_live( true );
		parent::tearDown();
	}

	/**
	 * @testdox Stands aside for the whole Stripe family when the main gateway declares native payment-data support.
	 */
	public function test_stands_aside_when_gateway_declares_native_payment_data(): void {
		$this->register_payment_gateways( new FakeNativeGateway( 'stripe', array( FraudProtectionFeature::PAYMENT_DATA ) ) );
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );
		$resolved = new PaymentMethodData( 'stripe_sepa_debit' );

		$result = $this->resolve( $resolved, array( 'wc-stripe-payment-method' => 'pm_123' ) );

		$this->assertSame( $resolved, $result, 'The gateway resolves its own payment data' );
	}

	/**
	 * @testdox A declaration on one Stripe payment method gateway covers only that payment method.
	 */
	public function test_payment_method_gateway_declaration_covers_only_its_attempts(): void {
		$this->register_payment_gateways( new FakeNativeGateway( 'stripe_sepa_debit', array( FraudProtectionFeature::PAYMENT_DATA ) ) );
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );
		$resolved = new PaymentMethodData( 'stripe_sepa_debit' );

		$this->assertSame( $resolved, $this->resolve( $resolved, array( 'wc-stripe-payment-method' => 'pm_123' ) ) );
		$this->assertSame( 'card', $this->resolve( new PaymentMethodData( 'stripe' ), array( 'wc-stripe-payment-method' => 'pm_123' ) )->to_array()['payment_type'] );
	}

	/**
	 * @testdox Stands aside for the gateways that Stripe's own resolver covers.
	 */
	public function test_stands_aside_for_stripe_resolver(): void {
		$this->gateway_payment_data->register_resolver( 'stripe_*', static fn( array $fields, PaymentMethodData $resolved ) => new PaymentMethodData( $resolved->get_gateway(), 'from_stripe' ) );
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );

		$this->assertSame( 'from_stripe', $this->resolve( new PaymentMethodData( 'stripe_sepa_debit' ), array( 'wc-stripe-payment-method' => 'pm_123' ) )->to_array()['payment_type'] );
		$this->assertSame( 'card', $this->resolve( new PaymentMethodData( 'stripe' ), array( 'wc-stripe-payment-method' => 'pm_123' ) )->to_array()['payment_type'], 'The main gateway is not covered' );
	}

	/**
	 * @testdox Keeps resolving when the registered Stripe gateway declares no native support.
	 */
	public function test_resolves_when_gateway_declares_nothing(): void {
		$this->register_payment_gateways( new FakeNativeGateway( 'stripe', array( 'refunds' ) ) );
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );

		$result = $this->resolve( new PaymentMethodData( 'stripe' ), array( 'wc-stripe-payment-method' => 'pm_123' ) );

		$this->assertSame( 'card', $result->to_array()['payment_type'] );
	}

	/**
	 * @testdox Returns resolved for non-Stripe payment methods.
	 */
	public function test_returns_resolved_for_non_stripe(): void {
		$resolved = new PaymentMethodData( 'woocommerce_payments', 'card' );

		$result = $this->resolve(
			$resolved,
			array( 'wc-stripe-payment-method' => 'pm_123' )
		);

		$this->assertSame( $resolved, $result );
	}

	/**
	 * @testdox Returns data with mode applied when PM ID is missing from payment data.
	 */
	public function test_returns_resolved_for_missing_pm_id(): void {
		$resolved = new PaymentMethodData( 'stripe' );

		$result = $this->resolve( $resolved, array( 'express_payment_type' => 'google_pay' ) );

		$array = $result->to_array();
		$this->assertSame( 'stripe', $array['gateway'] );
		$this->assertNull( $array['payment_type'] );
		$this->assertSame( 'google_pay', $array['instrument']['wallet'] );
	}

	/**
	 * @testdox Passes through previously resolved data with mode applied.
	 */
	public function test_passes_through_resolved_data(): void {
		$existing = new PaymentMethodData( 'stripe', 'card', false );

		$result = $this->resolve(
			$existing,
			array( 'wc-stripe-payment-method' => 'pm_123' )
		);

		$array = $result->to_array();
		$this->assertSame( 'stripe', $array['gateway'] );
		$this->assertSame( 'card', $array['payment_type'] );
		$this->assertFalse( $array['is_saved_payment_method'] );
	}

	/**
	 * @testdox Handles 'stripe' gateway ID.
	 */
	public function test_handles_stripe_gateway_id(): void {
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );

		$result = $this->resolve(
			new PaymentMethodData( 'stripe' ),
			array( 'wc-stripe-payment-method' => 'pm_123' )
		);

		$this->assertSame( 'card', $result->to_array()['payment_type'] );
	}

	/**
	 * @testdox Includes the connected account identifier for a Stripe gateway.
	 */
	public function test_includes_account_identifier(): void {
		WC_Stripe_Account_Stub::set_account_data( array( 'id' => ' acct_123 ' ) );

		$array = $this->resolve( new PaymentMethodData( 'stripe' ), array() )->to_array();

		$this->assertSame( 'acct_123', $array['merchant_identifier'] );
		$this->assertSame( 'account', $array['merchant_identifier_type'] );
	}

	/**
	 * @testdox Omits the account identifier when Stripe account data is invalid or throws.
	 *
	 * @dataProvider invalid_account_data_provider
	 *
	 * @param mixed $account_data Account data.
	 * @param bool  $throws Whether the lookup throws.
	 */
	public function test_omits_invalid_account_identifier( $account_data, bool $throws ): void {
		WC_Stripe_Account_Stub::set_account_data( $account_data );
		WC_Stripe_Account_Stub::set_throws( $throws );

		$array = $this->resolve( new PaymentMethodData( 'stripe' ), array() )->to_array();

		$this->assertNull( $array['merchant_identifier'] );
		$this->assertSame( 'account', $array['merchant_identifier_type'] );
	}

	/**
	 * @return array<string, array{mixed, bool}>
	 */
	public function invalid_account_data_provider(): array {
		return array(
			'empty'     => array( array( 'id' => '' ), false ),
			'malformed' => array( array( 'id' => array() ), false ),
			'throwing'  => array( null, true ),
		);
	}

	/**
	 * @testdox Handles 'stripe_sepa_debit' gateway ID.
	 */
	public function test_handles_stripe_sepa_debit_gateway_id(): void {
		WC_Stripe_Account_Stub::set_account_data( array( 'id' => 'acct_123' ) );
		$response       = new \stdClass();
		$response->type = 'sepa_debit';

		\WC_Stripe_API::set_mock_response( $response );

		$result = $this->resolve(
			new PaymentMethodData( 'stripe_sepa_debit' ),
			array( 'wc-stripe-payment-method' => 'pm_sepa_123' )
		);

		$array = $result->to_array();
		$this->assertSame( 'sepa_debit', $array['payment_type'] );
		$this->assertSame( PaymentInstrumentData::empty()->to_array(), $array['instrument'] );
		$this->assertSame( 'acct_123', $array['merchant_identifier'] );
		$this->assertSame( 'account', $array['merchant_identifier_type'] );
	}

	/**
	 * @testdox Handles 'stripe_ideal' gateway ID.
	 */
	public function test_handles_stripe_ideal_gateway_id(): void {
		$response       = new \stdClass();
		$response->type = 'ideal';

		\WC_Stripe_API::set_mock_response( $response );

		$result = $this->resolve(
			new PaymentMethodData( 'stripe_ideal' ),
			array( 'wc-stripe-payment-method' => 'pm_ideal_123' )
		);

		$this->assertSame( 'ideal', $result->to_array()['payment_type'] );
	}

	/**
	 * @testdox Resolves card details from mocked API response.
	 */
	public function test_resolves_card_via_api(): void {
		WC_Stripe_Account_Stub::set_account_data( array( 'id' => 'acct_123' ) );
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );

		$result = $this->resolve(
			new PaymentMethodData( 'stripe' ),
			array( 'wc-stripe-payment-method' => 'pm_card_123' )
		);

		$this->assertSame(
			array(
				'gateway'                  => 'stripe',
				'payment_type'             => 'card',
				'is_saved_payment_method'  => false,
				'instrument'               => array(
					'brand'              => 'visa',
					'funding'            => 'credit',
					'last4'              => '4242',
					'fingerprint'        => 'fp_stripe123',
					'country'            => 'US',
					'exp_month'          => 12,
					'exp_year'           => 2025,
					'billing_postcode'   => '10001',
					'wallet'             => null,
					'payer_email'        => null,
					'bank_code'          => null,
					'bin'                => null,
					'cvc_check'          => null,
					'avs_address_check'  => null,
					'avs_postcode_check' => null,
				),
				'transaction_mode'         => PaymentMode::Live->value,
				'merchant_identifier'      => 'acct_123',
				'merchant_identifier_type' => 'account',
			),
			$result->to_array()
		);
	}

	/**
	 * @testdox Extracts PM ID from legacy stripe_source key.
	 */
	public function test_extracts_from_stripe_source(): void {
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );

		$result = $this->resolve(
			new PaymentMethodData( 'stripe' ),
			array( 'stripe_source' => 'src_legacy_123' )
		);

		$this->assertSame( 'card', $result->to_array()['payment_type'] );
	}

	/**
	 * @testdox Resolves the payment method that a posted setup intent holds on an add-payment-method form post.
	 * @dataProvider setup_intent_payment_method_provider
	 *
	 * @param mixed $payment_method The setup intent's payment method, as an ID or an expanded object.
	 */
	public function test_resolves_setup_intent_payment_method( $payment_method ): void {
		\WC_Stripe_API::set_mock_retrieve_response( 'setup_intents/seti_123', (object) array( 'payment_method' => $payment_method ) );
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );

		$array = $this->resolve_during_hook(
			self::ADD_PAYMENT_METHOD_FORM_FILTER,
			array(
				'wc-stripe-payment-method' => 'pm_posted',
				'wc-stripe-setup-intent'   => 'seti_123',
			)
		)->to_array();

		$this->assertSame( array( 'pm_saved' ), \WC_Stripe_API::get_requested_payment_methods() );
		$this->assertSame( 'card', $array['payment_type'] );
		$this->assertSame( '4242', $array['instrument']['last4'] );
	}

	/**
	 * Payment methods of a setup intent.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function setup_intent_payment_method_provider(): array {
		return array(
			'ID'       => array( 'pm_saved' ),
			'expanded' => array( (object) array( 'id' => 'pm_saved' ) ),
		);
	}

	/**
	 * @testdox Ignores a posted setup intent outside an add-payment-method form post.
	 * @dataProvider requests_other_than_add_payment_method_form_provider
	 *
	 * @param ?string $hook The hook that the request resolves the payment data in, or null for none.
	 */
	public function test_ignores_setup_intent_outside_add_payment_method_form( ?string $hook ): void {
		\WC_Stripe_API::set_mock_retrieve_response( 'setup_intents/seti_123', (object) array( 'payment_method' => 'pm_saved' ) );
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );

		$this->resolve_during_hook(
			$hook,
			array(
				'wc-stripe-payment-method' => 'pm_posted',
				'wc-stripe-setup-intent'   => 'seti_123',
			)
		);

		$this->assertSame( array( 'pm_posted' ), \WC_Stripe_API::get_requested_payment_methods() );
		$this->assertSame( array(), \WC_Stripe_API::get_retrieved() );
	}

	/**
	 * Requests in which Stripe processes the posted payment method ID.
	 *
	 * @return array<string, array{?string}>
	 */
	public function requests_other_than_add_payment_method_form_provider(): array {
		return array(
			'Stripe setup intent creation' => array( 'wc_stripe_is_valid_create_and_confirm_setup_intent_captcha' ),
			'shortcode checkout'           => array( 'woocommerce_after_checkout_validation' ),
			'pay for order'                => array( 'woocommerce_before_pay_action' ),
			'no hook'                      => array( null ),
		);
	}

	/**
	 * @testdox Resolves the posted payment method when the setup intent cannot be read or holds none.
	 * @dataProvider unreadable_setup_intent_provider
	 *
	 * @param mixed $setup_intent_id Posted setup intent ID.
	 * @param mixed $setup_intent    Stripe response for the setup intent.
	 */
	public function test_resolves_posted_payment_method_without_setup_intent_payment_method( $setup_intent_id, $setup_intent ): void {
		\WC_Stripe_API::set_mock_retrieve_response( 'setup_intents/seti_123', $setup_intent );
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );

		$array = $this->resolve_during_hook(
			self::ADD_PAYMENT_METHOD_FORM_FILTER,
			array(
				'wc-stripe-payment-method' => 'pm_posted',
				'wc-stripe-setup-intent'   => $setup_intent_id,
			)
		)->to_array();

		$this->assertSame( array( 'pm_posted' ), \WC_Stripe_API::get_requested_payment_methods() );
		$this->assertSame( '4242', $array['instrument']['last4'] );
	}

	/**
	 * Setup intents, or failures to read them, that give no payment method.
	 *
	 * @return array<string, array{mixed, mixed}>
	 */
	public function unreadable_setup_intent_provider(): array {
		$setup_intent = (object) array( 'payment_method' => 'pm_saved' );

		return array(
			'no payment method'    => array( 'seti_123', (object) array( 'payment_method' => null ) ),
			'empty payment method' => array( 'seti_123', (object) array( 'payment_method' => '' ) ),
			'Stripe error'         => array( 'seti_123', (object) array( 'error' => (object) array( 'message' => 'Rate limited' ) ) ),
			'request failure'      => array( 'seti_123', new \WP_Error( 'stripe_error', 'Connection failed' ) ),
			'no response'          => array( 'seti_123', null ),
			'empty setup intent'   => array( '', $setup_intent ),
			'invalid setup intent' => array( array( 'seti_123' ), $setup_intent ),
		);
	}

	/**
	 * @testdox Resolves the posted payment method, and logs the failure, when reading the setup intent throws.
	 */
	public function test_resolves_posted_payment_method_when_reading_setup_intent_throws(): void {
		\WC_Stripe_API::set_mock_retrieve_response( 'setup_intents/seti_123', new \RuntimeException( 'Stripe unavailable' ) );
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );

		$array = $this->resolve_during_hook(
			self::ADD_PAYMENT_METHOD_FORM_FILTER,
			array(
				'wc-stripe-payment-method' => 'pm_posted',
				'wc-stripe-setup-intent'   => 'seti_123',
			)
		)->to_array();

		$this->assertSame( array( 'pm_posted' ), \WC_Stripe_API::get_requested_payment_methods() );
		$this->assertSame( '4242', $array['instrument']['last4'] );
		$this->assertLogged(
			'warning',
			'Reading the Stripe setup intent failed; resolving the posted payment method',
			array( 'exception_class' => \RuntimeException::class )
		);
	}

	/**
	 * @testdox Detects saved payment method via payment token key.
	 */
	public function test_detects_saved_payment_method(): void {
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );

		$result = $this->resolve(
			new PaymentMethodData( 'stripe' ),
			array(
				'wc-stripe-payment-method' => 'pm_saved_123',
				'wc-stripe-payment-token'  => 'token_abc',
			)
		);

		$this->assertTrue( $result->to_array()['is_saved_payment_method'] );
	}

	/**
	 * @testdox Marks as not saved when payment token is "new".
	 */
	public function test_not_saved_when_payment_token_is_new(): void {
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );

		$result = $this->resolve(
			new PaymentMethodData( 'stripe' ),
			array(
				'wc-stripe-payment-method' => 'pm_new_123',
				'wc-stripe-payment-token'  => 'new',
			)
		);

		$this->assertFalse( $result->to_array()['is_saved_payment_method'] );
	}

	/**
	 * @testdox Returns data with mode applied when API returns null.
	 */
	public function test_returns_resolved_when_api_returns_null(): void {
		// Mock response is null by default (set in setUp via reset).
		$resolved = new PaymentMethodData( 'stripe' );

		$result = $this->resolve(
			$resolved,
			array( 'wc-stripe-payment-method' => 'pm_123' )
		);

		$array = $result->to_array();
		$this->assertSame( 'stripe', $array['gateway'] );
		$this->assertNull( $array['payment_type'] );
	}

	/**
	 * @testdox Returns data with mode applied when API returns a WP_Error.
	 */
	public function test_returns_resolved_when_api_returns_wp_error(): void {
		\WC_Stripe_API::set_mock_response( new \WP_Error( 'stripe_error', 'Connection failed' ) );

		$resolved = new PaymentMethodData( 'stripe' );

		$result = $this->resolve(
			$resolved,
			array( 'wc-stripe-payment-method' => 'pm_123' )
		);

		$array = $result->to_array();
		$this->assertSame( 'stripe', $array['gateway'] );
		$this->assertNull( $array['payment_type'] );
	}

	/**
	 * @testdox Does not match 'stripe_something' incorrectly as non-Stripe gateway.
	 */
	public function test_does_not_match_stripe_partial_prefix(): void {
		$resolved = new PaymentMethodData( 'stripez_custom' );

		$result = $this->resolve(
			$resolved,
			array( 'wc-stripe-payment-method' => 'pm_123' )
		);

		$this->assertSame( $resolved, $result );
	}

	/**
	 * @testdox Includes test mode when Stripe is not in live mode.
	 */
	public function test_includes_test_mode(): void {
		WC_Stripe_Mode_Stub::set_live( false );
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );

		$result = $this->resolve(
			new PaymentMethodData( 'stripe' ),
			array( 'wc-stripe-payment-method' => 'pm_123' )
		);

		$this->assertSame( PaymentMode::Test->value, $result->to_array()['transaction_mode'] );
	}

	/**
	 * @testdox Includes live mode when Stripe is in live mode.
	 */
	public function test_includes_live_mode(): void {
		WC_Stripe_Mode_Stub::set_live( true );
		\WC_Stripe_API::set_mock_response( $this->create_card_response() );

		$result = $this->resolve(
			new PaymentMethodData( 'stripe' ),
			array( 'wc-stripe-payment-method' => 'pm_123' )
		);

		$this->assertSame( PaymentMode::Live->value, $result->to_array()['transaction_mode'] );
	}

	/**
	 * @testdox Reports the Stripe plugin's mode for its own payment method gateways.
	 */
	public function test_includes_mode_for_stripe_payment_method_gateway(): void {
		WC_Stripe_Mode_Stub::set_live( false );

		$result = $this->resolve( new PaymentMethodData( 'stripe_sepa_debit' ), array() );

		$this->assertSame( PaymentMode::Test->value, $result->to_array()['transaction_mode'] );
	}

	/**
	 * @testdox Reports an unknown mode for a gateway with a Stripe-like ID that the Stripe plugin doesn't own.
	 * @dataProvider not_stripe_plugin_gateway_provider
	 *
	 * @param bool $registered Whether a gateway with the ID is registered at all.
	 */
	public function test_unknown_mode_for_gateway_not_owned_by_stripe_plugin( bool $registered ): void {
		WC_Stripe_Mode_Stub::set_live( false );
		if ( $registered ) {
			$this->register_payment_gateways( new \WC_Stripe_Payment_Gateway( 'stripe' ), new FakeNativeGateway( 'stripe_cc', array() ) );
		}

		$result = $this->resolve( new PaymentMethodData( 'stripe_cc' ), array() );

		$this->assertSame( PaymentMode::Unknown->value, $result->to_array()['transaction_mode'], "The Stripe plugin's test mode must not describe another plugin's payments" );
	}

	/**
	 * Gateways with a Stripe-like ID that the Stripe plugin doesn't own.
	 *
	 * @return array<string, array{bool}>
	 */
	public function not_stripe_plugin_gateway_provider(): array {
		return array(
			"another plugin's gateway" => array( true ),
			'unregistered gateway'     => array( false ),
		);
	}

	/**
	 * @testdox Augments pre-resolved token data with transaction mode when PM ID is missing.
	 */
	public function test_augments_preresolved_with_mode_on_missing_pm_id(): void {
		WC_Stripe_Mode_Stub::set_live( false );

		$resolved = new PaymentMethodData( 'stripe', 'card', true );

		$result = $this->resolve( $resolved, array() );

		$this->assertNotSame( $resolved, $result );
		$array = $result->to_array();
		$this->assertSame( PaymentMode::Test->value, $array['transaction_mode'] );
		$this->assertSame( 'card', $array['payment_type'] );
		$this->assertTrue( $array['is_saved_payment_method'] );
	}

	/**
	 * @testdox Augments pre-resolved token data with transaction mode on API error.
	 */
	public function test_augments_preresolved_with_mode_on_api_error(): void {
		WC_Stripe_Mode_Stub::set_live( true );
		\WC_Stripe_API::set_mock_response( new \WP_Error( 'stripe_error', 'Fail' ) );

		$resolved = new PaymentMethodData( 'stripe', 'card', true );

		$result = $this->resolve(
			$resolved,
			array( 'wc-stripe-payment-method' => 'pm_123' )
		);

		$this->assertNotSame( $resolved, $result );
		$array = $result->to_array();
		$this->assertSame( PaymentMode::Live->value, $array['transaction_mode'] );
		$this->assertSame( 'card', $array['payment_type'] );
		$this->assertTrue( $array['is_saved_payment_method'] );
	}

	/**
	 * @testdox Includes transaction mode for non-card payment types.
	 */
	public function test_includes_mode_for_non_card_types(): void {
		WC_Stripe_Mode_Stub::set_live( false );

		$response       = new \stdClass();
		$response->type = 'sepa_debit';

		\WC_Stripe_API::set_mock_response( $response );

		$result = $this->resolve(
			new PaymentMethodData( 'stripe_sepa_debit' ),
			array( 'wc-stripe-payment-method' => 'pm_sepa_123' )
		);

		$array = $result->to_array();
		$this->assertSame( 'sepa_debit', $array['payment_type'] );
		$this->assertSame( PaymentMode::Test->value, $array['transaction_mode'] );
	}

	/**
	 * @testdox Normalizes supported express payment request values.
	 *
	 * @dataProvider express_payment_type_provider
	 *
	 * @param string $express_payment_type Submitted Stripe value.
	 * @param string $expected_wallet Expected wallet value.
	 */
	public function test_normalizes_express_payment_type( string $express_payment_type, string $expected_wallet ): void {
		$array = $this->resolve(
			new PaymentMethodData( 'stripe' ),
			array( 'express_payment_type' => $express_payment_type )
		)->to_array();

		$this->assertSame( $expected_wallet, $array['instrument']['wallet'] );
	}

	/**
	 * Supported Stripe request values.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function express_payment_type_provider(): array {
		return array(
			'Apple Pay'            => array( 'apple_pay', 'apple_pay' ),
			'Apple Pay uppercase'  => array( 'APPLE_PAY', 'apple_pay' ),
			'Google Pay'           => array( 'google_pay', 'google_pay' ),
			'Google Pay uppercase' => array( 'GOOGLE_PAY', 'google_pay' ),
			'Amazon Pay'           => array( 'amazon_pay', 'amazon_pay' ),
			'Amazon Pay uppercase' => array( 'AMAZON_PAY', 'amazon_pay' ),
			'PayPal'               => array( 'paypal', 'paypal' ),
			'PayPal uppercase'     => array( 'PAYPAL', 'paypal' ),
			'Link'                 => array( 'link', 'link' ),
			'Link uppercase'       => array( 'LINK', 'link' ),
		);
	}

	/**
	 * @testdox Ignores unsupported or malformed express payment request values.
	 *
	 * @dataProvider invalid_express_payment_type_provider
	 *
	 * @param mixed $express_payment_type Submitted Stripe value.
	 */
	public function test_ignores_invalid_express_payment_type( $express_payment_type ): void {
		$array = $this->resolve(
			new PaymentMethodData( 'stripe' ),
			array( 'express_payment_type' => $express_payment_type )
		)->to_array();

		$this->assertNull( $array['instrument']['wallet'] );
	}

	/**
	 * Invalid Stripe request values.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function invalid_express_payment_type_provider(): array {
		return array(
			'Apple Pay configuration key'  => array( 'applePay' ),
			'Google Pay configuration key' => array( 'googlePay' ),
			'Amazon Pay configuration key' => array( 'amazonPay' ),
			'normalized output'            => array( 'cash_app_pay' ),
			'unknown'                      => array( 'unsupported_wallet' ),
			'empty'                        => array( '' ),
			'array'                        => array( array( 'apple_pay' ) ),
			'object'                       => array( new \stdClass() ),
		);
	}

	/**
	 * @testdox Preserves a request wallet when the provider lookup fails.
	 */
	public function test_preserves_request_wallet_when_provider_lookup_fails(): void {
		\WC_Stripe_API::set_mock_response( new \WP_Error( 'stripe_error', 'Connection failed' ) );

		$array = $this->resolve(
			new PaymentMethodData( 'stripe', 'card' ),
			array(
				'wc-stripe-payment-method' => 'pm_123',
				'express_payment_type'     => 'google_pay',
			)
		)->to_array();

		$this->assertSame( 'card', $array['payment_type'] );
		$this->assertSame( 'google_pay', $array['instrument']['wallet'] );
	}

	/**
	 * @testdox Provider card wallet takes priority over the request fallback.
	 */
	public function test_provider_card_wallet_takes_priority_over_request_fallback(): void {
		$response                     = $this->create_card_response();
		$response->card->wallet       = new \stdClass();
		$response->card->wallet->type = 'apple_pay';
		\WC_Stripe_API::set_mock_response( $response );

		$array = $this->resolve(
			new PaymentMethodData( 'stripe' ),
			array(
				'wc-stripe-payment-method' => 'pm_123',
				'express_payment_type'     => 'google_pay',
			)
		)->to_array();

		$this->assertSame( 'apple_pay', $array['instrument']['wallet'] );
	}

	/**
	 * @testdox Normalizes supported provider payment types.
	 *
	 * @dataProvider provider_payment_type_provider
	 *
	 * @param string $payment_type Provider payment type.
	 * @param string $expected_wallet Expected wallet value.
	 */
	public function test_normalizes_provider_payment_type( string $payment_type, string $expected_wallet ): void {
		$response       = new \stdClass();
		$response->type = $payment_type;
		\WC_Stripe_API::set_mock_response( $response );

		$array = $this->resolve(
			new PaymentMethodData( 'stripe' ),
			array( 'wc-stripe-payment-method' => 'pm_123' )
		)->to_array();

		$this->assertSame( $payment_type, $array['payment_type'] );
		$this->assertSame( $expected_wallet, $array['instrument']['wallet'] );
	}

	/**
	 * Supported Stripe provider payment types.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function provider_payment_type_provider(): array {
		return array(
			'Amazon Pay'             => array( 'amazon_pay', 'amazon_pay' ),
			'Amazon Pay uppercase'   => array( 'AMAZON_PAY', 'amazon_pay' ),
			'PayPal'                 => array( 'paypal', 'paypal' ),
			'PayPal uppercase'       => array( 'PAYPAL', 'paypal' ),
			'Link'                   => array( 'link', 'link' ),
			'Link uppercase'         => array( 'LINK', 'link' ),
			'Cash App Pay'           => array( 'cashapp', 'cash_app_pay' ),
			'Cash App Pay uppercase' => array( 'CASHAPP', 'cash_app_pay' ),
			'WeChat Pay'             => array( 'wechat_pay', 'wechat_pay' ),
		);
	}

	/**
	 * @testdox Preserves all supported Stripe card wallet values.
	 *
	 * @dataProvider provider_card_wallet_provider
	 *
	 * @param string $provider_wallet Stripe card wallet value.
	 * @param string $expected_wallet Expected wallet value.
	 */
	public function test_preserves_provider_card_wallet( string $provider_wallet, string $expected_wallet ): void {
		$response                     = $this->create_card_response();
		$response->card->wallet       = new \stdClass();
		$response->card->wallet->type = $provider_wallet;
		\WC_Stripe_API::set_mock_response( $response );

		$array = $this->resolve(
			new PaymentMethodData( 'stripe' ),
			array( 'wc-stripe-payment-method' => 'pm_123' )
		)->to_array();

		$this->assertSame( $expected_wallet, $array['instrument']['wallet'] );
	}

	/**
	 * Stripe card wallet values.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function provider_card_wallet_provider(): array {
		return array(
			'American Express Checkout' => array( 'amex_express_checkout', 'amex_express_checkout' ),
			'Apple Pay'                 => array( 'apple_pay', 'apple_pay' ),
			'Google Pay'                => array( 'google_pay', 'google_pay' ),
			'Link'                      => array( 'link', 'link' ),
			'Masterpass'                => array( 'masterpass', 'masterpass' ),
			'Samsung Pay'               => array( 'samsung_pay', 'samsung_pay' ),
			'Visa Checkout'             => array( 'visa_checkout', 'visa_checkout' ),
			'new provider value'        => array( 'future_wallet', 'future_wallet' ),
		);
	}

	/**
	 * @testdox Preserves an existing wallet and unrelated resolved data.
	 */
	public function test_preserves_existing_wallet_and_resolved_data(): void {
		WC_Stripe_Account_Stub::set_account_data( array( 'id' => 'acct_123' ) );
		$response                     = $this->create_card_response();
		$response->card->wallet       = new \stdClass();
		$response->card->wallet->type = 'apple_pay';
		\WC_Stripe_API::set_mock_response( $response );
		$resolved = new PaymentMethodData(
			'stripe',
			'card',
			true,
			PaymentInstrumentData::from_array( array( 'wallet' => 'existing_wallet' ) )
		);

		$array = $this->resolve(
			$resolved,
			array(
				'wc-stripe-payment-method' => 'pm_123',
				'express_payment_type'     => 'google_pay',
			)
		)->to_array();

		$this->assertSame( 'existing_wallet', $array['instrument']['wallet'] );
		$this->assertSame( '4242', $array['instrument']['last4'] );
		$this->assertSame( 'acct_123', $array['merchant_identifier'] );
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
	 * Resolve Stripe payment data from inside a running hook, as the plugin's protectors do.
	 *
	 * The hook's other callbacks, such as the protector that verifies on it,
	 * are removed so that only the resolution runs. WP_UnitTestCase restores
	 * all hooks after each test.
	 *
	 * @param ?string $hook                    The hook to resolve in, or null to resolve outside any hook.
	 * @param array   $checkout_payment_fields The posted payment fields.
	 * @return PaymentMethodData The resolved data.
	 */
	private function resolve_during_hook( ?string $hook, array $checkout_payment_fields ): PaymentMethodData {
		$resolve = fn() => $this->resolve( new PaymentMethodData( 'stripe' ), $checkout_payment_fields );
		if ( null === $hook ) {
			return $resolve();
		}

		$resolved = null;
		remove_all_filters( $hook );
		add_filter(
			$hook,
			function ( $value ) use ( $resolve, &$resolved ) {
				$resolved = $resolve();
				return $value;
			}
		);
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Runs an existing hook under test.
		apply_filters( $hook, true );

		$this->assertInstanceOf( PaymentMethodData::class, $resolved );
		return $resolved;
	}

	/**
	 * Create a mock card API response.
	 *
	 * @return \stdClass
	 */
	private function create_card_response(): \stdClass {
		$response       = new \stdClass();
		$response->type = 'card';

		$card_data              = new \stdClass();
		$card_data->brand       = 'visa';
		$card_data->funding     = 'credit';
		$card_data->last4       = '4242';
		$card_data->fingerprint = 'fp_stripe123';
		$card_data->country     = 'US';
		$card_data->exp_month   = 12;
		$card_data->exp_year    = 2025;

		$response->card = $card_data;

		$address              = new \stdClass();
		$address->postal_code = '10001';

		$billing_details          = new \stdClass();
		$billing_details->address = $address;

		$response->billing_details = $billing_details;

		return $response;
	}
}
