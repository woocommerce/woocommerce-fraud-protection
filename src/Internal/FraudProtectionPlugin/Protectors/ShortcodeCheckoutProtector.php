<?php
/**
 * ShortcodeCheckoutProtector class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\Protectors;

use Automattic\WooCommerce\FraudProtection\BlockedSessionMessage;
use Automattic\WooCommerce\FraudProtection\BlackboxScriptHandler;
use Automattic\WooCommerce\FraudProtection\MessageContext;
use Automattic\WooCommerce\FraudProtection\Schemas\FraudDecision;
use Automattic\WooCommerce\FraudProtection\SessionVerifier;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\ClassicFormDataExtractionTrait;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\FraudProtectionController;

defined( 'ABSPATH' ) || exit;

/**
 * Integrates Blackbox fraud protection into the shortcode (classic) checkout.
 *
 * Handles the collect -> verify -> verdict flow for the classic AJAX checkout:
 * 1. Enqueues shortcode-checkout.js which gates form submission to acquire a
 *    Blackbox session ID and inject it as a hidden field.
 * 2. Registers checkout validation verification when WC_Checkout::process_checkout()
 *    starts, before order creation.
 *
 * Other code can fire the checkout validation hooks to check the form, such as a
 * gateway's request before it asks the shopper to authorize a payment. Those requests
 * are not verified: the checkout request that follows carries the same session ID,
 * which is valid for one payment attempt. A flow that creates the order itself,
 * without process_checkout(), verifies its own request.
 *
 * Fail-open: Delegated to SessionVerifier — all internal errors result in ALLOW.
 */
class ShortcodeCheckoutProtector {
	use ClassicFormDataExtractionTrait;

	/**
	 * Source identifier for verify requests from this protector.
	 */
	private const SOURCE = 'shortcode_checkout';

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
	 * Register hooks for shortcode checkout fraud protection.
	 *
	 * Called from FraudProtectionController::handle_init() when fraud protection is enabled.
	 *
	 * @return void
	 */
	public function register(): void {
		// Only process_checkout() fires this hook. The validation hooks can fire elsewhere.
		add_action( 'woocommerce_before_checkout_process', array( $this, 'register_checkout_validation_verifier' ), 10, 0 );
		add_action( 'woocommerce_checkout_process', array( $this, 'log_validation_outside_checkout_process' ), 10, 0 );
		add_action( 'woocommerce_checkout_before_order_review', array( $this, 'enqueue_shortcode_checkout_script' ), 10, 0 );
		// Checkout templates such as FunnelKit's fire only this one of the two.
		add_action( 'woocommerce_checkout_order_review', array( $this, 'enqueue_shortcode_checkout_script' ), 10, 0 );
	}

	/**
	 * Register verification for the current checkout process.
	 *
	 * @internal
	 *
	 * @return void
	 */
	public function register_checkout_validation_verifier(): void {
		// Run as late as possible so verify_and_block()'s guard sees other validators' errors.
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'verify_and_block' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Log checkout validation that runs outside the checkout process, which is not verified.
	 *
	 * This shows which request ran the hooks if a flow that creates an order is not verified.
	 *
	 * @internal
	 *
	 * @return void
	 */
	public function log_validation_outside_checkout_process(): void {
		global $wp_current_filter;

		if ( did_action( 'woocommerce_before_checkout_process' ) ) {
			return;
		}

		FraudProtectionController::log(
			'info',
			'Checkout validation ran outside the checkout process, so the session is not verified',
			array(
				'event_source' => self::SOURCE,
				'hooks'        => $wp_current_filter,
			)
		);
	}

	/**
	 * Verify the session with Blackbox and block checkout if needed.
	 *
	 * Called during `woocommerce_after_checkout_validation`, which fires BEFORE
	 * order creation. Adding an error to $errors prevents order creation entirely,
	 * avoiding orphan orders.
	 *
	 * A cart that needs no payment, such as a free one, is not verified: WooCommerce
	 * completes its order without running a gateway, so there is no payment attempt.
	 * The cart's needs_payment() is the check core's checkout validation makes just
	 * before this hook. When core later processes the order, it asks the order's
	 * needs_payment() through the `woocommerce_cart_needs_payment` filter instead.
	 * The two differ only for an extension that makes a free order need payment
	 * through `woocommerce_order_needs_payment` alone; such a checkout is not
	 * verified. WooCommerce Subscriptions filters both.
	 *
	 * Fail-open: If session_id is empty, verify is still called (Blackbox/server
	 * decides). SessionVerifier handles all internal errors and returns ALLOW.
	 *
	 * @internal
	 *
	 * @param mixed     $posted_data The posted checkout form data.
	 * @param \WP_Error $errors      Validation errors object — add errors here to block checkout.
	 * @return void
	 */
	public function verify_and_block( mixed $posted_data, \WP_Error $errors ): void {
		// Other validation already failed — the order won't be created, so skip verify.
		if ( $this->checkout_has_blocking_error( $errors ) ) {
			return;
		}

		$posted_data = is_array( $posted_data ) ? $posted_data : array();

		// Core only updates the totals for this submission, using the same value, and creates no order.
		if ( ! empty( $posted_data['woocommerce_checkout_update_totals'] ) ) {
			return;
		}

		// The check core's checkout validation makes before this hook; see the docblock for how it can differ later.
		$cart = WC()->cart;
		if ( $cart instanceof \WC_Cart && ! $cart->needs_payment() ) {
			// Verification would have replaced it; otherwise the order would get an earlier attempt's ID.
			$this->session_verifier->clear_session_id_from_session();
			return;
		}

		$request_data = $this->build_request_data( $posted_data );
		$session_id   = $this->get_submitted_session_id();

		$decision = $this->session_verifier->verify_session(
			$session_id,
			self::SOURCE,
			0, // No order_id yet — pre-order hook. Cart data used instead.
			$request_data
		);

		$this->duplicate_submissions->keep_decision( self::SOURCE, $session_id, $this->session_verifier->last_verified_session_id(), $decision, $request_data );

		if ( FraudDecision::Block === $decision ) {
			$errors->add(
				'woocommerce_checkout_error',
				$this->blocked_session_message->get_plaintext( MessageContext::Purchase )
			);
		}
	}

	/**
	 * Whether the checkout already has an error that will stop order creation.
	 *
	 * Core creates the order only when wc_notice_count( 'error' ) is zero, after
	 * converting each $errors message to a notice. Two error sources exist when
	 * this hook runs:
	 *
	 * - Error notices already added via wc_add_notice() — e.g. by a
	 *   woocommerce_checkout_process validator. These are counted directly.
	 * - The $errors object from field validation, not yet flushed to notices.
	 *   Core flushes these via wc_add_notice(), which runs each message through the
	 *   woocommerce_add_error filter and then drops empty ones, so a message that is
	 *   empty (or filtered to empty) does not block — only a surviving message does.
	 *
	 * @param \WP_Error $errors The checkout validation errors.
	 * @return bool True if the checkout will be blocked from creating an order.
	 */
	private function checkout_has_blocking_error( \WP_Error $errors ): bool {
		if ( wc_notice_count( 'error' ) > 0 ) {
			return true;
		}

		foreach ( $errors->get_error_messages() as $message ) {
			if ( ! empty( apply_filters( 'woocommerce_add_error', $message ) ) ) { // phpcs:ignore WooCommerce.Commenting.CommentHooks -- Re-applying core's existing filter to mirror wc_add_notice()'s empty-message check, not defining a hook.
				return true;
			}
		}

		return false;
	}

	/**
	 * Enqueue the shortcode checkout protector when the checkout form renders.
	 *
	 * @internal
	 *
	 * @return void
	 */
	public function enqueue_shortcode_checkout_script(): void {
		if ( ! $this->blackbox_script_handler->request_scripts() ) {
			return;
		}

		wp_enqueue_script(
			'wc-fraud-protection-shortcode-checkout',
			plugins_url( 'assets/js/shortcode-checkout.js', WC_FRAUD_PROTECTION_PLUGIN_FILE ),
			array( 'wc-fraud-protection-blackbox-init', 'jquery' ),
			WC_FRAUD_PROTECTION_VERSION,
			array( 'in_footer' => true )
		);
	}
}
