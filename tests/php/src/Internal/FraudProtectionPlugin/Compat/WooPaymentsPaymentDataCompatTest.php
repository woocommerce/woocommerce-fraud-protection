<?php
/**
 * WooPaymentsPaymentDataCompatTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\FraudProtectionPlugin\Compat;

use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\GatewayNativeSupport;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\WooPaymentsPaymentDataCompat;
use Automattic\WooCommerce\FraudProtection\FraudProtectionFeature;
use Automattic\WooCommerce\FraudProtection\GatewayPaymentData;
use Automattic\WooCommerce\FraudProtection\Schemas\CheckResult;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentInstrumentData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentMethodData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentMode;
use Automattic\WooCommerce\FraudProtection\Tests\FraudProtectionUnitTestCase;
use Automattic\WooCommerce\FraudProtection\Tests\Support\FakeNativeGateway;
use WCPay\Core\Server\Request\Get_Setup_Intention;

require_once __DIR__ . '/../../../../stubs/wc-payments-get-setup-intention.php';

// Stub WooPayments classes if not loaded. Tests inject API mocks via \WC_Payments::set_api_client().
// The following classes keep the names of the external API that they model.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Classes.ClassFileName.NoMatch, Squiz.Classes.ValidClassName.NotCamelCaps
if ( ! class_exists( '\WC_Payments', false ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	/** WooPayments account service test stub. */
	class WC_Payments_Account_Service_Stub {
		/**
		 * Account identifier returned by the account service.
		 *
		 * @var mixed
		 */
		private static $stripe_account_id;

		/**
		 * Account data returned by refresh_account_data().
		 *
		 * @var mixed
		 */
		private static $account_data;
		/** @var int Account identifier call count. */
		private static int $stripe_account_id_calls = 0;
		/** @var int Account refresh call count. */
		private static int $refresh_account_data_calls = 0;

		/**
		 * Whether account methods should throw.
		 *
		 * @var bool
		 */
		private static bool $throws = false;
		/** @var bool Whether account refreshes should throw. */
		private static bool $refresh_throws = false;

		/**
		 * Provide the set_stripe_account_id() test stub.
		 *
		 * @param mixed $account_id Test value.
		 */
		public static function set_stripe_account_id( $account_id ): void {
			self::$stripe_account_id = $account_id;
		}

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
		 * Provide the set_refresh_throws() test stub.
		 *
		 * @param bool $throws Test value.
		 */
		public static function set_refresh_throws( bool $throws ): void {
			self::$refresh_throws = $throws;
		}

		/**
		 * Provide the reset() test stub.
		 */
		public static function reset(): void {
			self::$stripe_account_id          = null;
			self::$account_data               = null;
			self::$throws                     = false;
			self::$refresh_throws             = false;
			self::$stripe_account_id_calls    = 0;
			self::$refresh_account_data_calls = 0;
		}

		/**
		 * Provide the get_stripe_account_id_calls() test stub.
		 */
		public static function get_stripe_account_id_calls(): int {
			return self::$stripe_account_id_calls;
		}

		/**
		 * Provide the get_refresh_account_data_calls() test stub.
		 */
		public static function get_refresh_account_data_calls(): int {
			return self::$refresh_account_data_calls;
		}

		/**
		 * Provide the get_stripe_account_id() test stub.
		 */
		public function get_stripe_account_id() {
			++self::$stripe_account_id_calls;
			if ( self::$throws ) {
				throw new \RuntimeException( 'Account lookup failed' );
			}

			return self::$stripe_account_id;
		}

		/**
		 * Provide the refresh_account_data() test stub.
		 */
		public function refresh_account_data() {
			++self::$refresh_account_data_calls;
			if ( self::$throws || self::$refresh_throws ) {
				throw new \RuntimeException( 'Account refresh failed' );
			}

			return self::$account_data;
		}
	}

	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	/** WooPayments API client test stub. */
	class WC_Payments_API_Client_Stub {
		/** @var int Payment method lookup call count. */
		private static int $payment_method_calls = 0;

		/** Reset the payment method lookup call count. */
		public static function reset(): void {
			self::$payment_method_calls = 0;
		}

		/** Return the payment method lookup call count. */
		public static function get_payment_method_calls(): int {
			return self::$payment_method_calls;
		}

		/**
		 * Provide the get_payment_method() test stub.
		 *
		 * @param string $payment_method_id Test value.
		 */
		public function get_payment_method( string $payment_method_id ): array {
			++self::$payment_method_calls;
			unset( $payment_method_id );
			return array();
		}
	}

	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	/** WooPayments plugin test stub. */
	class WC_Payments_Stub {
		/** @var bool Whether live mode is active. */
		private static bool $live = true;
		/** @var bool Whether mode data is available. */
		private static bool $mode_available = true;
		/** @var \WC_Payments_API_Client|null API client. */
		private static ?\WC_Payments_API_Client $api_client = null;
		/** @var bool Whether the API client was set. */
		private static bool $api_client_set = false;

		/**
		 * Provide the set_live() test stub.
		 *
		 * @param bool $live Test value.
		 */
		public static function set_live( bool $live ): void {
			self::$live = $live;
		}

		/**
		 * Provide the set_mode_available() test stub.
		 *
		 * @param bool $available Test value.
		 */
		public static function set_mode_available( bool $available ): void {
			self::$mode_available = $available;
		}

		/**
		 * Provide the mode() test stub.
		 */
		public static function mode(): ?object {
			if ( ! self::$mode_available ) {
				return null;
			}
			$live = self::$live;
			return new class( $live ) {
				/** @var bool Whether live mode is active. */
				private bool $live;
				/**
				 * Provide the __construct() test stub.
				 *
				 * @param bool $live Test value.
				 */
				public function __construct( bool $live ) {
					$this->live = $live;
				}
				/**
				 * Provide the is_live() test stub.
				 */
				public function is_live(): bool {
					return $this->live;
				}
			};
		}

		/**
		 * Provide the set_api_client() test stub.
		 *
		 * @param ?\WC_Payments_API_Client $client Test value.
		 */
		public static function set_api_client( ?\WC_Payments_API_Client $client ): void {
			self::$api_client     = $client;
			self::$api_client_set = true;
		}

		/**
		 * Provide the get_account_service() test stub.
		 */
		public static function get_account_service(): object {
			return new WC_Payments_Account_Service_Stub();
		}

		/**
		 * Provide the get_payments_api_client() test stub.
		 */
		public static function get_payments_api_client(): ?\WC_Payments_API_Client {
			return self::$api_client_set ? self::$api_client : new \WC_Payments_API_Client();
		}

		/**
		 * Provide the reset() test stub.
		 */
		public static function reset(): void {
			self::$live           = true;
			self::$mode_available = true;
			self::$api_client     = null;
			self::$api_client_set = false;
		}
	}

	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	/** WooPayments feature test stub. */
	class WC_Payments_Features_Stub {
		/** @var bool Whether WooPay is enabled. */
		private static bool $woopay_enabled = false;

		/**
		 * Provide the set_woopay_enabled() test stub.
		 *
		 * @param bool $enabled Test value.
		 */
		public static function set_woopay_enabled( bool $enabled ): void {
			self::$woopay_enabled = $enabled;
		}

		/**
		 * Provide the is_woopay_enabled() test stub.
		 */
		public static function is_woopay_enabled(): bool {
			return self::$woopay_enabled;
		}

		/**
		 * Provide the reset() test stub.
		 */
		public static function reset(): void {
			self::$woopay_enabled = false;
		}
	}

	class_alias( __NAMESPACE__ . '\WC_Payments_API_Client_Stub', 'WC_Payments_API_Client' );
	class_alias( __NAMESPACE__ . '\WC_Payments_Stub', 'WC_Payments' );
	class_alias( __NAMESPACE__ . '\WC_Payments_Features_Stub', 'WC_Payments_Features' );
}

// Stub the class of the WooPayments plugin's own gateways if the real class isn't loaded.
if ( ! class_exists( '\WC_Payment_Gateway_WCPay', false ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	/** WooPayments gateway test stub. */
	class WC_Payment_Gateway_WCPay_Stub extends \WC_Payment_Gateway {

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

	class_alias( __NAMESPACE__ . '\WC_Payment_Gateway_WCPay_Stub', 'WC_Payment_Gateway_WCPay' );
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
/** WooPay request proof test stub. */
class WooPay_Session_Stub {
	/** @var mixed Proof result. */
	private static $result = false;
	/** @var bool Whether the proof check throws. */
	private static bool $throws = false;

	/**
	 * Configure the proof result.
	 *
	 * @param mixed $result Test value.
	 * @param bool  $throws Whether the proof check throws.
	 */
	public static function configure( $result, bool $throws = false ): void {
		self::$result = $result;
		self::$throws = $throws;
	}

	/** Provide the WooPay request proof method. */
	public static function is_request_vouched_by_woopay() {
		if ( self::$throws ) {
			throw new \RuntimeException( 'Proof failed' );
		}

		return self::$result;
	}
}

// phpcs:enable Squiz.Classes.ClassFileName.NoMatch, Squiz.Classes.ValidClassName.NotCamelCaps

/**
 * Tests for the WooPaymentsPaymentDataCompat class.
 *
 * @covers \Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\WooPaymentsPaymentDataCompat
 */
class WooPaymentsPaymentDataCompatTest extends FraudProtectionUnitTestCase {

	/**
	 * The System Under Test.
	 *
	 * @var WooPaymentsPaymentDataCompat
	 */
	private WooPaymentsPaymentDataCompat $sut;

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

		$this->sut = new WooPaymentsPaymentDataCompat();
		$this->sut->init( $this->gateway_payment_data );
		$this->sut->register();

		$this->register_payment_gateways( ...self::woopayments_gateways() );
	}

	/**
	 * The WooPayments plugin's own gateways that the tests use.
	 *
	 * @return \WC_Payment_Gateway[]
	 */
	private static function woopayments_gateways(): array {
		return array(
			new \WC_Payment_Gateway_WCPay( 'woocommerce_payments' ),
			new \WC_Payment_Gateway_WCPay( 'woocommerce_payments_sepa_debit' ),
			new \WC_Payment_Gateway_WCPay( 'woocommerce_payments_bancontact' ),
		);
	}

	/**
	 * Clean up after each test.
	 */
	public function tearDown(): void {
		\WC_Payments::reset();
		\WC_Payments_Features::reset();
		remove_all_filters( 'wcpay_is_woopay_store_api_request' );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		WC_Payments_Account_Service_Stub::reset();
		WC_Payments_API_Client_Stub::reset();
		Get_Setup_Intention::reset();
		parent::tearDown();
	}

	/**
	 * @testdox Stands aside for the whole WooPayments family when the main gateway declares native payment-data support.
	 */
	public function test_stands_aside_when_gateway_declares_native_payment_data(): void {
		$this->register_payment_gateways( new FakeNativeGateway( 'woocommerce_payments', array( FraudProtectionFeature::PAYMENT_DATA ) ) );
		\WC_Payments::set_live( false );
		$resolved = new PaymentMethodData( 'woocommerce_payments_sepa_debit' );

		$result = $this->resolve( $resolved, array( 'wcpay-payment-method' => 'pm_123' ) );

		$this->assertSame( $resolved, $result, 'The gateway resolves its own payment data' );
	}

	/**
	 * @testdox A declaration on one WooPayments APM gateway covers only that payment method.
	 */
	public function test_apm_gateway_declaration_covers_only_its_attempts(): void {
		$this->register_payment_gateways( new \WC_Payment_Gateway_WCPay( 'woocommerce_payments' ), new FakeNativeGateway( 'woocommerce_payments_sepa_debit', array( FraudProtectionFeature::PAYMENT_DATA ) ) );
		\WC_Payments::set_live( false );
		$resolved = new PaymentMethodData( 'woocommerce_payments_sepa_debit' );

		$this->assertSame( $resolved, $this->resolve( $resolved, array() ), 'The declaring gateway resolves its own payment data' );
		$this->assertSame( 'test', $this->resolve( new PaymentMethodData( 'woocommerce_payments' ), array() )->to_array()['transaction_mode'], 'The main gateway is not covered' );
	}

	/**
	 * @testdox Stands aside for the gateways that WooPayments' own resolver covers.
	 */
	public function test_stands_aside_for_woopayments_resolver(): void {
		$this->gateway_payment_data->register_resolver( 'woocommerce_payments_*', static fn( array $fields, PaymentMethodData $resolved ) => new PaymentMethodData( $resolved->get_gateway(), 'from_woopayments' ) );
		\WC_Payments::set_live( false );

		$this->assertSame( 'from_woopayments', $this->resolve( new PaymentMethodData( 'woocommerce_payments_sepa_debit' ), array() )->to_array()['payment_type'] );
		$this->assertSame( 'test', $this->resolve( new PaymentMethodData( 'woocommerce_payments' ), array() )->to_array()['transaction_mode'], 'The main gateway is not covered' );
	}

	/**
	 * @testdox Returns resolved for non-WooPayments payment methods.
	 */
	public function test_returns_resolved_for_non_woopayments(): void {
		$resolved = new PaymentMethodData( 'stripe', 'card' );

		$result = $this->resolve( $resolved, array() );

		$this->assertSame( $resolved, $result );
	}

	/**
	 * @testdox Includes test mode when WooPayments is not in live mode.
	 */
	public function test_includes_test_mode(): void {
		\WC_Payments::set_live( false );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array()
		);

		$this->assertSame( PaymentMode::Test->value, $result->to_array()['transaction_mode'] );
	}

	/**
	 * @testdox Includes live mode when WooPayments is in live mode.
	 */
	public function test_includes_live_mode(): void {
		\WC_Payments::set_live( true );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array()
		);

		$this->assertSame( PaymentMode::Live->value, $result->to_array()['transaction_mode'] );
	}

	/**
	 * @testdox Includes the connected account identifier from the account service.
	 */
	public function test_includes_account_identifier(): void {
		WC_Payments_Account_Service_Stub::set_stripe_account_id( ' acct_123 ' );

		$array = $this->resolve( new PaymentMethodData( 'woocommerce_payments' ), array() )->to_array();

		$this->assertSame( 'acct_123', $array['merchant_identifier'] );
		$this->assertSame( 'account', $array['merchant_identifier_type'] );
		$this->assertSame( 1, WC_Payments_Account_Service_Stub::get_stripe_account_id_calls() );
		$this->assertSame( 0, WC_Payments_Account_Service_Stub::get_refresh_account_data_calls() );
	}

	/**
	 * @testdox Does not refresh a null account result outside classic Ajax.
	 */
	public function test_does_not_refresh_null_account_result_outside_ajax(): void {
		WC_Payments_Account_Service_Stub::set_account_data( array( 'account_id' => 'acct_123' ) );

		$array = $this->resolve( new PaymentMethodData( 'woocommerce_payments' ), array() )->to_array();

		$this->assertNull( $array['merchant_identifier'] );
		$this->assertSame( 'account', $array['merchant_identifier_type'] );
		$this->assertSame( 1, WC_Payments_Account_Service_Stub::get_stripe_account_id_calls() );
		$this->assertSame( 0, WC_Payments_Account_Service_Stub::get_refresh_account_data_calls() );
	}

	/**
	 * @testdox Refreshes once for a null account result during classic Ajax.
	 */
	public function test_refreshes_once_for_null_account_result_during_ajax(): void {
		WC_Payments_Account_Service_Stub::set_account_data( array( 'account_id' => ' acct_123 ' ) );
		add_filter( 'wp_doing_ajax', '__return_true' );

		$array = $this->resolve( new PaymentMethodData( 'woocommerce_payments' ), array() )->to_array();

		$this->assertSame( 'acct_123', $array['merchant_identifier'] );
		$this->assertSame( 'account', $array['merchant_identifier_type'] );
		$this->assertSame( 1, WC_Payments_Account_Service_Stub::get_stripe_account_id_calls() );
		$this->assertSame( 1, WC_Payments_Account_Service_Stub::get_refresh_account_data_calls() );
	}

	/**
	 * @testdox Omits the account identifier when account lookup fails.
	 */
	public function test_omits_account_identifier_when_lookup_throws(): void {
		WC_Payments_Account_Service_Stub::set_throws( true );

		$array = $this->resolve( new PaymentMethodData( 'woocommerce_payments' ), array() )->to_array();

		$this->assertNull( $array['merchant_identifier'] );
		$this->assertSame( 'account', $array['merchant_identifier_type'] );
		$this->assertSame( PaymentMode::Live->value, $array['transaction_mode'] );
	}

	/**
	 * @testdox Omits the account identifier when the classic Ajax refresh result is invalid.
	 *
	 * @dataProvider invalid_refresh_data_provider
	 *
	 * @param mixed $account_data Refreshed account data.
	 * @param bool  $throws Whether the refresh throws.
	 */
	public function test_omits_invalid_ajax_refresh_account_identifier( $account_data, bool $throws ): void {
		WC_Payments_Account_Service_Stub::set_account_data( $account_data );
		WC_Payments_Account_Service_Stub::set_refresh_throws( $throws );
		add_filter( 'wp_doing_ajax', '__return_true' );

		$array = $this->resolve( new PaymentMethodData( 'woocommerce_payments' ), array() )->to_array();

		$this->assertNull( $array['merchant_identifier'] );
		$this->assertSame( 'account', $array['merchant_identifier_type'] );
		$this->assertSame( 1, WC_Payments_Account_Service_Stub::get_refresh_account_data_calls() );
	}

	/**
	 * @return array<string, array{mixed, bool}>
	 */
	public function invalid_refresh_data_provider(): array {
		return array(
			'false'     => array( false, false ),
			'malformed' => array( array( 'id' => 'acct_123' ), false ),
			'throwing'  => array( null, true ),
		);
	}

	/**
	 * @testdox Matches APM gateways like woocommerce_payments_bancontact.
	 */
	public function test_matches_apm_gateway(): void {
		\WC_Payments::set_live( false );
		WC_Payments_Account_Service_Stub::set_stripe_account_id( 'acct_123' );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments_bancontact' ),
			array()
		);

		$array = $result->to_array();
		$this->assertSame( PaymentMode::Test->value, $array['transaction_mode'] );
		$this->assertSame( 'acct_123', $array['merchant_identifier'] );
		$this->assertSame( 'account', $array['merchant_identifier_type'] );
	}

	/**
	 * @testdox Does not match unrelated gateways with similar prefix.
	 */
	public function test_does_not_match_unrelated_gateway(): void {
		$resolved = new PaymentMethodData( 'woocommerce_paymentsx' );

		$result = $this->resolve( $resolved, array() );

		$this->assertSame( $resolved, $result );
	}

	/**
	 * @testdox Transaction mode is unknown when WooPayments Mode is unavailable.
	 */
	public function test_transaction_mode_unknown_when_mode_unavailable(): void {
		\WC_Payments::set_mode_available( false );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array()
		);

		$this->assertSame( PaymentMode::Unknown->value, $result->to_array()['transaction_mode'] );
	}

	/**
	 * @testdox Reports WooPayments' mode for its own payment method gateways.
	 */
	public function test_includes_mode_for_woopayments_payment_method_gateway(): void {
		\WC_Payments::set_live( false );

		$result = $this->resolve( new PaymentMethodData( 'woocommerce_payments_bancontact' ), array() );

		$this->assertSame( PaymentMode::Test->value, $result->to_array()['transaction_mode'] );
	}

	/**
	 * @testdox Reports an unknown mode for a gateway with a WooPayments-like ID that WooPayments doesn't own.
	 * @dataProvider not_woopayments_gateway_provider
	 *
	 * @param bool $registered Whether a gateway with the ID is registered at all.
	 */
	public function test_unknown_mode_for_gateway_not_owned_by_woopayments( bool $registered ): void {
		\WC_Payments::set_live( false );
		if ( $registered ) {
			$this->register_payment_gateways( new \WC_Payment_Gateway_WCPay( 'woocommerce_payments' ), new FakeNativeGateway( 'woocommerce_payments_other', array() ) );
		} else {
			$this->register_payment_gateways( new \WC_Payment_Gateway_WCPay( 'woocommerce_payments' ) );
		}

		$result = $this->resolve( new PaymentMethodData( 'woocommerce_payments_other' ), array() );

		$this->assertSame( PaymentMode::Unknown->value, $result->to_array()['transaction_mode'], "WooPayments' test mode must not describe another plugin's payments" );
	}

	/**
	 * Gateways with a WooPayments-like ID that WooPayments doesn't own.
	 *
	 * @return array<string, array{bool}>
	 */
	public function not_woopayments_gateway_provider(): array {
		return array(
			"another plugin's gateway" => array( true ),
			'unregistered gateway'     => array( false ),
		);
	}

	/**
	 * @testdox Augments pre-resolved data with transaction mode.
	 */
	public function test_augments_preresolved_with_mode(): void {
		\WC_Payments::set_live( true );

		$resolved = new PaymentMethodData( 'woocommerce_payments', 'card', true );

		$result = $this->resolve( $resolved, array() );

		$this->assertNotSame( $resolved, $result );
		$array = $result->to_array();
		$this->assertSame( PaymentMode::Live->value, $array['transaction_mode'] );
		$this->assertSame( 'card', $array['payment_type'] );
		$this->assertTrue( $array['is_saved_payment_method'] );
	}

	// --- Card resolution ---

	/**
	 * @testdox Resolves card details from mocked API response.
	 */
	public function test_resolves_card_via_api(): void {
		\WC_Payments::set_live( false );
		WC_Payments_Account_Service_Stub::set_stripe_account_id( 'acct_123' );

		$this->mock_api_response( $this->create_card_response() );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'wcpay-payment-method' => 'pm_card_123' )
		);

		$this->assertSame(
			array(
				'gateway'                  => 'woocommerce_payments',
				'payment_type'             => 'card',
				'is_saved_payment_method'  => false,
				'instrument'               => array(
					'brand'              => 'visa',
					'funding'            => 'credit',
					'last4'              => '4242',
					'fingerprint'        => 'fp_wcpay123',
					'country'            => 'US',
					'exp_month'          => 12,
					'exp_year'           => 2025,
					'billing_postcode'   => '10001',
					'wallet'             => null,
					'payer_email'        => null,
					'bank_code'          => null,
					'bin'                => '424242',
					'cvc_check'          => CheckResult::Pass->value,
					'avs_address_check'  => CheckResult::Fail->value,
					'avs_postcode_check' => CheckResult::Unchecked->value,
				),
				'transaction_mode'         => PaymentMode::Test->value,
				'merchant_identifier'      => 'acct_123',
				'merchant_identifier_type' => 'account',
			),
			$result->to_array()
		);
	}

	/**
	 * @testdox Handles missing card fields gracefully.
	 */
	public function test_handles_missing_card_fields(): void {
		$this->mock_api_response(
			array(
				'type' => 'card',
				'card' => array(
					'brand' => 'mastercard',
					'last4' => '1234',
				),
			)
		);

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'wcpay-payment-method' => 'pm_partial_123' )
		);

		$array = $result->to_array();
		$this->assertSame( 'card', $array['payment_type'] );
		$this->assertSame( 'mastercard', $array['instrument']['brand'] );
		$this->assertSame( '1234', $array['instrument']['last4'] );
		$this->assertNull( $array['instrument']['funding'] );
		$this->assertNull( $array['instrument']['country'] );
	}

	// --- Wallet / Express ---

	/**
	 * @testdox Resolves wallet type for express payment method (Apple Pay).
	 */
	public function test_resolves_wallet_type_for_express_method(): void {
		$response                   = $this->create_card_response();
		$response['card']['wallet'] = array( 'type' => 'apple_pay' );

		$this->mock_api_response( $response );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'wcpay-payment-method' => 'pm_apple_123' )
		);

		$this->assertSame( 'apple_pay', $result->to_array()['instrument']['wallet'] );
	}

	/**
	 * @testdox Normalizes supported express request wallet values when provider lookup is unavailable.
	 *
	 * @dataProvider express_request_wallet_provider
	 * @param mixed  $value    Request value.
	 * @param string $expected Expected wallet.
	 */
	public function test_normalizes_express_request_wallet( $value, string $expected ): void {
		\WC_Payments_Features::set_woopay_enabled( true );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'express_payment_type' => $value )
		);

		$this->assertSame( $expected, $result->to_array()['instrument']['wallet'] );
	}

	/** @return array<string, array{string, string}> */
	public function express_request_wallet_provider(): array {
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
	 * @testdox Ignores unsupported express request wallet values.
	 *
	 * @dataProvider unsupported_wallet_provider
	 * @param mixed $value Request value.
	 */
	public function test_ignores_unsupported_express_request_wallet( $value ): void {
		\WC_Payments_Features::set_woopay_enabled( true );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'express_payment_type' => $value )
		);

		$this->assertNull( $result->to_array()['instrument']['wallet'] );
	}

	/** @return array<string, array{mixed}> */
	public function unsupported_wallet_provider(): array {
		return array(
			'normalized output' => array( 'cash_app_pay' ),
			'unknown'           => array( 'future_wallet' ),
			'empty'             => array( '' ),
			'array'             => array( array( 'apple_pay' ) ),
			'object'            => array( new \stdClass() ),
		);
	}

	/**
	 * @testdox Maps known provider payment types to wallets.
	 *
	 * @dataProvider provider_payment_type_wallet_provider
	 * @param string $payment_type Provider payment type.
	 * @param string $expected     Expected wallet.
	 */
	public function test_maps_provider_payment_type_to_wallet( string $payment_type, string $expected ): void {
		$this->mock_api_response(
			array(
				'type'        => $payment_type,
				$payment_type => array(),
			)
		);

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'wcpay-payment-method' => 'pm_wallet_123' )
		);

		$this->assertSame( $expected, $result->to_array()['instrument']['wallet'] );
	}

	/** @return array<string, array{string, string}> */
	public function provider_payment_type_wallet_provider(): array {
		return array(
			'Amazon Pay'             => array( 'amazon_pay', 'amazon_pay' ),
			'Amazon Pay uppercase'   => array( 'AMAZON_PAY', 'amazon_pay' ),
			'PayPal'                 => array( 'paypal', 'paypal' ),
			'PayPal uppercase'       => array( 'PAYPAL', 'paypal' ),
			'Link'                   => array( 'link', 'link' ),
			'Link uppercase'         => array( 'LINK', 'link' ),
			'Cash App Pay'           => array( 'cashapp', 'cash_app_pay' ),
			'Cash App Pay uppercase' => array( 'CASHAPP', 'cash_app_pay' ),
			'Alipay'                 => array( 'alipay', 'alipay' ),
			'GrabPay'                => array( 'grabpay', 'grabpay' ),
			'WeChat Pay'             => array( 'wechat_pay', 'wechat_pay' ),
		);
	}

	/** @testdox Preserves an existing provider wallet instead of applying a request fallback. */
	public function test_preserves_existing_provider_wallet(): void {
		$response                   = $this->create_card_response();
		$response['card']['wallet'] = array( 'type' => 'future_wallet' );
		$this->mock_api_response( $response );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array(
				'wcpay-payment-method' => 'pm_wallet_123',
				'express_payment_type' => 'google_pay',
			)
		);

		$this->assertSame( 'future_wallet', $result->to_array()['instrument']['wallet'] );
	}

	/** @testdox Uses the legacy WooPay proof filter only for a strict true result. */
	public function test_legacy_woopay_proof_requires_strict_true(): void {
		\WC_Payments_Features::set_woopay_enabled( true );
		add_filter( 'wcpay_is_woopay_store_api_request', '__return_true' );
		$request = array(
			'express_payment_type' => 'google_pay',
			'wcpay-payment-method' => 'pm_platform_scoped',
		);

		$trusted = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			$request
		);

		remove_filter( 'wcpay_is_woopay_store_api_request', '__return_true' );
		add_filter( 'wcpay_is_woopay_store_api_request', static fn() => '1' );

		$untrusted = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			$request
		);

		$this->assertSame( 'woopay', $trusted->to_array()['instrument']['wallet'] );
		$this->assertSame( 'google_pay', $untrusted->to_array()['instrument']['wallet'] );
		$this->assertSame( 0, WC_Payments_API_Client_Stub::get_payment_method_calls() );
	}

	/** @testdox Raw WooPay request claims do not produce a wallet label. */
	public function test_raw_woopay_claims_are_not_trusted(): void {
		\WC_Payments_Features::set_woopay_enabled( true );
		$this->set_server_variables( array( 'HTTP_USER_AGENT' => 'WooPay' ) );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'is_woopay' => '1' )
		);

		$this->assertNull( $result->to_array()['instrument']['wallet'] );
	}

	/**
	 * @testdox The current WooPay proof method has priority over the legacy filter.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_current_woopay_proof_method_has_priority(): void {
		class_alias( WooPay_Session_Stub::class, '\WCPay\WooPay\WooPay_Session' );
		\WC_Payments_Features::set_woopay_enabled( true );

		$legacy_filter_calls = 0;
		add_filter(
			'wcpay_is_woopay_store_api_request',
			static function () use ( &$legacy_filter_calls ): bool {
				++$legacy_filter_calls;
				return true;
			}
		);

		$request = array(
			'express_payment_type' => 'apple_pay',
			'wcpay-payment-method' => 'pm_platform_scoped',
		);

		WooPay_Session_Stub::configure( true );
		$trusted = $this->resolve( new PaymentMethodData( 'woocommerce_payments' ), $request );

		WooPay_Session_Stub::configure( false );
		$rejected = $this->resolve( new PaymentMethodData( 'woocommerce_payments' ), $request );

		WooPay_Session_Stub::configure( '1' );
		$request['express_payment_type'] = 'google_pay';
		$non_boolean                     = $this->resolve( new PaymentMethodData( 'woocommerce_payments' ), $request );

		WooPay_Session_Stub::configure( false, true );
		$failed = $this->resolve( new PaymentMethodData( 'woocommerce_payments' ), $request );

		$this->assertSame( 'woopay', $trusted->to_array()['instrument']['wallet'] );
		$this->assertSame( 'apple_pay', $rejected->to_array()['instrument']['wallet'] );
		$this->assertSame( 'google_pay', $non_boolean->to_array()['instrument']['wallet'] );
		$this->assertSame( 'google_pay', $failed->to_array()['instrument']['wallet'] );
		$this->assertSame( 0, $legacy_filter_calls );
		$this->assertSame( 0, WC_Payments_API_Client_Stub::get_payment_method_calls() );
	}

	// --- Bank types ---

	/**
	 * @testdox Resolves bank data for SEPA debit including bank_code.
	 */
	public function test_resolves_bank_data_for_sepa(): void {
		$this->mock_api_response(
			array(
				'type'       => 'sepa_debit',
				'sepa_debit' => array(
					'country'     => 'DE',
					'fingerprint' => 'fp_sepa_456',
					'last4'       => '3456',
					'bank_code'   => '19043',
				),
			)
		);

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'wcpay-payment-method' => 'pm_sepa_123' )
		);

		$array = $result->to_array();
		$this->assertSame( 'sepa_debit', $array['payment_type'] );
		$this->assertSame( 'DE', $array['instrument']['country'] );
		$this->assertSame( 'fp_sepa_456', $array['instrument']['fingerprint'] );
		$this->assertSame( '3456', $array['instrument']['last4'] );
		$this->assertSame( '19043', $array['instrument']['bank_code'] );
		$this->assertNull( $array['instrument']['brand'] );
		$this->assertNull( $array['instrument']['exp_month'] );
	}

	/**
	 * @testdox Resolves BECS debit bank data.
	 */
	public function test_resolves_becs_debit(): void {
		$this->mock_api_response(
			array(
				'type'          => 'au_becs_debit',
				'au_becs_debit' => array(
					'bsb_number'  => '000-000',
					'fingerprint' => 'fp_becs_789',
					'last4'       => '7890',
				),
			)
		);

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'wcpay-payment-method' => 'pm_becs_123' )
		);

		$array = $result->to_array();
		$this->assertSame( 'au_becs_debit', $array['payment_type'] );
		$this->assertSame( 'fp_becs_789', $array['instrument']['fingerprint'] );
		$this->assertSame( '7890', $array['instrument']['last4'] );
		$this->assertSame( '000-000', $array['instrument']['bank_code'] );
	}

	/**
	 * @testdox Returns empty instrument for non-bank type (link).
	 */
	public function test_returns_empty_instrument_for_non_bank_type(): void {
		$this->mock_api_response(
			array(
				'type' => 'link',
				'link' => array(
					'email' => 'user@example.com',
				),
			)
		);

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'wcpay-payment-method' => 'pm_link_123' )
		);

		$array = $result->to_array();
		$this->assertSame( 'link', $array['payment_type'] );
		$expected_instrument           = PaymentInstrumentData::empty()->to_array();
		$expected_instrument['wallet'] = 'link';
		$this->assertSame( $expected_instrument, $array['instrument'] );
	}

	/**
	 * @testdox Returns empty instrument when type_data is not an array.
	 */
	public function test_returns_empty_instrument_for_non_array_type_data(): void {
		$this->mock_api_response(
			array(
				'type' => 'card',
				'card' => 'not_an_array',
			)
		);

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'wcpay-payment-method' => 'pm_123' )
		);

		$this->assertSame( PaymentInstrumentData::empty()->to_array(), $result->to_array()['instrument'] );
	}

	// --- Saved payments ---

	/**
	 * @testdox Detects saved payment method via payment token key.
	 */
	public function test_detects_saved_payment_method(): void {
		$this->mock_api_response( $this->create_card_response() );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array(
				'wcpay-payment-method'                  => 'pm_saved_123',
				'wc-woocommerce_payments-payment-token' => 'token_abc',
			)
		);

		$this->assertTrue( $result->to_array()['is_saved_payment_method'] );
	}

	/**
	 * @testdox Marks as not saved when payment token is "new".
	 */
	public function test_not_saved_when_token_is_new(): void {
		$this->mock_api_response( $this->create_card_response() );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array(
				'wcpay-payment-method'                  => 'pm_new_123',
				'wc-woocommerce_payments-payment-token' => 'new',
			)
		);

		$this->assertFalse( $result->to_array()['is_saved_payment_method'] );
	}

	/**
	 * @testdox Resolves full instrument data for saved card via WC token, passing the token's pm_ ID to the API.
	 */
	public function test_resolves_saved_card_via_wc_token(): void {
		$token = new \WC_Payment_Token_CC();
		$token->set_gateway_id( 'woocommerce_payments' );
		$token->set_token( 'pm_saved_xyz' );
		$token->set_card_type( 'visa' );
		$token->set_last4( '4242' );
		$token->set_expiry_month( '12' );
		$token->set_expiry_year( '2028' );
		$token->set_user_id( get_current_user_id() );
		$token->save();

		$api_mock = $this->createMock( \WC_Payments_API_Client::class );
		$api_mock->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( 'pm_saved_xyz' )
			->willReturn( $this->create_card_response() );
		\WC_Payments::set_api_client( $api_mock );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array(
				'wc-woocommerce_payments-payment-token' => (string) $token->get_id(),
			)
		);

		$array = $result->to_array();
		$this->assertTrue( $array['is_saved_payment_method'] );
		$this->assertSame( 'card', $array['payment_type'] );
		$this->assertSame( 'visa', $array['instrument']['brand'] );
		$this->assertSame( 'fp_wcpay123', $array['instrument']['fingerprint'] );
	}

	/**
	 * @testdox Falls back to mode-only when token belongs to another user.
	 */
	public function test_falls_back_when_token_belongs_to_another_user(): void {
		\WC_Payments::set_live( false );

		$token = new \WC_Payment_Token_CC();
		$token->set_gateway_id( 'woocommerce_payments' );
		$token->set_token( 'pm_other_user' );
		$token->set_card_type( 'visa' );
		$token->set_last4( '1234' );
		$token->set_expiry_month( '01' );
		$token->set_expiry_year( '2030' );
		$token->set_user_id( 99999 ); // Different user.
		$token->save();

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array(
				'wc-woocommerce_payments-payment-token' => (string) $token->get_id(),
			)
		);

		$this->assertNull( $result->to_array()['payment_type'] );
	}

	/**
	 * @testdox Falls back to mode-only when token belongs to a different gateway.
	 */
	public function test_falls_back_when_token_belongs_to_different_gateway(): void {
		\WC_Payments::set_live( false );

		$token = new \WC_Payment_Token_CC();
		$token->set_gateway_id( 'stripe' );
		$token->set_token( 'pm_stripe_token' );
		$token->set_card_type( 'visa' );
		$token->set_last4( '4242' );
		$token->set_expiry_month( '12' );
		$token->set_expiry_year( '2030' );
		$token->set_user_id( get_current_user_id() );
		$token->save();

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array(
				'wc-woocommerce_payments-payment-token' => (string) $token->get_id(),
			)
		);

		$this->assertNull( $result->to_array()['payment_type'] );
	}

	/**
	 * @testdox Falls back to mode-only when saved token ID does not exist.
	 */
	public function test_falls_back_when_saved_token_not_found(): void {
		\WC_Payments::set_live( false );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array(
				'wc-woocommerce_payments-payment-token' => '99999',
			)
		);

		$array = $result->to_array();
		$this->assertSame( PaymentMode::Test->value, $array['transaction_mode'] );
		$this->assertNull( $array['payment_type'] );
	}

	// --- WooPay guard ---

	/**
	 * @testdox Skips resolution when WooPay is enabled.
	 */
	public function test_skips_resolution_when_woopay_enabled(): void {
		\WC_Payments::set_live( false );
		\WC_Payments_Features::set_woopay_enabled( true );
		WC_Payments_Account_Service_Stub::set_stripe_account_id( 'acct_123' );

		$this->mock_api_response( $this->create_card_response() );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'wcpay-payment-method' => 'pm_123' )
		);

		$array = $result->to_array();
		$this->assertNull( $array['payment_type'] );
		$this->assertSame( PaymentInstrumentData::empty()->to_array(), $array['instrument'] );
		$this->assertSame( PaymentMode::Test->value, $array['transaction_mode'] );
		$this->assertSame( 'acct_123', $array['merchant_identifier'] );
		$this->assertSame( 'account', $array['merchant_identifier_type'] );
	}

	/**
	 * @testdox Augments pre-resolved data when WooPay is enabled.
	 */
	public function test_augments_preresolved_on_woopay_enabled(): void {
		\WC_Payments::set_live( true );
		\WC_Payments_Features::set_woopay_enabled( true );

		$resolved = new PaymentMethodData( 'woocommerce_payments', 'card', true );

		$result = $this->resolve( $resolved, array( 'wcpay-payment-method' => 'pm_123' ) );

		$this->assertNotSame( $resolved, $result );
		$array = $result->to_array();
		$this->assertSame( PaymentMode::Live->value, $array['transaction_mode'] );
		$this->assertSame( 'card', $array['payment_type'] );
		$this->assertTrue( $array['is_saved_payment_method'] );
	}

	// --- Fail-open ---

	/**
	 * @testdox Returns mode and the request wallet when the PM ID is missing.
	 */
	public function test_returns_mode_only_when_pm_id_missing(): void {
		\WC_Payments::set_live( false );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'express_payment_type' => 'google_pay' )
		);

		$array = $result->to_array();
		$this->assertSame( PaymentMode::Test->value, $array['transaction_mode'] );
		$this->assertNull( $array['payment_type'] );
		$this->assertSame( 'google_pay', $array['instrument']['wallet'] );
	}

	/**
	 * @testdox Returns mode and the request wallet when the API client is null.
	 */
	public function test_returns_mode_only_when_api_client_null(): void {
		\WC_Payments::set_live( false );

		\WC_Payments::set_api_client( null );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array(
				'wcpay-payment-method' => 'pm_123',
				'express_payment_type' => 'google_pay',
			)
		);

		$array = $result->to_array();
		$this->assertSame( PaymentMode::Test->value, $array['transaction_mode'] );
		$this->assertNull( $array['payment_type'] );
		$this->assertSame( 'google_pay', $array['instrument']['wallet'] );
	}

	/**
	 * @testdox Returns mode and the request wallet when the API throws an exception.
	 */
	public function test_returns_mode_only_when_api_throws(): void {
		\WC_Payments::set_live( true );

		$this->mock_api_throws( new \RuntimeException( 'Connection failed' ) );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array(
				'wcpay-payment-method' => 'pm_123',
				'express_payment_type' => 'google_pay',
			)
		);

		$array = $result->to_array();
		$this->assertSame( PaymentMode::Live->value, $array['transaction_mode'] );
		$this->assertNull( $array['payment_type'] );
		$this->assertSame( 'google_pay', $array['instrument']['wallet'] );
	}

	/**
	 * @testdox Returns mode and the request wallet when the API response is invalid.
	 */
	public function test_returns_mode_only_when_response_invalid(): void {
		$this->mock_api_response(
			array( 'id' => 'pm_123' )
		);

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array(
				'wcpay-payment-method' => 'pm_123',
				'express_payment_type' => 'google_pay',
			)
		);

		$array = $result->to_array();
		$this->assertNull( $array['payment_type'] );
		$this->assertSame( 'google_pay', $array['instrument']['wallet'] );
	}

	/**
	 * @testdox Augments pre-resolved data on API error.
	 */
	public function test_augments_preresolved_on_api_error(): void {
		\WC_Payments::set_live( false );

		$this->mock_api_throws( new \RuntimeException( 'API error' ) );

		$instrument = PaymentInstrumentData::from_array(
			array(
				'brand' => 'visa',
				'last4' => '4242',
			)
		);
		$resolved   = new PaymentMethodData( 'woocommerce_payments', 'card', true, $instrument );

		$result = $this->resolve(
			$resolved,
			array( 'wcpay-payment-method' => 'pm_123' )
		);

		$this->assertNotSame( $resolved, $result );
		$array = $result->to_array();
		$this->assertSame( PaymentMode::Test->value, $array['transaction_mode'] );
		$this->assertSame( 'card', $array['payment_type'] );
		$this->assertTrue( $array['is_saved_payment_method'] );
		$this->assertSame( 'visa', $array['instrument']['brand'] );
		$this->assertSame( '4242', $array['instrument']['last4'] );
	}

	// --- PM ID extraction ---

	/**
	 * @testdox Extracts PM ID from SEPA-specific key.
	 */
	public function test_extracts_from_sepa_key(): void {
		$this->mock_api_response(
			array(
				'type'       => 'sepa_debit',
				'sepa_debit' => array(
					'country'     => 'NL',
					'fingerprint' => 'fp_sepa_nl',
					'last4'       => '9999',
				),
			)
		);

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'wcpay-payment-method-sepa' => 'pm_sepa_alt_123' )
		);

		$array = $result->to_array();
		$this->assertSame( 'sepa_debit', $array['payment_type'] );
		$this->assertSame( '9999', $array['instrument']['last4'] );
	}

	// --- Verification checks ---

	/**
	 * @testdox Maps Stripe check values to normalized constants via CHECK_MAP.
	 */
	public function test_maps_check_values_via_check_map(): void {
		$response                   = $this->create_card_response();
		$response['card']['checks'] = array(
			'cvc_check'                 => 'pass',
			'address_line1_check'       => 'fail',
			'address_postal_code_check' => 'unavailable',
		);

		$this->mock_api_response( $response );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'wcpay-payment-method' => 'pm_card_123' )
		);

		$instrument = $result->to_array()['instrument'];
		$this->assertSame( CheckResult::Pass->value, $instrument['cvc_check'] );
		$this->assertSame( CheckResult::Fail->value, $instrument['avs_address_check'] );
		$this->assertSame( CheckResult::Unavailable->value, $instrument['avs_postcode_check'] );
	}

	/**
	 * @testdox Treats null checks hash as empty (no PHP warning, all checks null).
	 */
	public function test_handles_null_checks_hash(): void {
		$response                   = $this->create_card_response();
		$response['card']['checks'] = null;

		$this->mock_api_response( $response );

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'wcpay-payment-method' => 'pm_card_123' )
		);

		$instrument = $result->to_array()['instrument'];
		$this->assertNull( $instrument['cvc_check'] );
		$this->assertNull( $instrument['avs_address_check'] );
		$this->assertNull( $instrument['avs_postcode_check'] );
	}

	// --- bank_code fallback chain ---

	/**
	 * @testdox Resolves bank_code from routing_number (US bank fallback).
	 */
	public function test_resolves_bank_code_from_routing_number(): void {
		$this->mock_api_response(
			array(
				'type'            => 'us_bank_account',
				'us_bank_account' => array(
					'routing_number' => '110000000',
					'fingerprint'    => 'fp_us_routing',
					'last4'          => '2222',
				),
			)
		);

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'wcpay-payment-method' => 'pm_us_routing' )
		);

		$this->assertSame( '110000000', $result->to_array()['instrument']['bank_code'] );
	}

	/**
	 * @testdox Resolves bank_code from bic (iDEAL fallback).
	 */
	public function test_resolves_bank_code_from_bic(): void {
		$this->mock_api_response(
			array(
				'type'  => 'ideal',
				'ideal' => array(
					'bic'  => 'INGBNL2A',
					'bank' => 'ing',
				),
			)
		);

		$result = $this->resolve(
			new PaymentMethodData( 'woocommerce_payments' ),
			array( 'wcpay-payment-method' => 'pm_ideal_bic' )
		);

		$this->assertSame( 'INGBNL2A', $result->to_array()['instrument']['bank_code'] );
	}

	/**
	 * @testdox Resolves the payment method that a posted setup intent holds on an add-payment-method form post.
	 */
	public function test_resolves_setup_intent_payment_method(): void {
		Get_Setup_Intention::set_mock_setup_intent( 'seti_123', 'pm_saved' );
		$this->mock_api_response_for( 'pm_saved', $this->create_card_response() );

		$array = $this->resolve_during_hook(
			'woocommerce_add_payment_method_form_is_valid',
			array(
				'wcpay-payment-method' => 'pm_posted',
				'wcpay-setup-intent'   => 'seti_123',
			)
		)->to_array();

		$this->assertSame( array( 'seti_123' ), Get_Setup_Intention::get_sent() );
		$this->assertSame( 'card', $array['payment_type'] );
		$this->assertSame( '4242', $array['instrument']['last4'] );
	}

	/**
	 * @testdox Ignores a posted setup intent outside an add-payment-method form post.
	 * @dataProvider requests_other_than_add_payment_method_form_provider
	 *
	 * @param ?string $hook The hook that the request resolves the payment data in, or null for none.
	 */
	public function test_ignores_setup_intent_outside_add_payment_method_form( ?string $hook ): void {
		Get_Setup_Intention::set_mock_setup_intent( 'seti_123', 'pm_saved' );
		$this->mock_api_response_for( 'pm_posted', $this->create_card_response() );

		$array = $this->resolve_during_hook(
			$hook,
			array(
				'wcpay-payment-method' => 'pm_posted',
				'wcpay-setup-intent'   => 'seti_123',
			)
		)->to_array();

		$this->assertSame( array(), Get_Setup_Intention::get_sent() );
		$this->assertSame( '4242', $array['instrument']['last4'] );
	}

	/**
	 * Requests in which WooPayments does not save the payment method of a posted setup intent.
	 *
	 * @return array<string, array{?string}>
	 */
	public function requests_other_than_add_payment_method_form_provider(): array {
		return array(
			'WooPayments setup intent creation' => array( 'wcpay_create_and_confirm_setup_intention_request' ),
			'shortcode checkout'                => array( 'woocommerce_after_checkout_validation' ),
			'pay for order'                     => array( 'woocommerce_before_pay_action' ),
			'no hook'                           => array( null ),
		);
	}

	/**
	 * @testdox Resolves the posted payment method when the setup intent cannot be read or holds none.
	 * @dataProvider unreadable_setup_intent_provider
	 *
	 * @param mixed $setup_intent_id Posted setup intent ID.
	 * @param mixed $setup_intent    WooPayments response for the setup intent; a string or null is the payment method ID it holds.
	 */
	public function test_resolves_posted_payment_method_without_setup_intent_payment_method( $setup_intent_id, $setup_intent ): void {
		if ( null === $setup_intent || is_string( $setup_intent ) ) {
			Get_Setup_Intention::set_mock_setup_intent( 'seti_123', $setup_intent );
		} else {
			Get_Setup_Intention::set_mock_response( 'seti_123', $setup_intent );
		}
		$this->mock_api_response_for( 'pm_posted', $this->create_card_response() );

		$array = $this->resolve_during_hook(
			'woocommerce_add_payment_method_form_is_valid',
			array(
				'wcpay-payment-method' => 'pm_posted',
				'wcpay-setup-intent'   => $setup_intent_id,
			)
		)->to_array();

		$this->assertSame( '4242', $array['instrument']['last4'] );
	}

	/**
	 * Setup intents, or responses without one, that give no payment method.
	 *
	 * @return array<string, array{mixed, mixed}>
	 */
	public function unreadable_setup_intent_provider(): array {
		return array(
			'no payment method'    => array( 'seti_123', null ),
			'empty payment method' => array( 'seti_123', '' ),
			'unexpected response'  => array( 'seti_123', array( 'payment_method' => 'pm_saved' ) ),
			'empty setup intent'   => array( '', 'pm_saved' ),
			'invalid setup intent' => array( array( 'seti_123' ), 'pm_saved' ),
		);
	}

	/**
	 * @testdox Resolves the posted payment method, and logs the failure, when reading the setup intent throws.
	 */
	public function test_resolves_posted_payment_method_when_reading_setup_intent_throws(): void {
		Get_Setup_Intention::set_mock_response( 'seti_123', new \RuntimeException( 'WooPayments unavailable' ) );
		$this->mock_api_response_for( 'pm_posted', $this->create_card_response() );

		$array = $this->resolve_during_hook(
			'woocommerce_add_payment_method_form_is_valid',
			array(
				'wcpay-payment-method' => 'pm_posted',
				'wcpay-setup-intent'   => 'seti_123',
			)
		)->to_array();

		$this->assertSame( '4242', $array['instrument']['last4'] );
		$this->assertLogged(
			'warning',
			'Reading the WooPayments setup intent failed; resolving the posted payment method',
			array( 'exception_class' => \RuntimeException::class )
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
	 * Resolve WooPayments payment data while a hook runs, as the request that applies it does.
	 *
	 * @param ?string $hook                    The hook to resolve in, or null to resolve outside any hook.
	 * @param array   $checkout_payment_fields Flat key-value map of checkout payment fields.
	 * @return PaymentMethodData
	 */
	private function resolve_during_hook( ?string $hook, array $checkout_payment_fields ): PaymentMethodData {
		$resolve = fn() => $this->resolve( new PaymentMethodData( 'woocommerce_payments' ), $checkout_payment_fields );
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
	 * Set the mocked API response for one payment method ID; other IDs fail the test.
	 *
	 * @param string $payment_method_id The payment method ID that must be looked up.
	 * @param array  $response          API response.
	 */
	private function mock_api_response_for( string $payment_method_id, array $response ): void {
		$mock = $this->createMock( \WC_Payments_API_Client::class );
		$mock->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( $payment_method_id )
			->willReturn( $response );
		\WC_Payments::set_api_client( $mock );
	}

	/**
	 * Set the mocked API response.
	 *
	 * @param array $response API response.
	 */
	private function mock_api_response( array $response ): void {
		$mock = $this->createMock( \WC_Payments_API_Client::class );
		$mock->method( 'get_payment_method' )->willReturn( $response );
		\WC_Payments::set_api_client( $mock );
	}

	/**
	 * Provide the mock_api_throws() test stub.
	 *
	 * @param \Throwable $exception Test value.
	 */
	private function mock_api_throws( \Throwable $exception ): void {
		$mock = $this->createMock( \WC_Payments_API_Client::class );
		$mock->method( 'get_payment_method' )->willThrowException( $exception );
		\WC_Payments::set_api_client( $mock );
	}

	/**
	 * Provide the create_card_response() test stub.
	 */
	private function create_card_response(): array {
		return array(
			'type'            => 'card',
			'card'            => array(
				'brand'       => 'visa',
				'funding'     => 'credit',
				'last4'       => '4242',
				'fingerprint' => 'fp_wcpay123',
				'country'     => 'US',
				'exp_month'   => 12,
				'exp_year'    => 2025,
				'iin'         => '424242',
				'checks'      => array(
					'cvc_check'                 => 'pass',
					'address_line1_check'       => 'fail',
					'address_postal_code_check' => 'unchecked',
				),
			),
			'billing_details' => array(
				'address' => array( 'postal_code' => '10001' ),
			),
		);
	}
}
