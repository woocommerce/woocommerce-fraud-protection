<?php
/**
 * PayPalCompat class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat;

use Automattic\WooCommerce\FraudProtection\BlockedSessionMessage;
use Automattic\WooCommerce\FraudProtection\FraudProtectionFeature;
use Automattic\WooCommerce\FraudProtection\GatewayRequestVerifier;
use Automattic\WooCommerce\FraudProtection\MessageContext;
use Automattic\WooCommerce\FraudProtection\SessionVerifier;
use Automattic\WooCommerce\FraudProtection\SessionIdNormalizer;
use Automattic\WooCommerce\FraudProtection\VerifiedRequest;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\FraudProtectionController;
use WooCommerce\PayPalCommerce\PPCP;

defined( 'ABSPATH' ) || exit;

/**
 * Integrates Blackbox fraud protection into PayPal Payments express checkout flows.
 *
 * Verifies protected PayPal requests and blocks their transport when required.
 *
 * Create-order and vault-order requests are verified through {@see GatewayRequestVerifier},
 * as PayPal Payments itself would: the decision is kept with the ID of the PayPal order that
 * the request creates, and a compatibility reference reader lets the checkout, Pay for order or
 * Subscriptions change-payment-method submission that completes that PayPal order reuse it. When
 * PayPal Payments creates and pays the WooCommerce order itself, the session ID of that
 * decision is stored on the order.
 *
 * Setup-token requests are verified the same way. At checkout, PayPal Payments creates a setup
 * token only for a free trial, then exchanges it for a payment token, which it keeps in the
 * WooCommerce session for the checkout that completes the trial. The decision is kept with the
 * setup token, moved to the payment token when PayPal returns it, and reused by that checkout
 * when its gateway completes the trial with that payment token. PayPal Payments has no hooks for either token, so both are read from its PayPal API responses.
 *
 * Stands aside once the main PayPal gateway declares `fraud_protection_checkout`, except
 * for setup-token requests, which also need `fraud_protection_add_payment_method`.
 */
class PayPalCompat {

	/**
	 * Main PayPal Payments gateway ID, asked for the native-support declaration.
	 */
	public const MAIN_GATEWAY_ID = 'ppcp-gateway';

	/**
	 * PayPal Payments card gateway ID, which completes a free trial with a staged card.
	 */
	private const CARD_GATEWAY_ID = 'ppcp-credit-card-gateway';

	/**
	 * Create-order verification source.
	 */
	public const ORDER_CREATION_SOURCE = 'paypal_express_order_creation';

	/**
	 * Setup-token verification source.
	 */
	public const SETUP_TOKEN_CREATION_SOURCE = 'paypal_setup_token_creation';

	/**
	 * Vault-order verification source.
	 */
	public const VAULT_ORDER_CREATION_SOURCE = 'paypal_vault_order_creation';

	/**
	 * Prefix of the IDs of all PayPal Payments gateways.
	 */
	private const GATEWAY_ID_PREFIX = 'ppcp-';

	/**
	 * Pattern of the IDs of all PayPal Payments gateways, which share one kept decision.
	 */
	private const GATEWAY_ID_PATTERN = self::GATEWAY_ID_PREFIX . '*';

	/**
	 * Verification sources of the submissions that complete a PayPal order.
	 */
	private const ORDER_COMPLETION_SOURCES = array( 'shortcode_checkout', 'blocks_checkout', 'pay_for_order' );

	/**
	 * Verification sources of the checkouts that complete a free trial with a setup token's payment token.
	 */
	private const FREE_TRIAL_COMPLETION_SOURCES = array( 'shortcode_checkout', 'blocks_checkout' );

	/**
	 * Verification source of the Subscriptions change-payment-method submission, which completes a vault order too.
	 */
	private const CHANGE_PAYMENT_METHOD_SOURCE = 'subscriptions_change_payment';

	/**
	 * Native gateway support lookup.
	 *
	 * @var GatewayNativeSupport
	 */
	private GatewayNativeSupport $native_support;

	/**
	 * Blocked-session message generator.
	 *
	 * @var BlockedSessionMessage
	 */
	private BlockedSessionMessage $blocked_session_message;

	/**
	 * Session ID normalizer.
	 *
	 * @var SessionIdNormalizer
	 */
	private SessionIdNormalizer $session_id_normalizer;

	/**
	 * Gateway request verifier.
	 *
	 * @var GatewayRequestVerifier
	 */
	private GatewayRequestVerifier $gateway_request_verifier;

	/**
	 * The verification of this request's create-order or vault-order request, until PayPal creates its order.
	 *
	 * @var VerifiedRequest|null
	 */
	private ?VerifiedRequest $order_verification = null;

	/**
	 * The verification of this request's setup-token request, until PayPal creates its setup token.
	 *
	 * @var VerifiedRequest|null
	 */
	private ?VerifiedRequest $setup_token_verification = null;

	/**
	 * Initialize with dependencies.
	 *
	 * @internal
	 *
	 * @param BlockedSessionMessage  $blocked_session_message  The blocked-session message generator.
	 * @param SessionIdNormalizer    $session_id_normalizer    The session ID normalizer.
	 * @param GatewayNativeSupport   $native_support           Native gateway support lookup.
	 * @param GatewayRequestVerifier $gateway_request_verifier The gateway request verifier.
	 */
	final public function init(
		BlockedSessionMessage $blocked_session_message,
		SessionIdNormalizer $session_id_normalizer,
		GatewayNativeSupport $native_support,
		GatewayRequestVerifier $gateway_request_verifier
	): void {
		$this->blocked_session_message  = $blocked_session_message;
		$this->session_id_normalizer    = $session_id_normalizer;
		$this->native_support           = $native_support;
		$this->gateway_request_verifier = $gateway_request_verifier;
	}

	/**
	 * Get the features that must all be declared for PayPal Payments to handle requests of an origin itself.
	 *
	 * Order and vault-order requests belong to a purchase. Setup tokens are created both at
	 * checkout and when a payment method is saved, and the request does not reliably tell
	 * which, so this layer stands aside for them only when both features are declared.
	 *
	 * @param string $origin Verification source of the request.
	 * @return string[] The {@see FraudProtectionFeature} values.
	 */
	public static function get_features_for_origin( string $origin ): array {
		return self::SETUP_TOKEN_CREATION_SOURCE === $origin
			? array( FraudProtectionFeature::CHECKOUT, FraudProtectionFeature::ADD_PAYMENT_METHOD )
			: array( FraudProtectionFeature::CHECKOUT );
	}

	/**
	 * Check whether PayPal Payments verifies its own requests of the given origin.
	 *
	 * @param string $origin Verification source of the request.
	 * @return bool
	 */
	private function is_native( string $origin ): bool {
		foreach ( self::get_features_for_origin( $origin ) as $feature ) {
			if ( ! $this->native_support->declared( $feature, self::MAIN_GATEWAY_ID ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Register hooks for PayPal express fraud protection.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_paypal_payments_create_order_request_started', array( $this, 'verify_and_block_create_order' ) );
		add_action( 'woocommerce_paypal_payments_paypal_order_created', array( $this, 'associate_paypal_order_with_verification' ) );
		add_action( 'woocommerce_paypal_payments_woocommerce_order_created_from_cart', array( $this, 'persist_session_id_to_wc_order' ) );
		add_filter( 'ppcp_request_args', array( $this, 'verify_protected_paypal_request' ), 10, 2 );
		add_filter( 'http_response', array( $this, 'keep_setup_token_decision' ), 10, 3 );

		// No features: the reader checks the main gateway's declarations itself, as is_native() does,
		// because those decide whether this class verified the request whose decision is kept.
		$this->gateway_request_verifier->register_compatibility_reference_reader(
			self::GATEWAY_ID_PATTERN,
			array(),
			array( $this, 'read_reference' )
		);
		// The checkout that completes a free trial uses up its setup-token decision, even when an earlier
		// callback decides that checkout.
		$this->gateway_request_verifier->register_compatibility_source_used_up_by_earlier_decisions( self::SETUP_TOKEN_CREATION_SOURCE );
	}

	/**
	 * Verify the session and block the PayPal CreateOrder request if needed.
	 *
	 * Runs on `woocommerce_paypal_payments_create_order_request_started`. On
	 * BLOCK it responds and terminates via wp_send_json_error().
	 *
	 * @internal
	 *
	 * @param mixed $data The CreateOrder request data from PayPal Payments.
	 * @return void
	 */
	public function verify_and_block_create_order( $data ): void {
		if ( $this->is_native( self::ORDER_CREATION_SOURCE ) ) {
			return;
		}

		$data = is_array( $data ) ? $data : array();

		$this->verify_and_block_order_request(
			self::ORDER_CREATION_SOURCE,
			$this->get_create_order_gateway_id( $data ),
			$this->get_create_order_payment_data( $data ),
			$data,
			$data
		);
	}

	/**
	 * Get the PayPal gateway that a create-order request pays with.
	 *
	 * @param array $data PayPal create-order data.
	 * @return string The requested PayPal gateway, or the main gateway, as on product and cart pages.
	 */
	private function get_create_order_gateway_id( array $data ): string {
		$payment_method = $data['payment_method'] ?? null;

		return is_string( $payment_method ) && str_starts_with( $payment_method, self::GATEWAY_ID_PREFIX )
			? $payment_method
			: self::MAIN_GATEWAY_ID;
	}

	/**
	 * Get the payment data of a create-order request, with its top-level funding source.
	 *
	 * @param array $data PayPal create-order data.
	 * @return array Payment data for verification.
	 */
	private function get_create_order_payment_data( array $data ): array {
		$payment_data = is_array( $data['payment_data'] ?? null ) ? $data['payment_data'] : array();

		if ( array_key_exists( 'funding_source', $data ) && ! array_key_exists( 'funding_source', $payment_data ) ) {
			$payment_data['funding_source'] = $data['funding_source'];
		}

		return $payment_data;
	}

	/**
	 * Verify matching setup-token and vault-order transport requests.
	 *
	 * @internal
	 *
	 * @param mixed $args HTTP request arguments.
	 * @param mixed $url  PayPal request URL.
	 * @return mixed The unchanged HTTP request arguments.
	 */
	public function verify_protected_paypal_request( $args, $url ) {
		if ( ! is_array( $args ) || ! is_string( $url ) ) {
			return $args;
		}
		$origin = $this->protected_request_origin( $args, $url );
		if ( '' === $origin || $this->is_native( $origin ) ) {
			return $args;
		}

		$data      = array();
		$data_read = false;
		try {
			$data      = $this->read_protected_request_data( $origin );
			$data_read = true;
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Reading protected PayPal request data failed; verifying without a browser session',
				array(
					'hook'              => 'ppcp_request_args',
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				),
				true
			);
		}

		if ( self::SETUP_TOKEN_CREATION_SOURCE === $origin ) {
			$this->verify_and_block_setup_token_request( $data, $data_read );
		} elseif ( $data_read ) {
			$this->verify_and_block_order_request( $origin, self::MAIN_GATEWAY_ID, is_array( $data['payment_data'] ?? null ) ? $data['payment_data'] : array(), $data, $data );
		} else {
			// A vault order whose data can't be read is verified as one that sent no reason for a missing session ID.
			$this->verify_and_block_order_request( $origin, self::MAIN_GATEWAY_ID, array(), array( SessionVerifier::SESSION_ID_FIELD => '' ), array() );
		}

		return $args;
	}

	/**
	 * Read one protected request through PayPal Payments.
	 *
	 * @param string $origin Verification source.
	 * @return array Validated request data.
	 * @throws \RuntimeException When PayPal request data is unavailable.
	 * @throws \UnexpectedValueException When the request-data service is incompatible.
	 */
	private function read_protected_request_data( string $origin ): array {
		if ( ! class_exists( PPCP::class ) ) {
			throw new \RuntimeException( 'PayPal request data is unavailable.' );
		}

		$endpoints = array(
			self::SETUP_TOKEN_CREATION_SOURCE => 'ppc-create-setup-token',
			self::VAULT_ORDER_CREATION_SOURCE => 'ppc-vault-create-order',
		);
		if ( ! isset( $endpoints[ $origin ] ) ) {
			throw new \UnexpectedValueException( 'Unsupported PayPal request origin.' );
		}

		$request_data = PPCP::container()->get( 'button.request-data' );
		if ( ! is_object( $request_data ) || ! is_callable( array( $request_data, 'read_request' ) ) ) {
			throw new \UnexpectedValueException( 'PayPal request data is incompatible.' );
		}

		return $request_data->read_request( $endpoints[ $origin ] );
	}

	/**
	 * Keep the decision of this request's order verification for the PayPal order just created.
	 *
	 * Only the first PayPal order that the request creates is the one its verification was for.
	 *
	 * @internal
	 *
	 * @param mixed $order PayPal order entity.
	 * @return void
	 */
	public function associate_paypal_order_with_verification( $order ): void {
		if ( $this->is_native( self::ORDER_CREATION_SOURCE ) ) {
			return;
		}

		$verification             = $this->order_verification;
		$this->order_verification = null;
		if ( null === $verification ) {
			return;
		}

		$paypal_order_id = $this->read_paypal_order_entity_id( $order, 'woocommerce_paypal_payments_paypal_order_created' );
		if ( '' !== $paypal_order_id ) {
			$verification->reuse_decision_for( $paypal_order_id );
		}
	}

	/**
	 * Store the session ID of the PayPal order's verification on the WooCommerce order PayPal Payments created from the cart.
	 *
	 * PayPal Payments creates and pays this order itself, without a WooCommerce submission.
	 *
	 * @internal
	 *
	 * @param mixed $order The newly created WooCommerce order.
	 * @return void
	 */
	public function persist_session_id_to_wc_order( $order ): void {
		if ( ! $order instanceof \WC_Order || $this->is_native( self::ORDER_CREATION_SOURCE ) ) {
			return;
		}

		// PayPal Payments pays the order after this action, so nothing here may stop it.
		try {
			$paypal_order_id = $this->paypal_order_id_in_session();
			if ( '' === $paypal_order_id ) {
				return;
			}

			$payment_method = $order->get_payment_method();
			$gateway_id     = str_starts_with( $payment_method, self::GATEWAY_ID_PREFIX ) ? $payment_method : self::MAIN_GATEWAY_ID;
			$this->gateway_request_verifier->store_session_id_on_order( $gateway_id, $paypal_order_id, $order );
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Reading the PayPal order of a Pay Now order failed; the order will have no stored session',
				array(
					'hook'              => 'woocommerce_paypal_payments_woocommerce_order_created_from_cart',
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				),
				true
			);
		}
	}

	/**
	 * Read the reference that a submission carries for the decision kept for a PayPal request.
	 *
	 * A setup-token decision is kept with the payment token that completes a free trial, and any
	 * other with the PayPal order.
	 *
	 * @internal
	 *
	 * @param array  $payment_data Payment data of the submission.
	 * @param array  $request_data Request data of the submission.
	 * @param string $source       Verification source of the submission.
	 * @param string $kept_source  Verification source of the request whose decision is kept.
	 * @return string The reference, or an empty string.
	 */
	public function read_reference( array $payment_data, array $request_data, string $source, string $kept_source = '' ): string {
		return self::SETUP_TOKEN_CREATION_SOURCE === $kept_source
			? $this->read_free_trial_payment_token( $payment_data, $request_data, $source )
			: $this->read_paypal_order_id( $payment_data, $request_data, $source, $kept_source );
	}

	/**
	 * Read the payment token of the free trial that a checkout completes.
	 *
	 * Stands aside once the main PayPal gateway declares both `fraud_protection_checkout` and
	 * `fraud_protection_add_payment_method`, as setup-token verification does.
	 *
	 * @param array  $payment_data Payment data of the submission.
	 * @param array  $request_data Request data of the submission.
	 * @param string $source       Verification source of the submission.
	 * @return string The payment token ID, or an empty string.
	 */
	private function read_free_trial_payment_token( array $payment_data, array $request_data, string $source ): string {
		if (
			$this->is_native( self::SETUP_TOKEN_CREATION_SOURCE )
			|| ! in_array( $source, self::FREE_TRIAL_COMPLETION_SOURCES, true )
			|| ! $this->is_free_trial_cart()
		) {
			return '';
		}

		$gateway_id = $request_data['payment_method'] ?? null;

		return is_string( $gateway_id ) ? $this->free_trial_payment_token_in_session( $gateway_id, $payment_data ) : '';
	}

	/**
	 * Read the ID of the PayPal order that a submission completes.
	 *
	 * The submission names the order in its payment data, or PayPal Payments keeps the approved
	 * order in the WooCommerce session. A decision kept for a vault order also reaches the
	 * Subscriptions change-payment-method submission.
	 *
	 * Stands aside once the main PayPal gateway declares `fraud_protection_checkout`, whichever
	 * PayPal gateway the submission pays with, since only then does PayPal Payments verify the
	 * requests that this class verifies otherwise.
	 *
	 * @internal
	 *
	 * @param array  $payment_data Payment data of the submission.
	 * @param array  $request_data Request data of the submission.
	 * @param string $source       Verification source of the submission.
	 * @param string $kept_source  Verification source of the request whose decision is kept.
	 * @return string The PayPal order ID, or an empty string.
	 */
	public function read_paypal_order_id( array $payment_data, array $request_data, string $source, string $kept_source = '' ): string {
		if ( $this->is_native( self::ORDER_CREATION_SOURCE ) ) {
			return '';
		}

		$completion_sources = self::VAULT_ORDER_CREATION_SOURCE === $kept_source
			? array_merge( self::ORDER_COMPLETION_SOURCES, array( self::CHANGE_PAYMENT_METHOD_SOURCE ) )
			: self::ORDER_COMPLETION_SOURCES;
		if ( ! in_array( $source, $completion_sources, true ) ) {
			return '';
		}

		$submitted_order_id = $payment_data['paypal_order_id'] ?? null;
		if ( is_string( $submitted_order_id ) && '' !== $submitted_order_id ) {
			return $submitted_order_id;
		}

		return $this->paypal_order_id_in_session();
	}

	/**
	 * Get the ID of the approved PayPal order in the WooCommerce session.
	 *
	 * PayPal Payments keeps its order entity under the 'ppcp' session key.
	 *
	 * @return string The order ID, or an empty string.
	 */
	private function paypal_order_id_in_session(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return '';
		}

		$ppcp_session = WC()->session->get( 'ppcp' );

		return is_array( $ppcp_session ) ? $this->read_paypal_order_entity_id( $ppcp_session['order'] ?? null, 'ppcp_session_order' ) : '';
	}

	/**
	 * Read the ID of a PayPal order entity, which is PayPal Payments' object.
	 *
	 * @param mixed  $order PayPal order entity.
	 * @param string $hook  Where the entity comes from, for the log.
	 * @return string The order ID, or an empty string.
	 */
	private function read_paypal_order_entity_id( $order, string $hook ): string {
		if ( ! is_object( $order ) || ! method_exists( $order, 'id' ) ) {
			return '';
		}

		try {
			$order_id = $order->id();
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Reading the PayPal order ID threw; the order is not linked to its verification',
				array(
					'hook'              => $hook,
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				),
				true
			);

			return '';
		}

		return is_string( $order_id ) ? $order_id : '';
	}

	/**
	 * Verify a create-order or vault-order request and enforce its decision.
	 *
	 * Each verification replaces the decisions kept for earlier PayPal requests. An Allow for a
	 * request whose browser sent a usable session ID is kept until PayPal creates the order,
	 * whose ID the decision is then kept with.
	 *
	 * @param string $origin       Verification source.
	 * @param string $gateway_id   PayPal gateway the request pays with.
	 * @param array  $payment_data Payment data for verification.
	 * @param array  $request_body Request body, with the session ID at its top level.
	 * @param array  $request_data Other request data, which skip-filter callbacks receive.
	 */
	private function verify_and_block_order_request( string $origin, string $gateway_id, array $payment_data, array $request_body, array $request_data ): void {
		$this->order_verification = null;

		$verification = $this->gateway_request_verifier->verify_compatibility_request( $origin, $gateway_id, $payment_data, $request_body, 0, $request_data );
		$this->replace_earlier_decisions();
		if ( $verification->is_blocked() ) {
			wp_send_json_error(
				array( 'message' => $this->blocked_session_message->get_plaintext( MessageContext::Purchase ) ),
				403
			);
		}

		if ( '' !== $this->session_id_normalizer->normalize_stored( $request_body[ SessionVerifier::SESSION_ID_FIELD ] ?? '' ) ) {
			$this->order_verification = $verification;
		}
	}

	/**
	 * Verify a setup-token request and enforce its decision.
	 *
	 * Each verification replaces the decisions kept for earlier PayPal requests. An Allow is kept
	 * until PayPal creates the setup token, whose ID the decision is then kept with, only when the
	 * browser sent a usable session ID and the cart is a free trial that PayPal Payments completes
	 * with the token: setup tokens created anywhere else are not completed by a checkout.
	 *
	 * @param array $data      Validated request data.
	 * @param bool  $data_read Whether PayPal's request data could be read.
	 */
	private function verify_and_block_setup_token_request( array $data, bool $data_read ): void {
		$this->setup_token_verification = null;

		$verification = $data_read
			? $this->gateway_request_verifier->verify_compatibility_request( self::SETUP_TOKEN_CREATION_SOURCE, $this->get_create_order_gateway_id( $data ), $this->get_create_order_payment_data( $data ), $data, 0, $data )
			// A setup token whose data can't be read is verified as one that sent no reason for a missing session ID.
			: $this->gateway_request_verifier->verify_compatibility_request( self::SETUP_TOKEN_CREATION_SOURCE, self::MAIN_GATEWAY_ID, array(), array( SessionVerifier::SESSION_ID_FIELD => '' ) );
		$this->replace_earlier_decisions();
		if ( $verification->is_blocked() ) {
			wp_send_json_error(
				array( 'message' => $this->blocked_session_message->get_plaintext( MessageContext::Generic ) ),
				403
			);
		}

		if ( '' === $this->session_id_normalizer->normalize_stored( $data[ SessionVerifier::SESSION_ID_FIELD ] ?? '' ) ) {
			return;
		}

		try {
			if ( $this->is_free_trial_cart() ) {
				$this->setup_token_verification = $verification;
			}
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Checking the cart of a PayPal setup-token request failed; the checkout will be verified',
				array(
					'event_source'      => self::SETUP_TOKEN_CREATION_SOURCE,
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				),
				true
			);
		}
	}

	/**
	 * Discard the decision kept for an earlier PayPal request, whatever kind it is.
	 *
	 * The latest verified PayPal request decides the attempt.
	 */
	private function replace_earlier_decisions(): void {
		$this->gateway_request_verifier->discard_kept_decision( self::MAIN_GATEWAY_ID );
	}

	/**
	 * Keep or move a setup-token decision when PayPal returns a setup or payment token.
	 *
	 * The setup token that a setup-token request creates gets that request's decision. When
	 * PayPal Payments exchanges a setup token for a payment token, the decision kept with the
	 * setup token moves to the payment token, which the checkout that completes the free trial
	 * uses.
	 *
	 * @internal
	 *
	 * @param mixed $response HTTP response.
	 * @param mixed $args     HTTP request arguments.
	 * @param mixed $url      Request URL.
	 * @return mixed The unchanged HTTP response.
	 */
	public function keep_setup_token_decision( $response, $args = null, $url = null ) {
		if ( ! is_array( $response ) || ! is_array( $args ) || ! is_string( $url ) || 'POST' !== ( $args['method'] ?? null ) ) {
			return $response;
		}

		try {
			$path = self::get_request_path( $url );
			if ( '/v3/vault/setup-tokens' === $path && doing_action( 'wc_ajax_ppc-create-setup-token' ) ) {
				$this->keep_decision_for_setup_token( $response );
			} elseif ( '/v3/vault/payment-tokens' === $path && ( doing_action( 'wc_ajax_ppc-create-payment-token' ) || doing_action( 'wc_ajax_ppc-update-customer-id' ) ) ) {
				$this->move_decision_to_payment_token( $response, $args );
			}
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Reading a PayPal vault token response failed; the checkout will be verified',
				array(
					'hook'              => 'http_response',
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				),
				true
			);
		}

		return $response;
	}

	/**
	 * Keep this request's setup-token decision with the setup token that PayPal created.
	 *
	 * A response without a token, such as one that PayPal Payments retries after an
	 * authentication failure, leaves the verification for the next response.
	 *
	 * @param array $response HTTP response.
	 */
	private function keep_decision_for_setup_token( array $response ): void {
		if ( null === $this->setup_token_verification ) {
			return;
		}

		$setup_token_id = self::read_created_vault_token_id( $response );
		if ( '' === $setup_token_id ) {
			return;
		}

		$verification                   = $this->setup_token_verification;
		$this->setup_token_verification = null;
		$verification->reuse_decision_for( $setup_token_id );
	}

	/**
	 * Move the decision kept with a setup token to the payment token that PayPal exchanged it for.
	 *
	 * When the exchange is for a free trial and no decision is moved, for example because the
	 * request or response can't be read, this is logged locally: the checkout is verified again.
	 *
	 * @param array $response HTTP response.
	 * @param array $args     HTTP request arguments.
	 */
	private function move_decision_to_payment_token( array $response, array $args ): void {
		if ( $this->is_native( self::SETUP_TOKEN_CREATION_SOURCE ) ) {
			return;
		}

		$body             = is_string( $args['body'] ?? null ) ? json_decode( $args['body'], true ) : null;
		$setup_token_id   = is_array( $body ) ? ( $body['payment_source']['token']['id'] ?? null ) : null;
		$payment_token_id = self::read_created_vault_token_id( $response );

		$moved = is_string( $setup_token_id )
			&& '' !== $setup_token_id
			&& '' !== $payment_token_id
			&& $this->gateway_request_verifier->move_kept_decision( self::MAIN_GATEWAY_ID, $setup_token_id, $payment_token_id );
		if ( ! $moved && $this->is_free_trial_cart() ) {
			FraudProtectionController::log(
				'info',
				'No PayPal setup-token decision was moved to the payment token of a free trial; the checkout will be verified',
				array(
					'event_source' => self::SETUP_TOKEN_CREATION_SOURCE,
					'payment_type' => self::MAIN_GATEWAY_ID,
				)
			);
		}
	}

	/**
	 * Read the ID of the setup or payment token that a successful PayPal vault response returns.
	 *
	 * @param array $response HTTP response.
	 * @return string The token ID, or an empty string.
	 */
	private static function read_created_vault_token_id( array $response ): string {
		if ( ! in_array( (int) wp_remote_retrieve_response_code( $response ), array( 200, 201 ), true ) ) {
			return '';
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$id   = is_array( $body ) ? ( $body['id'] ?? null ) : null;

		return is_string( $id ) ? $id : '';
	}

	/**
	 * Check whether the cart is a free trial that PayPal Payments completes with a vaulted token.
	 *
	 * A cart with WooCommerce Subscriptions products that needs payment but costs nothing now.
	 * Products with a PayPal subscription plan are paid through PayPal's own subscriptions instead.
	 *
	 * @return bool
	 */
	private function is_free_trial_cart(): bool {
		if ( ! class_exists( 'WC_Subscriptions' ) || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}

		$cart = WC()->cart;
		if ( ! $cart->is_empty() && true !== $cart->needs_payment() ) {
			$cart->calculate_totals();
		}

		$total = $cart->get_total( 'edit' );
		if ( $cart->is_empty() || ! is_numeric( $total ) || (float) $total > 0 || true !== $cart->needs_payment() ) {
			return false;
		}

		foreach ( $cart->get_cart() as $cart_item ) {
			$product           = is_array( $cart_item ) ? ( $cart_item['data'] ?? null ) : null;
			$subscription_plan = is_object( $product ) && method_exists( $product, 'get_meta' ) ? $product->get_meta( 'ppcp_subscription_plan' ) : null;
			if ( ! empty( $subscription_plan ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Get the payment token that PayPal Payments completes a free trial with, for the checkout's gateway.
	 *
	 * A guest's PayPal account or card is kept as the payment token that PayPal returned, and a
	 * logged-in customer's card as the WooCommerce token that holds it. A logged-in customer's
	 * PayPal account is kept with neither, so that checkout is verified.
	 *
	 * Only the token that the checkout's gateway completes the free trial with counts, checked as
	 * PayPal Payments checks it. The card gateway takes a guest's card first, then the logged-in
	 * customer's own card. The main gateway takes a guest's PayPal account, unless the checkout
	 * selects a saved payment method or pays by card. Other gateways complete a free trial
	 * without either token.
	 *
	 * @param string $gateway_id   ID of the checkout's gateway.
	 * @param array  $payment_data Payment data of the checkout.
	 * @return string The payment token ID, or an empty string.
	 */
	private function free_trial_payment_token_in_session( string $gateway_id, array $payment_data ): string {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return '';
		}

		$guest_token_id    = '';
		$guest_source_type = '';
		$guest_token       = WC()->session->get( 'ppcp_guest_payment_for_free_trial' );
		if ( is_object( $guest_token ) && isset( $guest_token->id ) && is_string( $guest_token->id ) ) {
			$guest_token_id = $guest_token->id;
			$guest_source   = $guest_token->payment_source ?? null;
			if ( is_object( $guest_source ) ) {
				$guest_source_type = isset( $guest_source->paypal ) ? 'paypal' : ( isset( $guest_source->card ) ? 'card' : '' );
			}
		}

		if ( self::MAIN_GATEWAY_ID === $gateway_id ) {
			$saved_token    = $payment_data[ 'wc-' . self::MAIN_GATEWAY_ID . '-payment-token' ] ?? '';
			$funding_source = $payment_data['ppcp-funding-source'] ?? ( $payment_data['funding_source'] ?? '' );

			return 'paypal' === $guest_source_type && in_array( $saved_token, array( '', 'new' ), true ) && 'card' !== $funding_source
				? $guest_token_id
				: '';
		}

		if ( self::CARD_GATEWAY_ID !== $gateway_id ) {
			return '';
		}

		if ( 'card' === $guest_source_type ) {
			return $guest_token_id;
		}

		$wc_token_id = WC()->session->get( 'ppcp_card_payment_token_for_free_trial' );
		if ( ! is_numeric( $wc_token_id ) || (int) $wc_token_id <= 0 ) {
			return '';
		}

		$wc_token = \WC_Payment_Tokens::get( (int) $wc_token_id );
		if ( ! $wc_token instanceof \WC_Payment_Token || $wc_token->get_user_id() !== get_current_user_id() ) {
			return '';
		}

		$token = $wc_token->get_token();

		return is_string( $token ) ? $token : '';
	}

	/**
	 * Resolve a supported protected request from its active action and target.
	 *
	 * @param array  $args HTTP request arguments.
	 * @param string $url  PayPal request URL.
	 * @return string Verification source, or an empty string.
	 */
	private function protected_request_origin( array $args, string $url ): string {
		if ( 'POST' !== ( $args['method'] ?? null ) ) {
			return '';
		}

		$path = self::get_request_path( $url );

		if ( doing_action( 'wc_ajax_ppc-create-setup-token' ) && '/v3/vault/setup-tokens' === $path ) {
			return self::SETUP_TOKEN_CREATION_SOURCE;
		}

		if ( doing_action( 'wc_ajax_ppc-vault-create-order' ) && '/v2/checkout/orders' === $path ) {
			return self::VAULT_ORDER_CREATION_SOURCE;
		}

		return '';
	}

	/**
	 * Get the path of a PayPal API request URL.
	 *
	 * @param string $url Request URL.
	 * @return string The path with a leading slash and no trailing one, or an empty string.
	 */
	private static function get_request_path( string $url ): string {
		$path = wp_parse_url( $url, PHP_URL_PATH );

		return is_string( $path ) ? '/' . ltrim( untrailingslashit( $path ), '/' ) : '';
	}
}
