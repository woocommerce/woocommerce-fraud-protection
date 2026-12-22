<?php
/**
 * SessionVerifier class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\FraudProtection;

use Automattic\WooCommerce\FraudProtection\Schemas\FraudDecision;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\ApiClient;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\DecisionHandler;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\FraudProtectionController;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\PaymentDataResolver;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionDataCollector;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionIdError;

defined( 'ABSPATH' ) || exit;

/**
 * Encapsulates the resolve-payment → collect → verify → apply-decision flow.
 *
 * Each checkout/payment handler (blocks checkout, shortcode checkout,
 * add-payment-method, etc.) delegates to this class for the common
 * verification sequence, and only handles the context-specific response
 * to the returned decision (e.g. throw RouteException, add wc_notice).
 *
 * Fail-open: verify_session() never throws. A failure to resolve the payment
 * data or to store the session ID is logged and verification continues. An
 * error that ends verification (collecting data, API call, decision handler)
 * results in an ALLOW decision, unless a merchant rule matched before the
 * error: its action then applies.
 *
 * Resolve it from the WooCommerce container with
 * `wc_get_container()->get( SessionVerifier::class )` rather than constructing it:
 * the container supplies its dependencies through `init()`.
 */
class SessionVerifier {

	/**
	 * Order meta key for storing the Blackbox session ID.
	 *
	 * Persisted so the report integration can correlate order outcomes
	 * (e.g. chargebacks, refunds) back to the original fraud-check session.
	 */
	public const ORDER_BLACKBOX_SESSION_ID_KEY = '_wc_fraud_protection_session_id';

	/**
	 * Name of the request field carrying the Blackbox session ID.
	 *
	 * The Blackbox JS writes the acquired session ID into a form field / request
	 * parameter of this name; server-side flows read it back from the request
	 * payload before calling {@see verify_session()}. Exposed so gateway compat
	 * layers can read the session ID from their own request payloads.
	 */
	public const SESSION_ID_FIELD = 'wc_fraud_protection_session_id';

	/**
	 * Session data collector instance.
	 *
	 * @var SessionDataCollector
	 */
	private SessionDataCollector $data_collector;

	/**
	 * API client instance.
	 *
	 * @var ApiClient
	 */
	private ApiClient $api_client;

	/**
	 * Decision handler instance.
	 *
	 * @var DecisionHandler
	 */
	private DecisionHandler $decision_handler;

	/**
	 * Payment data resolver instance.
	 *
	 * @var PaymentDataResolver
	 */
	private PaymentDataResolver $payment_data_resolver;

	/**
	 * Session ID normalizer.
	 *
	 * @var SessionIdNormalizer
	 */
	private SessionIdNormalizer $session_id_normalizer;

	/**
	 * The effective session ID of the last completed verification.
	 *
	 * Empty when the last {@see verify_session()} call did not complete with an
	 * acceptable response session ID. This includes a consumer-supplied
	 * decision, a fail-open error, or a response without a usable ID.
	 *
	 * @var string
	 */
	private string $last_verified_session_id = '';

	/**
	 * Initialize with dependencies.
	 *
	 * @internal
	 *
	 * @param SessionDataCollector $data_collector        The session data collector instance.
	 * @param ApiClient            $api_client            The API client instance.
	 * @param DecisionHandler      $decision_handler      The decision handler instance.
	 * @param PaymentDataResolver  $payment_data_resolver The payment data resolver instance.
	 * @param SessionIdNormalizer  $session_id_normalizer  The session ID normalizer.
	 */
	final public function init(
		SessionDataCollector $data_collector,
		ApiClient $api_client,
		DecisionHandler $decision_handler,
		PaymentDataResolver $payment_data_resolver,
		SessionIdNormalizer $session_id_normalizer
	): void {
		$this->data_collector        = $data_collector;
		$this->api_client            = $api_client;
		$this->decision_handler      = $decision_handler;
		$this->payment_data_resolver = $payment_data_resolver;
		$this->session_id_normalizer = $session_id_normalizer;
	}

	/**
	 * Register hooks for deferred session ID persistence.
	 *
	 * In shortcode checkout the order does not exist at verification time
	 * (order_id = 0). This hook copies the session ID from the WC session
	 * to order meta once the order is created.
	 */
	public function register(): void {
		add_action( 'woocommerce_checkout_order_created', array( $this, 'persist_session_id_to_order' ) );
	}

	/**
	 * Copy the Blackbox session ID from the WC session to order meta.
	 *
	 * Hooked to `woocommerce_checkout_order_created` for flows where the
	 * order did not exist at verification time.
	 *
	 * @internal
	 *
	 * @param \WC_Order $order The newly created order.
	 */
	public function persist_session_id_to_order( \WC_Order $order ): void {
		$session_id = $this->get_session_id_from_session();
		if ( '' === $session_id ) {
			return;
		}

		$this->persist_verified_session_id_to_order( $session_id, $order );
	}

	/**
	 * Persist an explicitly trusted response-backed session ID on an order.
	 *
	 * @internal
	 *
	 * @param string    $session_id Response-backed session ID.
	 * @param \WC_Order $order      The order to update.
	 * @return void
	 */
	public function persist_verified_session_id_to_order( string $session_id, \WC_Order $order ): void {
		if ( '' === $session_id ) {
			return;
		}

		$order->update_meta_data( self::ORDER_BLACKBOX_SESSION_ID_KEY, $session_id );
		$order->save_meta_data();

		FraudProtectionController::log(
			'info',
			sprintf(
				'Persisted session ID to order meta: order=%d',
				$order->get_id()
			)
		);
	}

	/**
	 * Verify a session and return the final decision.
	 *
	 * Resolves payment data, collects session/order data, calls the Blackbox
	 * verify API, and applies the decision.
	 *
	 * Fail-open: Never throws. An error that ends verification returns ALLOW,
	 * or the action of a merchant rule that matched before the error.
	 *
	 * @param mixed  $session_id   The submitted Blackbox session ID.
	 * @param string $source       Stable application-defined ASCII caller identifier, capped at 32 characters.
	 * @param int    $order_id     The WooCommerce order ID (0 for pre-order flows).
	 * @param array  $request_data Request data containing payment_method and payment_data.
	 * @return FraudDecision The final decision: Allow or Block.
	 */
	public function verify_session( mixed $session_id, string $source, int $order_id = 0, array $request_data = array() ): FraudDecision {
		$this->last_verified_session_id = '';
		// Reuse the bounded source so filters, logs, requests, and stored rows agree.
		$source = mb_substr( $source, 0, 32 );

		$normalized_session_id = $this->session_id_normalizer->normalize( $session_id );

		try {
			/**
			 * Filters whether to skip verification by supplying the fraud decision.
			 *
			 * Returning a {@see SuppliedDecision} with an actionable decision applies
			 * it and its optional order session ID, unless a merchant rule matches the
			 * current request: the rule's action then applies instead, except for a
			 * decision created with `$apply_merchant_rules` set to false. Any other
			 * return verifies normally.
			 *
			 * @since 0.1.0
			 * @since 0.1.6 Skipping requires returning the decision to apply; a truthy return no longer skips.
			 * @since 0.1.9 The filter value carries the decision and optional response-backed order session ID.
			 * @since 0.4.0 A matching merchant rule takes priority over the supplied decision.
			 *
			 * @param SuppliedDecision|false $supplied_decision The earlier result to apply. Default false.
			 * @param string                 $source            Source identifier (e.g. 'blocks_checkout').
			 * @param array                  $request_data      Request data with payment_method, payment_data, etc.
			 * @param string                 $session_id        The Blackbox session ID being verified.
			 */
			$supplied = apply_filters( 'woocommerce_fraud_protection_skip_session_verify', false, $source, $request_data, $normalized_session_id );

			if ( $supplied instanceof SuppliedDecision && in_array( $supplied->decision, FraudDecision::ACTIONABLE, true ) ) {
				FraudProtectionController::log(
					'info',
					sprintf( 'Decision supplied by `woocommerce_fraud_protection_skip_session_verify` filter for source: %s', $source ),
					array(
						'event_source' => $source,
						'session_id'   => $normalized_session_id,
						'order_id'     => $order_id,
						'decision'     => $supplied->decision->value,
					)
				);

				$has_session_id_for_order = null !== $supplied->session_id_for_order && '' !== $supplied->session_id_for_order;
				$decision                 = ! $supplied->apply_merchant_rules ? $supplied->decision : $this->apply_merchant_rules_to_supplied_decision(
					$supplied->decision,
					// Only a response-backed ID identifies the earlier verification; the submitted one may not.
					$has_session_id_for_order ? $supplied->session_id_for_order : '',
					$source,
					$order_id,
					$request_data
				);

				if ( $has_session_id_for_order && $order_id > 0 ) {
					try {
						$this->store_session_id_in_order( $supplied->session_id_for_order, $order_id );
					} catch ( \Throwable ) {
						return $decision;
					}
				}

				return $decision;
			}

			// For the miscall warning below; the declared filter type is a
			// contract a miscalling consumer can break.
			$returned = $supplied instanceof SuppliedDecision ? $supplied->decision->value : get_debug_type( $supplied );

			if ( false !== $supplied ) {
				FraudProtectionController::log(
					'warning',
					'`woocommerce_fraud_protection_skip_session_verify` filter returned a non-decision; verifying',
					array(
						'event_source' => $source,
						'session_id'   => $normalized_session_id,
						'filter'       => 'woocommerce_fraud_protection_skip_session_verify',
						'returned'     => $returned,
					)
				);
			}
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'`woocommerce_fraud_protection_skip_session_verify` filter threw',
				array(
					'event_source'      => $source,
					'session_id'        => $normalized_session_id,
					'filter'            => 'woocommerce_fraud_protection_skip_session_verify',
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
					'exception_file'    => $e->getFile(),
					'exception_line'    => $e->getLine(),
				),
				true
			);
		}

		// Resolve payment data (fail-open).
		$payment_data                   = null;
		$payment_gateway_plugin_version = '';
		try {
			$payment_data = $this->payment_data_resolver->resolve(
				$request_data['payment_method'] ?? '',
				$request_data['payment_data'] ?? array()
			);
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Payment data resolution failed',
				array(
					'event_source'      => $source,
					'session_id'        => $normalized_session_id,
					'order_id'          => $order_id,
					'payment_type'      => is_string( $request_data['payment_method'] ?? null ) ? $request_data['payment_method'] : '',
					'hook'              => 'payment_data_resolution',
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
					'exception_file'    => $e->getFile(),
					'exception_line'    => $e->getLine(),
				),
				true
			);
		}

		try {
			$payment_method = $request_data['payment_method'] ?? '';
			if ( is_string( $payment_method ) ) {
				$payment_gateway_plugin_version = $this->payment_data_resolver->resolve_gateway_plugin_version( $payment_method );
			}
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Payment gateway plugin version resolution failed',
				array(
					'event_source'      => $source,
					'session_id'        => $normalized_session_id,
					'order_id'          => $order_id,
					'payment_type'      => is_string( $payment_method ) ? $payment_method : '',
					'hook'              => 'payment_gateway_plugin_version_resolution',
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
					'exception_file'    => $e->getFile(),
					'exception_line'    => $e->getLine(),
				)
			);
		}

		// Collect data, call API, apply decision (fail-open). A merchant rule
		// that matched before an error still decides the attempt.
		$matched_rule = null;
		try {
			$payload = $this->data_collector->get_collected_data( $order_id );

			$payload['source']                         = $source;
			$payload['payment']                        = $payment_data?->to_array();
			$payload['payment_gateway_plugin_version'] = $payment_gateway_plugin_version;

			if ( '' === $normalized_session_id ) {
				$session                     = is_array( $payload['session'] ?? null ) ? $payload['session'] : array();
				$session['session_id_error'] = SessionIdError::from_request_data( $request_data );
				$payload['session']          = $session;
			}

			$verification = $this->decision_handler->prepare_verification( $payload );
			$matched_rule = $verification['matched_rule'];
			$payload      = array_merge( $payload, $verification['context'] );

			$result = $this->api_client->verify( $normalized_session_id, $payload );

			// Only a session ID returned by Blackbox becomes association state.
			// Persist it before decision handling so an empty result clears current
			// state even if a later handler fails open.
			$this->update_session_id_association( $result->session_id, $order_id, $source );

			$decision = $this->decision_handler->apply_decision( $result, $payload, $matched_rule );

			$this->last_verified_session_id = $result->session_id;
		} catch ( \Throwable $e ) {
			$log_context = array(
				'event_source'      => $source,
				'session_id'        => $normalized_session_id,
				'order_id'          => $order_id,
				'hook'              => 'session_verify',
				'exception_class'   => $e::class,
				'exception_message' => $e->getMessage(),
				'exception_file'    => $e->getFile(),
				'exception_line'    => $e->getLine(),
			);

			if ( is_null( $matched_rule ) ) {
				FraudProtectionController::log( 'error', 'Session verification failed, allowing', $log_context, true );
				return FraudDecision::Allow;
			}

			FraudProtectionController::log(
				'error',
				'Session verification failed, applying the matched merchant rule',
				array_merge(
					$log_context,
					array(
						'matched_rule_id' => $matched_rule->id,
						'final_decision'  => $matched_rule->action->value,
					)
				),
				true
			);
			return $matched_rule->action;
		}

		return $decision;
	}

	/**
	 * Apply the merchant rules to a supplied decision.
	 *
	 * The earlier verification that produced the decision may have run before the attempt's
	 * final details existed, such as a payment request sent from the cart before the shopper
	 * entered a billing email. A rule that matches the current details takes priority, as it
	 * does over a new decision, and is recorded with the supplied decision as the one received.
	 * An error before a rule matched keeps the supplied decision; once a rule matched, the decision
	 * handler returns its action even if applying it fails.
	 *
	 * @param FraudDecision $supplied_decision The supplied decision.
	 * @param string        $session_id        The response-backed session ID of the earlier verification, or an empty string.
	 * @param string        $source            The bounded verification source.
	 * @param int           $order_id          The WooCommerce order ID (0 for pre-order flows).
	 * @param array         $request_data      Request data with payment_method and payment_data.
	 * @return FraudDecision The matching rule's action, or the supplied decision.
	 */
	private function apply_merchant_rules_to_supplied_decision( FraudDecision $supplied_decision, string $session_id, string $source, int $order_id, array $request_data ): FraudDecision {
		try {
			$payload            = $this->data_collector->get_collected_data( $order_id );
			$payload['source']  = $source;
			$payload['payment'] = array( 'gateway' => is_string( $request_data['payment_method'] ?? null ) ? $request_data['payment_method'] : '' );

			return $this->decision_handler->apply_rules_to_supplied_decision( $supplied_decision, $session_id, $payload ) ?? $supplied_decision;
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Applying merchant rules to a supplied decision failed; keeping the supplied decision',
				array(
					'event_source'      => $source,
					'session_id'        => $session_id,
					'order_id'          => $order_id,
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
					'exception_file'    => $e->getFile(),
					'exception_line'    => $e->getLine(),
				),
				true
			);

			return $supplied_decision;
		}
	}

	/**
	 * The effective session ID of the last completed verification.
	 *
	 * The ID the verification resolved, also when storing it failed — the one
	 * its outcome is attached to. A caller recording a verification it asked for must key the
	 * record by this ID, not by the one it sent.
	 *
	 * @since 0.1.6
	 *
	 * @return string The acceptable response session ID, or an empty string.
	 */
	public function last_verified_session_id(): string {
		return $this->last_verified_session_id;
	}

	/**
	 * Clear the session ID that the WC session keeps for the next shortcode checkout order.
	 *
	 * A shortcode checkout that is not verified calls this, so that
	 * persist_session_id_to_order() doesn't give its order the session ID
	 * of an earlier verification in the same WC session.
	 *
	 * @internal
	 *
	 * @return void
	 */
	public function clear_session_id_from_session(): void {
		$this->store_session_id_in_session( '' );
	}

	/**
	 * Store a session ID in the WC session for the next shortcode checkout order.
	 *
	 * A checkout submission that reuses the decision of an earlier verification of the same
	 * attempt calls this, so that persist_session_id_to_order() gives its order the session ID
	 * that the verification would have stored.
	 *
	 * @internal
	 *
	 * @param string $session_id The session ID that the earlier verification resolved.
	 * @return void
	 */
	public function store_reused_session_id_in_session( string $session_id ): void {
		$this->store_session_id_in_session( $session_id );
	}

	/**
	 * Remove the session ID stored on an order.
	 *
	 * A block checkout that is not verified calls this, because WooCommerce can
	 * reuse the order of an earlier attempt, which already carries that attempt's
	 * session ID.
	 *
	 * @internal
	 *
	 * @param \WC_Order $order The order to clear.
	 * @return void
	 */
	public function clear_session_id_from_order( \WC_Order $order ): void {
		if ( '' === $order->get_meta( self::ORDER_BLACKBOX_SESSION_ID_KEY ) ) {
			return;
		}

		$order->delete_meta_data( self::ORDER_BLACKBOX_SESSION_ID_KEY );
		$order->save_meta_data();
	}

	/**
	 * Update the Blackbox session ID association in order meta and the WC session.
	 *
	 * Saves to order meta when an order already exists (blocks checkout,
	 * pay-for-order). Always saves to WC session so the deferred hook
	 * can pick it up for shortcode checkout.
	 *
	 * Fail-open: each write is independent. An error is logged and the other
	 * write and verification continue, since the decision doesn't depend on
	 * the stored association.
	 *
	 * @param string $session_id The Blackbox session ID.
	 * @param int    $order_id   The WooCommerce order ID (0 for pre-order flows).
	 * @param string $source     The bounded verification source, for the log.
	 */
	private function update_session_id_association( string $session_id, int $order_id, string $source ): void {
		try {
			$this->store_session_id_in_session( $session_id );
		} catch ( \Throwable $e ) {
			$this->log_session_id_storage_failure( $e, 'in the WooCommerce session', $session_id, $order_id, $source );
		}

		if ( $order_id > 0 ) {
			try {
				$this->store_session_id_in_order( $session_id, $order_id );
			} catch ( \Throwable $e ) {
				$this->log_session_id_storage_failure( $e, 'on the order', $session_id, $order_id, $source );
			}
		}
	}

	/**
	 * Log a failure to store the verified session ID.
	 *
	 * @param \Throwable $e          The error.
	 * @param string     $target     Where the ID was being stored, for the message.
	 * @param string     $session_id The Blackbox session ID.
	 * @param int        $order_id   The WooCommerce order ID (0 for pre-order flows).
	 * @param string     $source     The bounded verification source.
	 */
	private function log_session_id_storage_failure( \Throwable $e, string $target, string $session_id, int $order_id, string $source ): void {
		FraudProtectionController::log(
			'error',
			sprintf( 'Storing the verified session ID %s failed; continuing verification', $target ),
			array(
				'event_source'      => $source,
				'session_id'        => $session_id,
				'order_id'          => $order_id,
				'hook'              => 'session_id_association',
				'exception_class'   => $e::class,
				'exception_message' => $e->getMessage(),
				'exception_file'    => $e->getFile(),
				'exception_line'    => $e->getLine(),
			),
			true
		);
	}

	/**
	 * Store the Blackbox session ID on an existing order.
	 *
	 * @param string $session_id The Blackbox session ID.
	 * @param int    $order_id   The WooCommerce order ID.
	 */
	private function store_session_id_in_order( string $session_id, int $order_id ): void {
		$order = wc_get_order( $order_id );

		if ( $order instanceof \WC_Order ) {
			$order->update_meta_data( self::ORDER_BLACKBOX_SESSION_ID_KEY, $session_id );
			$order->save_meta_data();
		}
	}

	/**
	 * Store the Blackbox session ID in the WC session.
	 *
	 * @param string $session_id The Blackbox session ID.
	 */
	private function store_session_id_in_session( string $session_id ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session instanceof \WC_Session ) {
			return;
		}

		WC()->session->set( self::ORDER_BLACKBOX_SESSION_ID_KEY, $session_id );
	}

	/**
	 * Retrieve the Blackbox session ID from the WC session.
	 *
	 * @return string The session ID, or empty string if unavailable.
	 */
	private function get_session_id_from_session(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->session instanceof \WC_Session ) {
			return '';
		}

		$session_id = WC()->session->get( self::ORDER_BLACKBOX_SESSION_ID_KEY, '' );

		return is_string( $session_id ) ? $session_id : '';
	}
}
