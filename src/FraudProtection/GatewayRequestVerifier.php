<?php
/**
 * GatewayRequestVerifier class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\FraudProtection;

use Automattic\WooCommerce\FraudProtection\Schemas\FraudDecision;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\GatewayNativeSupport;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\FraudProtectionController;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\GatewayIdPattern;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionIdError;
use Automattic\WooCommerce\Proxies\LegacyProxy;

defined( 'ABSPATH' ) || exit;

/**
 * Verifies a payment gateway's own requests and reuses their decisions for the submissions that complete them.
 *
 * For a request that the gateway handles itself before the WooCommerce submission, such as
 * a create-order or setup-intent call:
 *
 * - {@see verify_request()} verifies the request with {@see SessionVerifier} and returns a
 *   {@see VerifiedRequest}.
 * - {@see VerifiedRequest::reuse_decision_for()} keeps the decision for reuse, with a reference
 *   the gateway's server created in that request.
 * - {@see register_reference_reader()} tells the plugin how to read that reference from the
 *   gateway's later submissions. The submission that carries it gets the kept decision instead of a new
 *   verification, so the attempt is scored once.
 *
 * A gateway's reference reader always takes precedence over the plugin's built-in
 * compatibility layer for that gateway, whatever the order of registration.
 *
 * Resolve it from the WooCommerce container with
 * `wc_get_container()->get( GatewayRequestVerifier::class )` rather than constructing it:
 * the container supplies its dependencies through `init()`.
 *
 * @since 0.4.0
 */
class GatewayRequestVerifier {

	/**
	 * WooCommerce session key of the reusable decision records, keyed by the pattern of the reference reader that reads them.
	 */
	private const REUSABLE_DECISIONS_SESSION_KEY = '_wc_fraud_protection_reusable_decisions';

	/**
	 * Session verifier instance.
	 *
	 * @var SessionVerifier
	 */
	private SessionVerifier $session_verifier;

	/**
	 * Session ID normalizer.
	 *
	 * @var SessionIdNormalizer
	 */
	private SessionIdNormalizer $session_id_normalizer;

	/**
	 * Legacy proxy instance.
	 *
	 * @var LegacyProxy
	 */
	private LegacyProxy $legacy_proxy;

	/**
	 * Reference readers registered through {@see register_reference_reader()}, keyed by gateway ID pattern.
	 *
	 * @var array<string, callable>
	 */
	private array $reference_readers = array();

	/**
	 * Reference readers of the plugin's compatibility layers, keyed by gateway ID pattern, with the features
	 * each one implements and the gateways whose declarations cover it.
	 *
	 * @var array<string, array{features: string[], covering_gateway_ids: string[], reader: callable}>
	 */
	private array $compatibility_reference_readers = array();

	/**
	 * Verification sources registered through {@see register_compatibility_source_used_up_by_earlier_decisions()}.
	 *
	 * @var string[]
	 */
	private array $sources_used_up_by_earlier_decisions = array();

	/**
	 * Native gateway support checker.
	 *
	 * @var GatewayNativeSupport
	 */
	private GatewayNativeSupport $native_support;

	/**
	 * Initialize with dependencies.
	 *
	 * @internal
	 *
	 * @param SessionVerifier      $session_verifier      The session verifier instance.
	 * @param SessionIdNormalizer  $session_id_normalizer The session ID normalizer.
	 * @param LegacyProxy          $legacy_proxy          The legacy proxy instance.
	 * @param GatewayNativeSupport $native_support        Native gateway support checker.
	 */
	final public function init( SessionVerifier $session_verifier, SessionIdNormalizer $session_id_normalizer, LegacyProxy $legacy_proxy, GatewayNativeSupport $native_support ): void {
		$this->session_verifier      = $session_verifier;
		$this->session_id_normalizer = $session_id_normalizer;
		$this->legacy_proxy          = $legacy_proxy;
		$this->native_support        = $native_support;
	}

	/**
	 * Register the filter that supplies reusable decisions.
	 *
	 * @internal
	 */
	public function register(): void {
		add_filter( 'woocommerce_fraud_protection_skip_session_verify', array( $this, 'supply_reused_decision' ), 10, 3 );
	}

	/**
	 * Verify a request that the gateway handles itself.
	 *
	 * Call it before acting on the request, after your own nonce and permission checks. Stop the
	 * request when {@see VerifiedRequest::is_blocked()} is true, with the message from
	 * {@see BlockedSessionMessage}. Fail-open: like {@see SessionVerifier::verify_session()}, it
	 * never throws, and errors produce an Allow decision.
	 *
	 * @param string $source       Stable ASCII identifier of the request, 32 characters at most, such as `my_gateway_create_order`.
	 * @param string $gateway_id   ID of the gateway the request pays with.
	 * @param array  $payment_data Gateway fields that describe the payment instrument, passed to the resolved-payment-data filter.
	 * @param int    $order_id     The WooCommerce order the request pays for, or 0 before the order exists.
	 * @param mixed  $session_id   The session ID the browser sent. Null reads it, or the reason the browser reports for a missing one, from the request body under {@see SessionVerifier::SESSION_ID_FIELD}: a form field, or a top-level property of a JSON body.
	 * @return VerifiedRequest The decision, which the submission that completes the attempt can reuse.
	 *
	 * @since 0.4.0
	 */
	public function verify_request( string $source, string $gateway_id, array $payment_data = array(), int $order_id = 0, mixed $session_id = null ): VerifiedRequest {
		$request_data = array(
			'payment_method' => $gateway_id,
			'payment_data'   => $payment_data,
		);

		if ( null === $session_id ) {
			// A browser without a session ID sends only the reason for it.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verification is the caller's responsibility.
			if ( array_key_exists( SessionVerifier::SESSION_ID_FIELD, $_POST ) || array_key_exists( SessionIdError::FIELD, $_POST ) ) {
				$session_id = ( new ClassicFormRequestData() )->get_submitted_session_id();
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verification is the caller's responsibility.
				$session_id_sent = array_key_exists( SessionVerifier::SESSION_ID_FIELD, $_POST );
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verification is the caller's responsibility. Strings are unslashed and sanitized below.
				$session_id_error = is_string( $_POST[ SessionIdError::FIELD ] ?? null ) ? wp_unslash( $_POST[ SessionIdError::FIELD ] ) : null;
				$request_data     = self::add_session_id_error( $request_data, $session_id_sent, $session_id_error );
			} else {
				return $this->verify_compatibility_request( $source, $gateway_id, $payment_data, $this->get_json_body(), $order_id );
			}
		}

		return $this->verify( $source, $gateway_id, $order_id, $session_id, $request_data );
	}

	/**
	 * Verify a request of a compatibility layer whose body the gateway already decoded.
	 *
	 * Reads the session ID, and the reason the browser reports for a missing one, from the
	 * top level of `$request_body`, as {@see verify_request()} does from a JSON body. For a
	 * gateway that decodes a JSON body sent without the JSON content type.
	 *
	 * @internal
	 *
	 * @param string $source       Stable ASCII identifier of the request, as for {@see verify_request()}.
	 * @param string $gateway_id   ID of the gateway the request pays with.
	 * @param array  $payment_data Gateway fields that describe the payment instrument.
	 * @param array  $request_body The decoded request body.
	 * @param int    $order_id     The WooCommerce order the request pays for, or 0 before the order exists.
	 * @param array  $request_data Other request data for the verification, such as fields that skip-filter callbacks received before the layer verified through this class. `payment_method`, `payment_data` and the reason for a missing session ID are always set from the other arguments.
	 * @return VerifiedRequest The decision, which the submission that completes the attempt can reuse.
	 */
	public function verify_compatibility_request( string $source, string $gateway_id, array $payment_data, array $request_body, int $order_id = 0, array $request_data = array() ): VerifiedRequest {
		unset( $request_data[ SessionIdError::FIELD ] );
		$request_data = self::add_session_id_error(
			array_merge(
				$request_data,
				array(
					'payment_method' => $gateway_id,
					'payment_data'   => $payment_data,
				)
			),
			array_key_exists( SessionVerifier::SESSION_ID_FIELD, $request_body ),
			$request_body[ SessionIdError::FIELD ] ?? null
		);

		// An explicit null stays null, which the normalizer reports apart from a missing session ID.
		$session_id = array_key_exists( SessionVerifier::SESSION_ID_FIELD, $request_body ) ? $request_body[ SessionVerifier::SESSION_ID_FIELD ] : '';

		return $this->verify( $source, $gateway_id, $order_id, $session_id, $request_data );
	}

	/**
	 * Add the reason for a missing session ID to the verification's request data.
	 *
	 * @param array $request_data     Request data with payment_method and payment_data.
	 * @param bool  $session_id_sent  Whether the request carries the session ID field.
	 * @param mixed $session_id_error The reason the browser reports for a missing session ID.
	 * @return array The request data.
	 */
	private static function add_session_id_error( array $request_data, bool $session_id_sent, mixed $session_id_error ): array {
		if ( is_string( $session_id_error ) ) {
			$request_data[ SessionIdError::FIELD ] = sanitize_key( $session_id_error );
		} elseif ( ! $session_id_sent ) {
			// The plugin's scripts always send the session ID or the reason it is missing, so they did not handle this request.
			$request_data[ SessionIdError::FIELD ] = SessionIdError::NOT_SUBMITTED;
		}

		return $request_data;
	}

	/**
	 * Verify a request and prepare its decision for reuse.
	 *
	 * @param string $source       Stable ASCII identifier of the request.
	 * @param string $gateway_id   ID of the gateway the request pays with.
	 * @param int    $order_id     The WooCommerce order the request pays for, or 0.
	 * @param mixed  $session_id   The session ID the browser sent.
	 * @param array  $request_data Request data for the verification.
	 * @return VerifiedRequest The decision, which the submission that completes the attempt can reuse.
	 */
	private function verify( string $source, string $gateway_id, int $order_id, mixed $session_id, array $request_data ): VerifiedRequest {
		$decision            = $this->session_verifier->verify_session( $session_id, $source, $order_id, $request_data );
		$verified_session_id = $this->session_verifier->last_verified_session_id();
		// The skip filter receives the bounded source, so the record keeps the same value.
		$source = mb_substr( $source, 0, 32 );
		// The decision is for the cart as it was verified, not as it is when the decision is kept.
		$cart_hash = $this->get_verified_cart_items_hash( $source, $gateway_id );

		return new VerifiedRequest(
			$decision,
			fn( string $reference ): bool => $this->store_reusable_decision( $gateway_id, $source, $decision, $verified_session_id, $reference, $cart_hash )
		);
	}

	/**
	 * Get the hash of the cart items that a request was verified with.
	 *
	 * @param string $source     Verification source of the request.
	 * @param string $gateway_id ID of the gateway the request pays with.
	 * @return string|null The hash, or null when it can't be computed and the decision can't be kept.
	 */
	private function get_verified_cart_items_hash( string $source, string $gateway_id ): ?string {
		try {
			return self::get_cart_items_hash();
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Hashing the verified cart items failed; the request decision will not be kept',
				array(
					'event_source'      => $source,
					'payment_type'      => $gateway_id,
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				),
				true
			);

			return null;
		}
	}

	/**
	 * Decode the current request's body when it is JSON.
	 *
	 * @return array The decoded top-level object, or an empty array.
	 */
	private function get_json_body(): array {
		$content_type = isset( $_SERVER['CONTENT_TYPE'] ) && is_string( $_SERVER['CONTENT_TYPE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ) ) ) : '';
		if ( ! str_contains( $content_type, 'application/json' ) ) {
			return array();
		}

		$raw  = $this->legacy_proxy->call_function( 'file_get_contents', 'php://input' );
		$body = is_string( $raw ) ? json_decode( $raw, true ) : null;

		return is_array( $body ) ? $body : array();
	}

	/**
	 * Register how to read the reference of a reusable decision from the gateway's later submissions.
	 *
	 * Call it once while your plugin loads. Before the plugin verifies a checkout, Pay for order
	 * or payment-method submission paid with a gateway that `$gateway_id` matches, it calls
	 * `$reference_reader` with the submission's payment data, its full request data, its
	 * verification source, and the source of the request whose decision is kept. Return the
	 * reference that the submission carries, or an empty string, for example to keep the decision
	 * of one kind of request from a kind of submission that it does not complete.
	 * When it matches the reference passed to the last {@see VerifiedRequest::reuse_decision_for()}
	 * call for a gateway that `$gateway_id` matches, and the cart items have not changed since the
	 * request was verified, the submission reuses that decision instead of being verified, and the
	 * decision is used up. A submission with the same source as the earlier request never reuses it.
	 *
	 * End `$gateway_id` with `*` to match every gateway whose ID starts with the text before it,
	 * such as `my_gateway_*` for one gateway per payment method. The matched gateways then share
	 * one reusable decision, so a request verified for one of them can complete with another.
	 * An exact gateway ID takes precedence over a pattern, and a longer pattern over a shorter one.
	 * A later call with the same `$gateway_id` replaces the reader.
	 *
	 * @param string   $gateway_id       ID of the gateway, as in the submission's payment method, or a prefix followed by `*`.
	 * @param callable $reference_reader Receives `array $payment_data, array $request_data, string $source, string $kept_source` and returns the reference as a string.
	 *
	 * @since 0.4.0
	 */
	public function register_reference_reader( string $gateway_id, callable $reference_reader ): void {
		$this->reference_readers[ $gateway_id ] = $reference_reader;
	}

	/**
	 * Register the reference reader of one of the plugin's compatibility layers.
	 *
	 * It runs only while no reader from {@see register_reference_reader()} matches the submission's
	 * gateway and not all of `$features` are declared, each by that gateway or a covering
	 * gateway, so a gateway's native integration always replaces it,
	 * whichever registers first. A layer that stands aside for some of its flows on fewer
	 * declarations checks them in its reader, which receives the submission's source.
	 *
	 * @internal
	 *
	 * @param string   $gateway_id              ID of the gateway, or a prefix followed by `*`, as for {@see register_reference_reader()}.
	 * @param string[] $features               The {@see FraudProtectionFeature} values the compatibility layer implements for the gateway. Without any, the reader never stands aside.
	 * @param callable $reference_reader        Same contract as for {@see register_reference_reader()}.
	 * @param string   ...$covering_gateway_ids Gateways whose declarations also cover `$gateway_id`, such as the main gateway of its family.
	 */
	public function register_compatibility_reference_reader( string $gateway_id, array $features, callable $reference_reader, string ...$covering_gateway_ids ): void {
		$this->compatibility_reference_readers[ $gateway_id ] = array(
			'features'             => array_values( array_filter( $features, 'is_string' ) ),
			'covering_gateway_ids' => $covering_gateway_ids,
			'reader'               => $reference_reader,
		);
	}

	/**
	 * Use up the decisions kept for a compatibility layer's requests even when an earlier callback decides the submission.
	 *
	 * Without this, a submission that an earlier `woocommerce_fraud_protection_skip_session_verify`
	 * callback already supplied a decision for leaves the kept decision in place. With it, a kept
	 * decision of a request with `$source` is used up by the submission that carries its reference,
	 * and the earlier callback's decision stands.
	 *
	 * @internal
	 *
	 * @param string $source Verification source of the compatibility layer's request.
	 */
	public function register_compatibility_source_used_up_by_earlier_decisions( string $source ): void {
		if ( ! in_array( $source, $this->sources_used_up_by_earlier_decisions, true ) ) {
			$this->sources_used_up_by_earlier_decisions[] = $source;
		}
	}

	/**
	 * Find the reference reader for a gateway's submissions.
	 *
	 * @param string $gateway_id The submission's gateway.
	 * @return array{pattern: string, reader: callable}|null The best-matching gateway reader, else a compatibility layer's that the gateway has not replaced, with the pattern it is registered under.
	 */
	private function find_reference_reader( string $gateway_id ): ?array {
		$pattern = GatewayIdPattern::find_best_match( array_keys( $this->reference_readers ), $gateway_id );
		if ( null !== $pattern ) {
			return array(
				'pattern' => $pattern,
				'reader'  => $this->reference_readers[ $pattern ],
			);
		}

		$pattern = GatewayIdPattern::find_best_match( array_keys( $this->compatibility_reference_readers ), $gateway_id );
		if ( null === $pattern ) {
			return null;
		}

		$compatibility = $this->compatibility_reference_readers[ $pattern ];
		$match         = array(
			'pattern' => $pattern,
			'reader'  => $compatibility['reader'],
		);

		if ( array() === $compatibility['features'] ) {
			return $match;
		}

		foreach ( $compatibility['features'] as $feature ) {
			if ( ! $this->native_support->declared( $feature, $gateway_id, ...$compatibility['covering_gateway_ids'] ) ) {
				return $match;
			}
		}

		return null;
	}

	/**
	 * Get the key of a gateway's reusable decision record.
	 *
	 * Gateways matched by the same reference reader share one record, so a request verified for
	 * one of them can be completed by a submission with another.
	 *
	 * @param string $gateway_id The gateway ID.
	 * @return string The pattern of the gateway's reference reader, or the gateway ID when no reader matches it.
	 */
	private function get_record_key( string $gateway_id ): string {
		return $this->find_reference_reader( $gateway_id )['pattern'] ?? $gateway_id;
	}

	/**
	 * Supply a reusable decision to the submission that carries its reference.
	 *
	 * What an earlier callback returned always stands. The decision it would replace is still used
	 * up when it was kept for a source registered through
	 * {@see register_compatibility_source_used_up_by_earlier_decisions()}.
	 *
	 * @internal
	 *
	 * @param mixed $supplied_decision The filter's default (false), or what an earlier callback returned.
	 * @param mixed $source            Verification source of the submission.
	 * @param mixed $request_data      Request data with payment_method and payment_data.
	 * @return mixed The reused decision, or the incoming value to verify normally.
	 */
	public function supply_reused_decision( $supplied_decision, $source, $request_data ) {
		$decided_earlier = false !== $supplied_decision;
		if ( ( $decided_earlier && array() === $this->sources_used_up_by_earlier_decisions ) || ! is_string( $source ) || ! is_array( $request_data ) ) {
			return $supplied_decision;
		}

		$gateway_id = $request_data['payment_method'] ?? null;
		if ( ! is_string( $gateway_id ) || ! function_exists( 'WC' ) || ! WC()->session ) {
			return $supplied_decision;
		}

		$reference_reader = $this->find_reference_reader( $gateway_id );
		if ( null === $reference_reader ) {
			return $supplied_decision;
		}

		$record_key = $reference_reader['pattern'];

		try {
			$records = $this->get_reusable_decisions();
			$record  = $this->validate_record( $records[ $record_key ] ?? null );
			if ( null === $record ) {
				if ( isset( $records[ $record_key ] ) ) {
					unset( $records[ $record_key ] );
					$this->set_reusable_decisions( $records );
				}
				return $supplied_decision;
			}

			if (
				$record['source'] === $source
				|| ( $decided_earlier && ! in_array( $record['source'], $this->sources_used_up_by_earlier_decisions, true ) )
			) {
				return $supplied_decision;
			}

			$payment_data = is_array( $request_data['payment_data'] ?? null ) ? $request_data['payment_data'] : array();
			$reference    = $reference_reader['reader']( $payment_data, $request_data, $source, $record['source'] );
			if ( ! is_string( $reference ) || '' === $reference || ! hash_equals( $record['reference'], $reference ) ) {
				return $supplied_decision;
			}

			// One use only: the decision belongs to this attempt alone.
			unset( $records[ $record_key ] );
			$this->set_reusable_decisions( $records );

			if ( $decided_earlier ) {
				return $supplied_decision;
			}

			// Changed cart items make a new attempt, which is verified normally.
			if ( self::get_cart_items_hash() !== $record['cart_hash'] ) {
				return $supplied_decision;
			}

			return new SuppliedDecision( $record['decision'], $record['session_id'] );
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Reusing a request decision failed; the submission will be verified',
				array(
					'event_source'      => $source,
					'payment_type'      => $gateway_id,
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				),
				true
			);

			return $supplied_decision;
		}
	}

	/**
	 * Store the session ID of a kept decision on an order that the gateway creates and pays itself.
	 *
	 * For an order that your plugin creates from the cart and pays without a WooCommerce checkout,
	 * Pay for order or payment-method submission, such as one placed directly from a payment
	 * button. When `$reference` matches the reference passed to the last
	 * {@see VerifiedRequest::reuse_decision_for()} call for a gateway that `$gateway_id` matches,
	 * the session ID of that verification is stored on the order, as it is for an order whose
	 * submission reuses the decision, so the order is linked to the verification of its attempt.
	 *
	 * It doesn't apply the decision, which your plugin enforced when it verified the request, and
	 * the decision stays kept for a submission that completes the same attempt later, such as the
	 * Pay for order submission of that order.
	 *
	 * @param string    $gateway_id ID of the gateway the order is paid with.
	 * @param string    $reference  The reference your server created when it verified the request, such as the ID of the order at your payment provider.
	 * @param \WC_Order $order      The order your plugin created.
	 * @return bool Whether the reference matched the kept decision and its session ID was written to the order's metadata.
	 *
	 * @since 0.4.0
	 */
	public function store_session_id_on_order( string $gateway_id, string $reference, \WC_Order $order ): bool {
		try {
			if ( '' === $reference || ! function_exists( 'WC' ) || ! WC()->session ) {
				return false;
			}

			$record = $this->validate_record( $this->get_reusable_decisions()[ $this->get_record_key( $gateway_id ) ] ?? null );
			if ( null === $record || ! hash_equals( $record['reference'], $reference ) ) {
				return false;
			}

			$this->session_verifier->persist_verified_session_id_to_order( $record['session_id'], $order );

			return true;
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Storing the session ID of a kept request decision on an order failed; the order will have no stored session',
				array(
					'payment_type'      => $gateway_id,
					'order_id'          => $order->get_id(),
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				),
				true
			);

			return false;
		}
	}

	/**
	 * Keep a decision with the reference that replaces the one it was kept with.
	 *
	 * For a gateway whose server exchanges the reference of the verified request for another one
	 * before the submission that completes the attempt, such as a setup token that is exchanged
	 * for a payment token. When `$reference` matches the reference passed to the last
	 * {@see VerifiedRequest::reuse_decision_for()} call for a gateway that `$gateway_id` matches,
	 * the decision is kept with `$new_reference` instead, so only a submission that carries
	 * `$new_reference` reuses it. The decision keeps the cart items it was verified with.
	 *
	 * @param string $gateway_id    ID of the gateway.
	 * @param string $reference     The reference the decision is kept with.
	 * @param string $new_reference The reference your server created in exchange for it.
	 * @return bool Whether the decision is now kept with `$new_reference`.
	 *
	 * @since 0.4.0
	 */
	public function move_kept_decision( string $gateway_id, string $reference, string $new_reference ): bool {
		try {
			if ( '' === $reference || '' === $new_reference || ! function_exists( 'WC' ) || ! WC()->session ) {
				return false;
			}

			$record_key = $this->get_record_key( $gateway_id );
			$records    = $this->get_reusable_decisions();
			$record     = $this->validate_record( $records[ $record_key ] ?? null );
			if ( null === $record || ! hash_equals( $record['reference'], $reference ) ) {
				return false;
			}

			$records[ $record_key ]['reference'] = $new_reference;
			$this->set_reusable_decisions( $records );

			FraudProtectionController::log(
				'info',
				'Moved a kept request decision to the reference that replaces it',
				array(
					'event_source' => $record['source'],
					'session_id'   => $record['session_id'],
					'payment_type' => $gateway_id,
				)
			);

			return true;
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Moving a kept request decision failed; the submission will be verified',
				array(
					'payment_type'      => $gateway_id,
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				),
				true
			);

			return false;
		}
	}

	/**
	 * Discard the decision kept for a gateway's submissions.
	 *
	 * For a compatibility layer whose other verifications of the same gateway replace the kept
	 * decision, as a new {@see VerifiedRequest::reuse_decision_for()} call would. The gateways
	 * that one reference reader pattern matches share the decision.
	 *
	 * @internal
	 *
	 * @param string $gateway_id ID of the gateway.
	 */
	public function discard_kept_decision( string $gateway_id ): void {
		try {
			if ( ! function_exists( 'WC' ) || ! WC()->session ) {
				return;
			}

			$records = $this->get_reusable_decisions();
			unset( $records[ $this->get_record_key( $gateway_id ) ] );
			$this->set_reusable_decisions( $records );
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Discarding a kept request decision failed',
				array(
					'payment_type'      => $gateway_id,
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Store or clear the gateway's reusable decision record.
	 *
	 * @param string        $gateway_id The gateway ID.
	 * @param string        $source     Verification source of the request.
	 * @param FraudDecision $decision   The decision for the request.
	 * @param string        $session_id The session ID the verification resolved.
	 * @param string        $reference  The reference the gateway's server created.
	 * @param string|null   $cart_hash  Hash of the cart items the request was verified with, or null when unknown.
	 * @return bool Whether a record was stored.
	 */
	private function store_reusable_decision( string $gateway_id, string $source, FraudDecision $decision, string $session_id, string $reference, ?string $cart_hash ): bool {
		try {
			if ( ! function_exists( 'WC' ) || ! WC()->session ) {
				return false;
			}

			$record_key = $this->get_record_key( $gateway_id );
			$records    = $this->get_reusable_decisions();
			unset( $records[ $record_key ] );

			$stored = '' !== $session_id && '' !== $reference && null !== $cart_hash && in_array( $decision, FraudDecision::ACTIONABLE, true );
			if ( $stored ) {
				$records[ $record_key ] = array(
					'source'     => $source,
					'session_id' => $session_id,
					'decision'   => $decision->value,
					'reference'  => $reference,
					'cart_hash'  => $cart_hash,
				);
			}

			$this->set_reusable_decisions( $records );

			if ( $stored ) {
				FraudProtectionController::log(
					'info',
					'Kept a request decision for the submission that completes the attempt',
					array(
						'event_source' => $source,
						'session_id'   => $session_id,
						'payment_type' => $gateway_id,
						'decision'     => $decision->value,
					)
				);
			}

			return $stored;
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Keeping a request decision failed; the submission will be verified',
				array(
					'event_source'      => $source,
					'payment_type'      => $gateway_id,
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				),
				true
			);

			return false;
		}
	}

	/**
	 * Validate a stored reusable decision record.
	 *
	 * @param mixed $stored The stored record.
	 * @return ?array{source: string, session_id: string, decision: FraudDecision, reference: string, cart_hash: string} The record, or null when it is unusable.
	 */
	private function validate_record( mixed $stored ): ?array {
		if ( ! is_array( $stored ) ) {
			return null;
		}

		$session_id = $this->session_id_normalizer->normalize_stored( $stored['session_id'] ?? null );
		$decision   = is_string( $stored['decision'] ?? null ) ? FraudDecision::tryFrom( $stored['decision'] ) : null;

		if (
			! is_string( $stored['source'] ?? null )
			|| '' === $session_id
			|| ! in_array( $decision, FraudDecision::ACTIONABLE, true )
			|| ! is_string( $stored['reference'] ?? null )
			|| '' === $stored['reference']
			|| ! is_string( $stored['cart_hash'] ?? null )
		) {
			return null;
		}

		return array(
			'source'     => $stored['source'],
			'session_id' => $session_id,
			'decision'   => $decision,
			'reference'  => $stored['reference'],
			'cart_hash'  => $stored['cart_hash'],
		);
	}

	/**
	 * Read the reusable decision records from the WooCommerce session.
	 *
	 * @return array<string, mixed>
	 */
	private function get_reusable_decisions(): array {
		$records = WC()->session->get( self::REUSABLE_DECISIONS_SESSION_KEY );

		return is_array( $records ) ? $records : array();
	}

	/**
	 * Write the reusable decision records to the WooCommerce session.
	 *
	 * @param array<string, mixed> $records The records, keyed as {@see get_record_key()} returns.
	 */
	private function set_reusable_decisions( array $records ): void {
		WC()->session->set( self::REUSABLE_DECISIONS_SESSION_KEY, array() === $records ? null : $records );
	}

	/**
	 * Get a hash of the current cart items and their quantities.
	 *
	 * Unlike `WC_Cart::get_cart_hash()`, it leaves out the total, which changes when shipping
	 * or taxes are calculated after the gateway's request. Each cart item key already identifies
	 * the product, its variation and its item data.
	 *
	 * @return string The hash, or an empty string without cart items.
	 */
	private static function get_cart_items_hash(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return '';
		}

		$quantities = array();
		foreach ( WC()->cart->get_cart() as $key => $item ) {
			$quantities[ (string) $key ] = is_array( $item ) && is_numeric( $item['quantity'] ?? null ) ? (float) $item['quantity'] : 0;
		}
		ksort( $quantities );

		return array() === $quantities ? '' : md5( (string) wp_json_encode( $quantities ) );
	}
}
