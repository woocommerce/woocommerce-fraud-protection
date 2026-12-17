<?php
/**
 * WooPaymentsPaymentDataCompat class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat;

use Automattic\WooCommerce\FraudProtection\GatewayPaymentData;
use Automattic\WooCommerce\FraudProtection\Schemas\CheckResult;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentInstrumentData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentMethodData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentMode;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\FraudProtectionController;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves WooPayments payment data into structured PaymentMethodData.
 *
 * Registers through {@see GatewayPaymentData} as WooPayments itself would, for the main
 * gateway ('woocommerce_payments') and every APM gateway ('woocommerce_payments_*').
 * When WooPay is disabled, resolves full
 * payment details (card data, bank data, payment type) via the
 * WooPayments API. When WooPay is enabled, only transaction mode and the
 * merchant identifier are resolved because pm_ IDs are platform-scoped and unresolvable.
 * On an add-payment-method form post, the details are those of the payment
 * method that the posted setup intent holds. GatewayPaymentData stands it
 * aside once WooPayments registers its own resolver, or the attempt's gateway
 * or the main gateway declares `fraud_protection_payment_data`.
 */
class WooPaymentsPaymentDataCompat {

	use WooPaymentsSetupIntentReaderTrait;

	/**
	 * Main WooPayments gateway ID.
	 *
	 * @var string
	 */
	private const GATEWAY_ID = 'woocommerce_payments';

	/**
	 * Patterns of the WooPayments gateway IDs: the main gateway and one gateway per APM, such as `woocommerce_payments_bancontact`.
	 *
	 * @var string[]
	 */
	private const GATEWAY_ID_PATTERNS = array( self::GATEWAY_ID, self::GATEWAY_ID . '_*' );

	/**
	 * Class of the WooPayments plugin's own gateways: the main gateway and the per payment method gateways.
	 *
	 * @var string
	 */
	private const WOOPAYMENTS_GATEWAY_CLASS = 'WC_Payment_Gateway_WCPay';

	/**
	 * Add-payment-method form field with the setup intent ID.
	 *
	 * @var string
	 */
	private const SETUP_INTENT_FIELD = 'wcpay-setup-intent';

	/**
	 * Filter applied by WooCommerce before the gateway saves an add-payment-method form post.
	 *
	 * @var string
	 */
	private const ADD_PAYMENT_METHOD_FORM_FILTER = 'woocommerce_add_payment_method_form_is_valid';

	/**
	 * Gateway payment data service.
	 *
	 * @var GatewayPaymentData
	 */
	private GatewayPaymentData $gateway_payment_data;

	/**
	 * Initialize with dependencies.
	 *
	 * @internal
	 *
	 * @param GatewayPaymentData $gateway_payment_data Gateway payment data service.
	 */
	final public function init( GatewayPaymentData $gateway_payment_data ): void {
		$this->gateway_payment_data = $gateway_payment_data;
	}

	/**
	 * Wallet names accepted from WooPayments request and provider data.
	 *
	 * @var array<string, string>
	 */
	private const WALLET_MAP = array(
		'apple_pay'  => 'apple_pay',
		'google_pay' => 'google_pay',
		'amazon_pay' => 'amazon_pay',
		'paypal'     => 'paypal',
		'link'       => 'link',
		'cashapp'    => 'cash_app_pay',
		'alipay'     => 'alipay',
		'grabpay'    => 'grabpay',
		'wechat_pay' => 'wechat_pay',
	);

	/**
	 * Map Stripe verification check values to normalized CheckResult cases.
	 *
	 * @var array<string, CheckResult>
	 */
	private const CHECK_MAP = array(
		'pass'        => CheckResult::Pass,
		'fail'        => CheckResult::Fail,
		'unavailable' => CheckResult::Unavailable,
		'unchecked'   => CheckResult::Unchecked,
	);

	/**
	 * Register the resolver for the WooPayments gateways.
	 *
	 * @return void
	 */
	public function register(): void {
		foreach ( self::GATEWAY_ID_PATTERNS as $pattern ) {
			$this->gateway_payment_data->register_compatibility_resolver( $pattern, array( $this, 'resolve' ), self::GATEWAY_ID );
		}
	}

	/**
	 * Resolve the payment data of an attempt paid with a WooPayments gateway.
	 *
	 * @internal
	 *
	 * @param array             $checkout_payment_fields Flat key-value map of checkout payment fields.
	 * @param PaymentMethodData $resolved                Previously resolved data.
	 * @return PaymentMethodData Resolved data.
	 */
	public function resolve( array $checkout_payment_fields, PaymentMethodData $resolved ): PaymentMethodData {
		$request_wallet = $this->normalize_wallet( $checkout_payment_fields['express_payment_type'] ?? null );

		if ( ! class_exists( '\WC_Payments' ) ) {
			return $resolved->with_instrument_wallet_if_empty( $request_wallet );
		}

		$transaction_mode    = $this->resolve_transaction_mode( $resolved->get_gateway() );
		$merchant_identifier = $this->resolve_merchant_identifier();
		$resolved            = $resolved
			->with_transaction_mode( $transaction_mode )
			->with_merchant_identifier( $merchant_identifier, 'account' );

		if ( $this->is_authenticated_woopay_request() ) {
			return $resolved->with_instrument_wallet( 'woopay' );
		}

		// When WooPay is enabled, pm_ IDs are platform-scoped and cannot be
		// resolved through the connected account API. Resolve mode and merchant identifier.
		if ( $this->is_woopay_enabled() ) {
			return $resolved->with_instrument_wallet_if_empty( $request_wallet );
		}

		$token_key   = 'wc-' . $resolved->get_gateway() . '-payment-token';
		$token_value = $checkout_payment_fields[ $token_key ] ?? '';
		$is_saved    = ! empty( $token_value ) && 'new' !== $token_value;

		$pm_id = $this->resolve_setup_intent_payment_method_id( $checkout_payment_fields )
			?? $this->extract_payment_method_id( $checkout_payment_fields );

		// For saved payment methods the checkout sends a WC token ID but no
		// wcpay-payment-method key. Resolve the Stripe pm_ ID from the token
		// so we can call the API for full instrument data.
		if ( empty( $pm_id ) && $is_saved ) {
			$pm_id = $this->resolve_pm_id_from_token( (int) $token_value );
		}

		if ( empty( $pm_id ) ) {
			return $resolved->with_instrument_wallet_if_empty( $request_wallet );
		}

		$api_client = \WC_Payments::get_payments_api_client();
		if ( null === $api_client ) {
			return $resolved->with_instrument_wallet_if_empty( $request_wallet );
		}

		try {
			$pm_details = $api_client->get_payment_method( $pm_id );
		} catch ( \Throwable $e ) {
			// This is the one deliberate Internal dependency this compat layer keeps.
			// FraudProtectionController::log() is used on purpose (rather than
			// wc_get_logger()) so the entry stays in the monitored `woo-fraud-protection`
			// log stream with the session-identity prefix and this PR remains
			// behavior-neutral. The extraction into the WooPayments repo will rewrite
			// this single line to that gateway's own logger.
			FraudProtectionController::log(
				'warning',
				sprintf(
					'WooPaymentsPaymentDataCompat: Failed to resolve payment method %s — %s',
					sanitize_text_field( $pm_id ),
					$e->getMessage()
				)
			);
			return $resolved->with_instrument_wallet_if_empty( $request_wallet );
		}

		if ( ! isset( $pm_details['type'] ) ) {
			return $resolved->with_instrument_wallet_if_empty( $request_wallet );
		}

		$type            = $pm_details['type'];
		$instrument      = $this->build_instrument( $type, $pm_details );
		$result          = new PaymentMethodData(
			$resolved->get_gateway(),
			$type,
			$is_saved,
			$instrument,
			$transaction_mode,
			$merchant_identifier,
			'account'
		);
		$existing_wallet = $resolved->get_instrument_wallet();

		if ( null !== $existing_wallet ) {
			return $result->with_instrument_wallet( $existing_wallet );
		}

		$provider_type_wallet = $this->normalize_wallet( $type );

		return $result->with_instrument_wallet_if_empty( $provider_type_wallet ?? $request_wallet );
	}

	/**
	 * Resolve the payment method ID of the posted WooPayments setup intent.
	 *
	 * On My Account > Add payment method, WooPayments saves the payment method
	 * of the posted setup intent instead of the posted payment method ID, and
	 * the browser can change it after the setup intent request.
	 *
	 * WooPayments reads the setup intent only on that form post, right after
	 * WooCommerce applies `woocommerce_add_payment_method_form_is_valid`. In any
	 * other request, a posted setup intent is ignored.
	 *
	 * @param array $checkout_payment_fields Flat key-value map of checkout payment fields.
	 * @return ?string The payment method ID, or null when no setup intent applies or it cannot be read.
	 */
	private function resolve_setup_intent_payment_method_id( array $checkout_payment_fields ): ?string {
		if ( ! doing_filter( self::ADD_PAYMENT_METHOD_FORM_FILTER ) ) {
			return null;
		}

		$setup_intent_id = $checkout_payment_fields[ self::SETUP_INTENT_FIELD ] ?? null;
		if ( ! is_string( $setup_intent_id ) ) {
			return null;
		}

		try {
			return $this->get_setup_intent_payment_method_id( $setup_intent_id );
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Reading the WooPayments setup intent failed; resolving the posted payment method',
				array(
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				)
			);

			return null;
		}
	}

	/**
	 * Check whether WooPayments authenticated the current request as WooPay.
	 *
	 * @return bool
	 */
	private function is_authenticated_woopay_request(): bool {
		$proof_callback = array( '\WCPay\WooPay\WooPay_Session', 'is_request_vouched_by_woopay' );

		if ( is_callable( $proof_callback ) ) {
			try {
				return true === $proof_callback();
			} catch ( \Throwable $e ) {
				return false;
			}
		}

		try {
			/**
			 * Filters whether WooPayments authenticated the current request as WooPay.
			 *
			 * @param bool $is_woopay_request Whether the request is authenticated as WooPay.
			 */
			return true === apply_filters( 'wcpay_is_woopay_store_api_request', false );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Normalize a supported WooPayments wallet value.
	 *
	 * @param mixed $wallet Raw wallet value.
	 * @return ?string Normalized wallet value.
	 */
	private function normalize_wallet( $wallet ): ?string {
		return is_string( $wallet ) ? ( self::WALLET_MAP[ strtolower( $wallet ) ] ?? null ) : null;
	}

	/**
	 * Resolve the WooPayments Stripe account identifier.
	 *
	 * @return ?string The account identifier, if available.
	 */
	private function resolve_merchant_identifier(): ?string {
		try {
			$account_service = \WC_Payments::get_account_service();
			$identifier      = $account_service->get_stripe_account_id();

			if ( is_string( $identifier ) && '' !== trim( $identifier ) ) {
				return trim( $identifier );
			}

			if ( null !== $identifier || ! function_exists( 'wp_doing_ajax' ) || ! wp_doing_ajax() ) {
				return null;
			}

			$account_data = $account_service->refresh_account_data();
			$identifier   = is_array( $account_data ) ? ( $account_data['account_id'] ?? null ) : null;

			return is_string( $identifier ) && '' !== trim( $identifier ) ? trim( $identifier ) : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Build a PaymentInstrumentData from the API response.
	 *
	 * Indexes into the Stripe PaymentMethod response (as array, via the
	 * WooPayments API proxy) using $pm_details[$type] — the Stripe API always
	 * includes a key matching the type value containing the type-specific hash.
	 * Extracts all applicable fields and returns null if none are populated
	 * (e.g. BNPL types with empty hashes).
	 *
	 * @param string $type       Payment type from the API response.
	 * @param array  $pm_details Full API response.
	 * @return PaymentInstrumentData Instrument data (empty when no fields populated).
	 */
	private function build_instrument( string $type, array $pm_details ): PaymentInstrumentData {
		$type_data = $pm_details[ $type ] ?? array();

		if ( ! is_array( $type_data ) ) {
			return PaymentInstrumentData::empty();
		}

		$brand       = $type_data['brand'] ?? null;
		$funding     = $type_data['funding'] ?? null;
		$last4       = $type_data['last4'] ?? null;
		$fingerprint = $type_data['fingerprint'] ?? null;
		$country     = $type_data['country'] ?? null;
		$exp_month   = isset( $type_data['exp_month'] ) ? (int) $type_data['exp_month'] : null;
		$exp_year    = isset( $type_data['exp_year'] ) ? (int) $type_data['exp_year'] : null;
		$postcode    = $pm_details['billing_details']['address']['postal_code'] ?? null;
		$wallet      = is_array( $type_data['wallet'] ?? null ) ? ( $type_data['wallet']['type'] ?? null ) : null;

		// Stripe uses 'bank_code' for SEPA, 'bsb_number' for BECS,
		// 'routing_number' for US bank, and 'bic' for iDEAL/Bancontact.
		$bank_code = $type_data['bank_code']
			?? $type_data['bsb_number']
			?? $type_data['routing_number']
			?? $type_data['bic']
			?? null;

		// 'iin' (BIN) is undocumented but present in Stripe PaymentMethod responses.
		$bin                = $type_data['iin'] ?? null;
		$checks             = is_array( $type_data['checks'] ?? null ) ? $type_data['checks'] : array();
		$cvc_check          = self::CHECK_MAP[ $checks['cvc_check'] ?? '' ] ?? null;
		$avs_address_check  = self::CHECK_MAP[ $checks['address_line1_check'] ?? '' ] ?? null;
		$avs_postcode_check = self::CHECK_MAP[ $checks['address_postal_code_check'] ?? '' ] ?? null;

		$instrument = PaymentInstrumentData::from_array(
			array(
				'brand'              => $brand,
				'funding'            => $funding,
				'last4'              => $last4,
				'fingerprint'        => $fingerprint,
				'country'            => $country,
				'exp_month'          => $exp_month,
				'exp_year'           => $exp_year,
				'billing_postcode'   => $postcode,
				'wallet'             => $wallet,
				'bank_code'          => $bank_code,
				'bin'                => $bin,
				'cvc_check'          => $cvc_check,
				'avs_address_check'  => $avs_address_check,
				'avs_postcode_check' => $avs_postcode_check,
			)
		);

		return $instrument;
	}

	/**
	 * Resolve the WooPayments transaction mode.
	 *
	 * Uses the WooPayments Mode API when available, which is the same method
	 * WooPayments uses to select API keys and store mode in order metadata.
	 * This also covers dev mode, onboarding test mode, and filter overrides.
	 * That mode is the WooPayments plugin's global one, so it's reported only for
	 * the plugin's own gateways: another plugin's gateway can also have a
	 * `woocommerce_payments_*` ID, and the mode must not lift automatic blocking
	 * for its payments.
	 *
	 * @param string $gateway_id The attempt's gateway ID.
	 * @return PaymentMode The transaction mode (Unknown if the gateway is unavailable or not WooPayments' own).
	 */
	private function resolve_transaction_mode( string $gateway_id ): PaymentMode {
		if ( ! class_exists( '\WC_Payments' ) || ! RegisteredGateway::is_instance_of( $gateway_id, array( self::WOOPAYMENTS_GATEWAY_CLASS ) ) ) {
			return PaymentMode::Unknown;
		}

		try {
			$mode = \WC_Payments::mode();

			if ( null === $mode ) {
				return PaymentMode::Unknown;
			}

			return $mode->is_live() ? PaymentMode::Live : PaymentMode::Test;
		} catch ( \Throwable $e ) {
			return PaymentMode::Unknown;
		}
	}

	/**
	 * Resolve a Stripe pm_ ID from a WC payment token.
	 *
	 * For saved payment methods, WooPayments sends only a WC token ID in the
	 * checkout payload with no wcpay-payment-method key.
	 *
	 * @param int $token_id WC payment token ID.
	 * @return string Stripe payment method ID, or empty string.
	 */
	private function resolve_pm_id_from_token( int $token_id ): string {
		$wc_token = \WC_Payment_Tokens::get( $token_id );

		if ( ! $wc_token ) {
			return '';
		}

		if ( $wc_token->get_user_id() !== get_current_user_id() ) {
			return '';
		}

		if ( ! $this->is_woopayments_gateway( $wc_token->get_gateway_id() ) ) {
			return '';
		}

		$token = $wc_token->get_token();

		return $token ? $token : '';
	}

	/**
	 * Check if WooPay is enabled via the WooPayments Features API.
	 *
	 * When WooPay is enabled, Stripe.js uses the platform Stripe account and
	 * pm_ IDs are platform-scoped, making them unresolvable through the
	 * connected account API.
	 *
	 * @return bool
	 */
	private function is_woopay_enabled(): bool {
		if ( ! class_exists( '\WC_Payments_Features' ) ) {
			return false;
		}

		try {
			return \WC_Payments_Features::is_woopay_enabled();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Extract the payment method ID from checkout payment fields.
	 *
	 * Checks the standard WooPayments key and the SEPA-specific key.
	 * Confirmation tokens (wcpay-confirmation-token) are intentionally not
	 * extracted — they cannot be resolved as payment methods.
	 *
	 * @param array $checkout_payment_fields Flat key-value map of checkout payment fields.
	 * @return string Payment method ID, or empty string if not found.
	 */
	private function extract_payment_method_id( array $checkout_payment_fields ): string {
		return $checkout_payment_fields['wcpay-payment-method'] ?? ( $checkout_payment_fields['wcpay-payment-method-sepa'] ?? '' );
	}

	/**
	 * Check if the payment method belongs to WooPayments.
	 *
	 * Matches 'woocommerce_payments' and 'woocommerce_payments_*'
	 * (e.g. woocommerce_payments_bancontact).
	 *
	 * @param string $payment_method The gateway ID.
	 * @return bool
	 */
	private function is_woopayments_gateway( string $payment_method ): bool {
		return self::GATEWAY_ID === $payment_method
			|| str_starts_with( $payment_method, self::GATEWAY_ID . '_' );
	}
}
