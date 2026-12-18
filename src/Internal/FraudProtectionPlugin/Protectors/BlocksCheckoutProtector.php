<?php
/**
 * BlocksCheckoutProtector class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\Protectors;

use Automattic\WooCommerce\FraudProtection\BlockedSessionMessage;
use Automattic\WooCommerce\FraudProtection\BlackboxScriptHandler;
use Automattic\WooCommerce\FraudProtection\MessageContext;
use Automattic\WooCommerce\FraudProtection\Schemas\FraudDecision;
use Automattic\WooCommerce\FraudProtection\SessionVerifier;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\FraudProtectionController;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionIdError;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema;

defined( 'ABSPATH' ) || exit;

/**
 * Integrates Blackbox fraud protection into the blocks-based checkout.
 *
 * Handles the session ID -> verify -> verdict flow:
 * 1. Registers Store API extension data namespace for blackbox_session_id
 * 2. Extracts request data (including session_id) from the checkout POST request
 * 3. Calls verify() before payment processing, blocking on BLOCK decisions
 * 4. Enqueues the blocks-checkout.js script that acquires the session ID and sets extension data
 *
 * All hooks fire within the same HTTP request, so request data is stored
 * as a class property (no WC session or DB storage needed).
 */
class BlocksCheckoutProtector {

	/**
	 * Extension namespace for Store API endpoint data.
	 */
	public const EXTENSION_NAMESPACE = 'woocommerce/fraud-protection';

	/**
	 * Source identifier for verify requests from this protector.
	 */
	private const SOURCE = 'blocks_checkout';

	/**
	 * Session verifier instance.
	 *
	 * @var SessionVerifier
	 */
	private SessionVerifier $session_verifier;

	/**
	 * Blocked-session message generator.
	 *
	 * @var BlockedSessionMessage
	 */
	private BlockedSessionMessage $blocked_session_message;

	/**
	 * Request data extracted from the current checkout request.
	 *
	 * Transient storage during a single HTTP request: set in extract_request_data(),
	 * consumed in verify_and_block(). Both hooks fire in the same request.
	 *
	 * Contains checkout fields (billing_address, payment_method, extensions, etc.)
	 * and the blackbox_session_id is extracted from extensions when needed.
	 *
	 * @var array
	 */
	private array $request_data = array();

	/**
	 * Whether the current request pays an existing order, through the Store API's
	 * `checkout/{id}` route, rather than checking out the cart.
	 *
	 * Set in extract_request_data() with the request data.
	 *
	 * @var bool
	 */
	private bool $pays_existing_order = false;

	/**
	 * Blackbox script handler, asked for the shared scripts at enqueue time.
	 *
	 * @var BlackboxScriptHandler
	 */
	private BlackboxScriptHandler $blackbox_script_handler;

	/**
	 * Keeper of the decisions for checkout submissions that arrive twice.
	 *
	 * @var DuplicateCheckoutSubmissions
	 */
	private DuplicateCheckoutSubmissions $duplicate_submissions;

	/**
	 * Initialize with dependencies.
	 *
	 * @internal
	 *
	 * @param SessionVerifier              $session_verifier        The session verifier instance.
	 * @param BlockedSessionMessage        $blocked_session_message The blocked-session message generator.
	 * @param BlackboxScriptHandler        $blackbox_script_handler The shared Blackbox script handler.
	 * @param DuplicateCheckoutSubmissions $duplicate_submissions   Keeper of the decisions for repeated submissions.
	 */
	final public function init(
		SessionVerifier $session_verifier,
		BlockedSessionMessage $blocked_session_message,
		BlackboxScriptHandler $blackbox_script_handler,
		DuplicateCheckoutSubmissions $duplicate_submissions
	): void {
		$this->session_verifier        = $session_verifier;
		$this->blocked_session_message = $blocked_session_message;
		$this->blackbox_script_handler = $blackbox_script_handler;
		$this->duplicate_submissions   = $duplicate_submissions;
	}

	/**
	 * Register hooks for blocks checkout fraud protection.
	 *
	 * Called from FraudProtectionController::handle_init() when fraud protection is enabled.
	 *
	 * @return void
	 */
	public function register(): void {
		// Called from handle_init() which fires on `init`. By this point
		// woocommerce_blocks_loaded has already fired (during plugins_loaded),
		// so we register the extension data directly.
		$this->register_store_api_extension();

		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'extract_request_data' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'verify_and_block' ) );
		// This frontend-only hook fires immediately before Checkout block assets.
		// Unlike woocommerce_blocks_checkout_enqueue_data, it is not emitted by the
		// global block-editor asset bootstrap.
		add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_before', array( $this, 'enqueue_blocks_checkout_script' ), 10, 0 );
	}

	/**
	 * Extract request data from the checkout request.
	 *
	 * Called during `woocommerce_store_api_checkout_update_order_from_request`.
	 * Stores request data as a class property for use in verify_and_block().
	 *
	 * @internal
	 *
	 * @param \WC_Order        $order   The order being processed.
	 * @param \WP_REST_Request $request The checkout REST request.
	 * @return void
	 */
	public function extract_request_data( \WC_Order $order, \WP_REST_Request $request ): void {
		$this->request_data = array(
			'billing_address'   => $request->get_param( 'billing_address' ),
			'shipping_address'  => $request->get_param( 'shipping_address' ),
			'payment_method'    => sanitize_text_field( $request->get_param( 'payment_method' ) ?? '' ),
			'payment_data'      => $this->normalize_payment_data( $request->get_param( 'payment_data' ) ?? array() ),
			'create_account'    => (bool) $request->get_param( 'create_account' ),
			'additional_fields' => $request->get_param( 'additional_fields' ),
			'extensions'        => $request->get_param( 'extensions' ),
		);

		// Only the route that pays an existing order has the order ID in its path.
		$this->pays_existing_order = isset( $request->get_url_params()['id'] );

		$session_id_error = self::get_submitted_session_id_error( $this->request_data['extensions'] );
		if ( null !== $session_id_error ) {
			$this->request_data[ SessionIdError::FIELD ] = $session_id_error;
		} elseif ( ! self::has_submitted_session_id( $this->request_data['extensions'] ) ) {
			$this->request_data[ SessionIdError::FIELD ] = SessionIdError::NOT_SUBMITTED;
		}
	}

	/**
	 * Verify the session with Blackbox and block checkout if needed.
	 *
	 * Called during `woocommerce_store_api_checkout_order_processed`, which fires
	 * BEFORE payment processing (Checkout.php:549). This is the last chance to
	 * block the order before payment is attempted.
	 *
	 * An order that needs no payment, such as a free order, is not verified:
	 * WooCommerce completes it without running a gateway, so there is no payment
	 * attempt. WooCommerce asks the order right after this hook, but a later
	 * callback on this hook can still change the answer: WooCommerce Subscriptions
	 * creates the subscriptions that make a free trial need payment at priority 100.
	 * The cart answers for those already, so an order is skipped only when the cart
	 * needs no payment either.
	 *
	 * The decision of a cart checkout is kept for the same submission arriving again. A request
	 * that pays an existing order neither reuses nor keeps one (see DuplicateCheckoutSubmissions).
	 *
	 * Fail-open: If session_id is empty, verify is still called (Blackbox/server
	 * decides). SessionVerifier handles all internal errors and returns ALLOW.
	 *
	 * @internal
	 *
	 * @param \WC_Order $order The order being processed.
	 * @return void
	 *
	 * @throws RouteException When Blackbox returns a BLOCK decision.
	 */
	public function verify_and_block( \WC_Order $order ): void {
		$cart = WC()->cart;
		if ( ! $order->needs_payment() && ! ( $cart instanceof \WC_Cart && $cart->needs_payment() ) ) {
			// The order can be an earlier attempt's draft, which carries that attempt's session ID.
			$this->session_verifier->clear_session_id_from_order( $order );
			return;
		}

		$session_id = $this->get_submitted_session_id();
		$verify     = fn(): FraudDecision => $this->session_verifier->verify_session(
			$session_id,
			self::SOURCE,
			$order->get_id(),
			$this->request_data
		);

		// Paying an existing order is a new attempt for that order: it neither reuses
		// nor keeps the decision of a checkout submission.
		$decision = $this->pays_existing_order ? $this->duplicate_submissions->verify_without_reuse( $session_id, $verify ) : $verify();

		if ( ! $this->pays_existing_order ) {
			$this->duplicate_submissions->keep_decision( self::SOURCE, $session_id, $decision, $this->request_data );
		}

		if ( FraudDecision::Block === $decision ) {
			throw new RouteException(
				'woocommerce_rest_checkout_error',
				esc_html( $this->blocked_session_message->get_plaintext( MessageContext::Purchase ) ),
				403
			);
		}
	}

	/**
	 * Enqueue the blocks-checkout.js script.
	 *
	 * Called immediately before frontend Checkout block scripts are enqueued. The
	 * script gates checkout on the Blackbox session ID and sets the extension data
	 * via wp.data.dispatch.
	 *
	 * WooCommerce's separate `woocommerce_blocks_checkout_enqueue_data` hook also
	 * fires during global editor bootstrap, even when no checkout is present. Using
	 * the frontend asset hook keeps purchase-only telemetry out of editors.
	 *
	 * The endpoint exclusions below are this protector's own routing rules.
	 * Everything else is decided by request_scripts().
	 *
	 * @internal
	 *
	 * @return void
	 */
	public function enqueue_blocks_checkout_script(): void {
		// WooCommerce fires this hook before Checkout::render() swaps these endpoints for their
		// classic endpoint views, so the block hook alone does not prove a Checkout block renders.
		if ( is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}

		if ( ! $this->blackbox_script_handler->request_scripts() ) {
			return;
		}

		wp_enqueue_script(
			'wc-fraud-protection-blocks-checkout',
			plugins_url( 'assets/js/blocks-checkout.js', WC_FRAUD_PROTECTION_PLUGIN_FILE ),
			array( 'wc-fraud-protection-blackbox-init', 'wp-data', 'wc-blocks-checkout-events' ),
			WC_FRAUD_PROTECTION_VERSION,
			array( 'in_footer' => true )
		);
	}

	/**
	 * Register the Store API extension data namespace.
	 *
	 * Registers `woocommerce/fraud-protection` as an extension namespace for the
	 * checkout endpoint, allowing the frontend to include blackbox_session_id
	 * in the checkout POST request body.
	 *
	 * @return void
	 */
	private function register_store_api_extension(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		// CheckoutSchema may be absent if the Store API package is partially loaded
		// (e.g., older WC version that exposes the registration function from a different schema build).
		if ( ! class_exists( CheckoutSchema::class ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CheckoutSchema::IDENTIFIER,
				'namespace'       => self::EXTENSION_NAMESPACE,
				'schema_callback' => function () {
					// Both are nullable: the Store API fills a missing key with null,
					// where a string type would turn it into an empty string. A
					// request without the plugin's scripts then keeps a null
					// session ID, and requests that carry a session ID omit the reason.
					return array(
						'blackbox_session_id'       => array(
							'description' => 'Blackbox session ID for fraud protection verification.',
							'type'        => array( 'string', 'null' ),
							'context'     => array( 'view', 'edit' ),
							'readonly'    => true,
						),
						'blackbox_session_id_error' => array(
							'description' => 'Why the browser has no Blackbox session ID.',
							'type'        => array( 'string', 'null' ),
							'context'     => array( 'view', 'edit' ),
							'readonly'    => true,
						),
					);
				},
			)
		);
	}

	/**
	 * Normalize Store API string or boolean payment data with sanitize_key() and wc_clean().
	 *
	 * The last value for each normalized key replaces earlier values.
	 *
	 * @param array $raw_payment_data Raw payment_data array from Store API.
	 * @return array<string, string> Flat key-value map.
	 */
	private function normalize_payment_data( array $raw_payment_data ): array {
		$normalized = array();

		foreach ( $raw_payment_data as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['key'], $item['value'] ) ) {
				continue;
			}

			$key   = $item['key'];
			$value = $item['value'];

			if ( ! is_string( $key ) || ( ! is_string( $value ) && ! is_bool( $value ) ) ) {
				continue;
			}

			// @phpstan-ignore argument.type, cast.string (Core supports booleans; PaymentContext casts the cleaned value.)
			$normalized[ sanitize_key( $key ) ] = (string) wc_clean( $value );
		}

		return $normalized;
	}

	/**
	 * Get the submitted session ID from the stored request data.
	 *
	 * @return mixed The submitted session ID, or an empty string if not found or null.
	 */
	private function get_submitted_session_id(): mixed {
		$extensions = $this->request_data['extensions'] ?? array();

		if ( ! is_array( $extensions ) || ! array_key_exists( self::EXTENSION_NAMESPACE, $extensions ) ) {
			return '';
		}

		$fraud_data = $extensions[ self::EXTENSION_NAMESPACE ];

		if ( ! is_array( $fraud_data ) ) {
			return '';
		}

		// The Store API fills a missing session ID with null.
		return $fraud_data['blackbox_session_id'] ?? '';
	}

	/**
	 * Check whether the submitted extension data carries a session ID value.
	 *
	 * The plugin's scripts always send one, empty when there is no session ID.
	 * The Store API fills a missing key with null.
	 *
	 * @param mixed $extensions Submitted extension data.
	 * @return bool Whether a non-null session ID value was submitted.
	 */
	private static function has_submitted_session_id( mixed $extensions ): bool {
		return is_array( $extensions )
			&& is_array( $extensions[ self::EXTENSION_NAMESPACE ] ?? null )
			&& null !== ( $extensions[ self::EXTENSION_NAMESPACE ]['blackbox_session_id'] ?? null );
	}

	/**
	 * Get why the browser has no session ID, from the submitted extension data.
	 *
	 * @param mixed $extensions Submitted extension data.
	 * @return string|null The submitted reason, or null when there is none.
	 */
	private static function get_submitted_session_id_error( mixed $extensions ): ?string {
		$error = is_array( $extensions ) && is_array( $extensions[ self::EXTENSION_NAMESPACE ] ?? null )
			? ( $extensions[ self::EXTENSION_NAMESPACE ]['blackbox_session_id_error'] ?? null )
			: null;

		return is_string( $error ) ? sanitize_key( $error ) : null;
	}
}
