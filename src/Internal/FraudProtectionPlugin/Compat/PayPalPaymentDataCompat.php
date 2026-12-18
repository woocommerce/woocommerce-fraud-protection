<?php
/**
 * PayPalPaymentDataCompat class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat;

use Automattic\WooCommerce\FraudProtection\GatewayPaymentData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentInstrumentData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentMethodData;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentMode;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the PayPal Payments merchant identifier and transaction mode into PaymentMethodData.
 *
 * Registers through {@see GatewayPaymentData} as PayPal Payments itself would, for every
 * `ppcp-*` gateway, and resolves saved wallet data and the PayPal merchant identifier and
 * transaction mode. GatewayPaymentData stands it aside once PayPal Payments registers its own
 * resolver, or the attempt's gateway or the main gateway declares `fraud_protection_payment_data`.
 */
class PayPalPaymentDataCompat {

	/**
	 * Pattern of the IDs of all PayPal Payments gateways, such as `ppcp-gateway` and `ppcp-credit-card-gateway`.
	 *
	 * @var string
	 */
	private const GATEWAY_ID_PATTERN = 'ppcp-*';

	/**
	 * Main PayPal Payments gateway ID, whose declaration covers the whole family.
	 *
	 * @var string
	 */
	private const MAIN_GATEWAY_ID = 'ppcp-gateway';

	/**
	 * Namespace of the PayPal Payments plugin's code, its gateways included.
	 *
	 * @var string
	 */
	private const PLUGIN_NAMESPACE = 'WooCommerce\PayPalCommerce';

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
	 * Wallet names resolved from dedicated PayPal Payments gateways.
	 *
	 * @var array<string, string>
	 */
	private const GATEWAY_WALLET_MAP = array(
		'ppcp-applepay'  => 'apple_pay',
		'ppcp-googlepay' => 'google_pay',
	);

	/**
	 * Wallet names accepted from PayPal create-order data.
	 *
	 * @var array<string, string>
	 */
	private const FUNDING_SOURCE_WALLET_MAP = array(
		'paypal'    => 'paypal',
		'venmo'     => 'venmo',
		'apple_pay' => 'apple_pay',
		'googlepay' => 'google_pay',
	);

	/**
	 * Register the resolver for the PayPal Payments gateways.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->gateway_payment_data->register_compatibility_resolver( self::GATEWAY_ID_PATTERN, array( $this, 'resolve' ), self::MAIN_GATEWAY_ID );
	}

	/**
	 * Resolve the payment data of an attempt paid with a PayPal Payments gateway.
	 *
	 * @internal
	 *
	 * @param array             $checkout_payment_fields Flat key-value map of checkout payment fields.
	 * @param PaymentMethodData $resolved                Previously resolved data.
	 * @return PaymentMethodData Resolved data.
	 */
	public function resolve( array $checkout_payment_fields, PaymentMethodData $resolved ): PaymentMethodData {
		$transaction_mode    = $this->resolve_transaction_mode( $resolved->get_gateway() );
		$merchant_identifier = $this->resolve_merchant_identifier();
		$token               = $this->resolve_saved_token( $resolved->get_gateway(), $checkout_payment_fields );
		$existing_wallet     = $resolved->get_instrument_wallet();
		$token_wallet        = null;

		if ( null !== $token ) {
			$payment_type = null;
			$instrument   = null;
			$token_type   = $token->get_type();

			// Card tokens are resolved by PaymentDataResolver; this switch handles PayPal wallet tokens.
			switch ( is_string( $token_type ) ? strtolower( $token_type ) : '' ) {
				case 'paypal':
					$payment_type = 'paypal';
					$instrument   = $this->resolve_payer_email( $token );
					$token_wallet = 'paypal';
					break;
				case 'venmo':
					$payment_type = 'venmo';
					$instrument   = $this->resolve_payer_email( $token );
					$token_wallet = 'venmo';
					break;
				case 'applepay':
					$payment_type = 'card';
					$instrument   = PaymentInstrumentData::from_array( array( 'wallet' => 'apple_pay' ) );
					$token_wallet = 'apple_pay';
					break;
			}

			if ( null !== $payment_type ) {
				$resolved = new PaymentMethodData(
					$resolved->get_gateway(),
					$payment_type,
					true,
					$instrument
				);
			}
		}

		$gateway_wallet = self::GATEWAY_WALLET_MAP[ $resolved->get_gateway() ] ?? null;
		$funding_source = $checkout_payment_fields['funding_source'] ?? null;
		$request_wallet = is_string( $funding_source ) ? ( self::FUNDING_SOURCE_WALLET_MAP[ strtolower( $funding_source ) ] ?? null ) : null;
		$resolved       = $resolved->with_instrument_wallet_if_empty( $existing_wallet ?? $token_wallet ?? $gateway_wallet ?? $request_wallet );

		return $resolved
			->with_transaction_mode( $transaction_mode )
			->with_merchant_identifier( $merchant_identifier, 'account' );
	}

	/**
	 * Resolve a valid saved PayPal token selected for the active gateway.
	 *
	 * @param string               $gateway                  Active gateway ID.
	 * @param array<string, mixed> $checkout_payment_fields Flat key-value map of checkout payment fields.
	 * @return ?\WC_Payment_Token The token, if valid and owned by the current customer.
	 */
	private function resolve_saved_token( string $gateway, array $checkout_payment_fields ): ?\WC_Payment_Token {
		$token_value = $checkout_payment_fields[ 'wc-' . $gateway . '-payment-token' ] ?? null;

		if ( is_int( $token_value ) ) {
			$token_id = $token_value;
		} elseif ( is_string( $token_value ) && preg_match( '/^[1-9][0-9]*$/D', $token_value ) ) {
			$token_id = (int) $token_value;
		} else {
			return null;
		}

		if ( $token_id < 1 ) {
			return null;
		}

		try {
			$token = \WC_Payment_Tokens::get( $token_id );

			if ( ! $token instanceof \WC_Payment_Token
				|| $gateway !== $token->get_gateway_id()
				|| get_current_user_id() !== $token->get_user_id() ) {
				return null;
			}
		} catch ( \Throwable $e ) {
			return null;
		}

		return $token;
	}

	/**
	 * Resolve the payer email from a PayPal Payments wallet token.
	 *
	 * @param \WC_Payment_Token $token PayPal Payments wallet token.
	 * @return PaymentInstrumentData Instrument data, empty when the email is unavailable.
	 */
	private function resolve_payer_email( \WC_Payment_Token $token ): PaymentInstrumentData {
		if ( ! method_exists( $token, 'get_email' ) ) {
			return PaymentInstrumentData::empty();
		}

		try {
			$email = $token->get_email();

			return is_string( $email ) && is_email( $email )
				? PaymentInstrumentData::from_array( array( 'payer_email' => $email ) )
				: PaymentInstrumentData::empty();
		} catch ( \Throwable $e ) {
			return PaymentInstrumentData::empty();
		}
	}

	/**
	 * Resolve the PayPal merchant identifier.
	 *
	 * @return ?string The merchant identifier, if available.
	 */
	private function resolve_merchant_identifier(): ?string {
		if ( ! class_exists( '\WooCommerce\PayPalCommerce\PPCP' ) ) {
			return null;
		}

		try {
			$merchant_identifier = \WooCommerce\PayPalCommerce\PPCP::container()->get( 'api.merchant_id' );

			return is_string( $merchant_identifier ) && '' !== trim( $merchant_identifier )
				? trim( $merchant_identifier )
				: null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Resolve the PayPal transaction mode.
	 *
	 * Uses the PayPal Payments ConnectionState API when available, which is the
	 * same method PayPal uses internally to select API endpoints (sandbox vs
	 * production). Falls back to PaymentMode::Unknown when the gateway is unavailable
	 * or the merchant is not connected. That mode is the PayPal Payments plugin's
	 * global one, so it's reported only for the plugin's own gateways: another
	 * plugin's gateway can also have a `ppcp-*` ID, and the mode must not lift
	 * automatic blocking for its payments.
	 *
	 * @param string $gateway_id The attempt's gateway ID.
	 * @return PaymentMode The transaction mode (Unknown if the gateway is unavailable or not PayPal Payments' own).
	 */
	private function resolve_transaction_mode( string $gateway_id ): PaymentMode {
		if ( ! class_exists( '\WooCommerce\PayPalCommerce\PPCP' ) || ! RegisteredGateway::is_in_namespace( $gateway_id, self::PLUGIN_NAMESPACE ) ) {
			return PaymentMode::Unknown;
		}

		try {
			$connection_state = \WooCommerce\PayPalCommerce\PPCP::container()->get( 'settings.connection-state' );

			if ( $connection_state->is_production() ) {
				return PaymentMode::Live;
			}

			// Not production: either sandbox (test) or not connected (unknown).
			return $connection_state->is_sandbox() ? PaymentMode::Test : PaymentMode::Unknown;
		} catch ( \Throwable $e ) {
			return PaymentMode::Unknown;
		}
	}
}
