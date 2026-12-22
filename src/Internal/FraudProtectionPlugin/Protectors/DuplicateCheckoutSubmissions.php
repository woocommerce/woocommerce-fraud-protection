<?php
/**
 * DuplicateCheckoutSubmissions class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\Protectors;

use Automattic\WooCommerce\FraudProtection\Schemas\FraudDecision;
use Automattic\WooCommerce\FraudProtection\SessionIdNormalizer;
use Automattic\WooCommerce\FraudProtection\SessionVerifier;
use Automattic\WooCommerce\FraudProtection\SuppliedDecision;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\CartItemsHash;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\FraudProtectionController;

defined( 'ABSPATH' ) || exit;

/**
 * Gives a checkout submission that arrives twice the decision of its first verification.
 *
 * The plugin's checkout scripts start a new session after each checkout request, so they send
 * a new session ID with the next attempt. A checkout submission that sends an ID already
 * verified is treated as the same attempt reaching the server again, such as a gateway's script
 * that posts the checkout twice or a double click that gets past the form. The service rejects
 * a session ID that was already verified, so without this the second request would be blocked
 * while the first one goes on to pay.
 *
 * After the block or classic checkout verifies a submission, the decision is kept for the
 * session ID that the browser sent. The next submission of the same checkout that sends that
 * ID, from the same WooCommerce session, with the same gateway, cart items, and billing and
 * shipping details, gets the kept decision instead of a new verification. A matching merchant
 * rule still applies to it. A Store API request that pays an existing order is a new attempt
 * for that order: BlocksCheckoutProtector verifies it through verify_without_reuse() and keeps
 * no decision for it.
 *
 * The record is a transient rather than WooCommerce session data, because WooCommerce saves
 * the session only when the request ends: a second request that arrives while the first one
 * is still processing the payment would not see it. Requests that verify at the same moment
 * still both reach the service.
 *
 * Each decision is used up by the first later submission that this class answers for its
 * session ID, whether or not that submission matches, and expires after RECORD_TTL. So a
 * session ID that the browser sent can skip the service through this class once at most. A
 * submission that another callback already supplied a decision to, such as a gateway request's
 * kept decision, leaves the record in place: it didn't use the kept decision, and the record
 * stays bound to its session ID and attempt.
 */
class DuplicateCheckoutSubmissions {

	/**
	 * Prefix of the transient that keeps a decision, followed by the hash of the session ID.
	 */
	private const TRANSIENT_PREFIX = 'wc_fraud_protection_checkout_decision_';

	/**
	 * How long a decision is kept for a repeated submission, in seconds: 10 minutes.
	 *
	 * Long enough for a gateway that posts the checkout again after the shopper completes a
	 * step in its own window.
	 */
	private const RECORD_TTL = 600;

	/**
	 * Session ID normalizer.
	 *
	 * @var SessionIdNormalizer
	 */
	private SessionIdNormalizer $session_id_normalizer;

	/**
	 * Session verifier that verified the submissions.
	 *
	 * @var SessionVerifier
	 */
	private SessionVerifier $session_verifier;

	/**
	 * Whether a verification that must not reuse a kept decision is running.
	 *
	 * Set only during verify_without_reuse().
	 *
	 * @var bool
	 */
	private bool $reuse_excluded = false;

	/**
	 * Initialize with dependencies.
	 *
	 * @internal
	 *
	 * @param SessionIdNormalizer $session_id_normalizer The session ID normalizer.
	 * @param SessionVerifier     $session_verifier      The session verifier.
	 */
	final public function init( SessionIdNormalizer $session_id_normalizer, SessionVerifier $session_verifier ): void {
		$this->session_id_normalizer = $session_id_normalizer;
		$this->session_verifier      = $session_verifier;
	}

	/**
	 * Register the filter that supplies the kept decisions.
	 *
	 * It runs after the default priority, so a decision that another callback supplies, such as
	 * a gateway request's kept decision, stands.
	 *
	 * @internal
	 */
	public function register(): void {
		add_filter( 'woocommerce_fraud_protection_skip_session_verify', array( $this, 'supply_kept_decision' ), 20, 4 );
	}

	/**
	 * Keep the decision of a verified checkout submission for the same submission arriving again.
	 *
	 * Nothing is kept unless the verification completed and the service returned the session ID
	 * that the browser sent, which is the evidence that it scored this attempt. A supplied decision
	 * or a fail-open Allow leaves no verified session ID, so it isn't kept.
	 *
	 * Call it right after {@see SessionVerifier::verify_session()} returns the decision, so the
	 * verifier's last verified session ID is the one of this submission.
	 *
	 * @param string        $source               Verification source of the submission.
	 * @param mixed         $submitted_session_id The session ID the browser sent.
	 * @param FraudDecision $decision             The decision applied to the submission.
	 * @param array         $request_data         Request data with payment_method, billing_address and shipping_address.
	 * @return void
	 */
	public function keep_decision( string $source, mixed $submitted_session_id, FraudDecision $decision, array $request_data ): void {
		$verified_session_id = $this->session_verifier->last_verified_session_id();
		if ( '' === $verified_session_id || ! in_array( $decision, FraudDecision::ACTIONABLE, true ) ) {
			return;
		}

		try {
			if ( $this->session_id_normalizer->normalize( $submitted_session_id ) !== $verified_session_id ) {
				return;
			}

			$customer_hash = self::get_customer_hash();
			if ( null === $customer_hash ) {
				return;
			}

			$transient_name = self::get_transient_name( $verified_session_id );
			$record         = array(
				'source'    => $source,
				'decision'  => $decision->value,
				'customer'  => $customer_hash,
				'gateway'   => self::get_gateway_id( $request_data ),
				'cart_hash' => CartItemsHash::of_current_cart(),
				'details'   => self::get_details_hash( $request_data ),
			);

			// It also returns false when the same record is already stored.
			if ( ! set_transient( $transient_name, $record, self::RECORD_TTL ) && get_transient( $transient_name ) !== $record ) {
				FraudProtectionController::log(
					'warning',
					'Storing a checkout decision for a repeated submission failed',
					array(
						'event_source' => $source,
						'session_id'   => $verified_session_id,
					)
				);
			}
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Keeping a checkout decision for a repeated submission failed',
				array(
					'event_source'      => $source,
					'session_id'        => $verified_session_id,
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				),
				true
			);
		}
	}

	/**
	 * Run the verification of a submission that must not reuse a kept decision.
	 *
	 * No kept decision is supplied while the verification runs, including one that a concurrent
	 * request keeps for the same session ID in the meantime. Like a submission that doesn't match,
	 * it also uses up the decision already kept for its session ID.
	 *
	 * @param mixed                    $submitted_session_id The session ID the browser sent.
	 * @param callable():FraudDecision $verify               Runs the verification and returns its decision.
	 * @return FraudDecision The decision that the verification returned.
	 */
	public function verify_without_reuse( mixed $submitted_session_id, callable $verify ): FraudDecision {
		try {
			$session_id = $this->session_id_normalizer->normalize( $submitted_session_id );
			if ( '' !== $session_id ) {
				delete_transient( self::get_transient_name( $session_id ) );
			}
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Discarding a kept checkout decision failed',
				array(
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				),
				true
			);
		}

		$this->reuse_excluded = true;
		try {
			return $verify();
		} finally {
			$this->reuse_excluded = false;
		}
	}

	/**
	 * Supply the kept decision to a checkout submission that sends an already verified session ID.
	 *
	 * @internal
	 *
	 * @param mixed $supplied_decision The filter's default (false), or what an earlier callback returned.
	 * @param mixed $source            Verification source of the submission.
	 * @param mixed $request_data      Request data with payment_method, billing_address and shipping_address.
	 * @param mixed $session_id        The normalized session ID the browser sent.
	 * @return mixed The kept decision, or the incoming value to verify normally.
	 */
	public function supply_kept_decision( $supplied_decision, $source, $request_data, $session_id ) {
		// An earlier callback's decision stands and leaves the record for a later repeat; see the class docblock.
		if ( $this->reuse_excluded || false !== $supplied_decision || ! is_string( $source ) || ! is_array( $request_data ) || ! is_string( $session_id ) || '' === $session_id ) {
			return $supplied_decision;
		}

		try {
			$transient_name = self::get_transient_name( $session_id );
			$stored         = get_transient( $transient_name );
			if ( false === $stored ) {
				return $supplied_decision;
			}

			// One use only, even by a submission that doesn't match. Deleting the record claims it:
			// when a request that read it at the same time deleted it first, this one is verified.
			if ( ! delete_transient( $transient_name ) ) {
				self::log_not_reused( $source, $session_id, 'claimed' );
				return $supplied_decision;
			}

			$record = self::validate_record( $stored );
			if ( null === $record ) {
				self::log_not_reused( $source, $session_id, 'invalid_record' );
				return $supplied_decision;
			}

			$mismatch = self::get_mismatch( $record, $source, $request_data );
			if ( null !== $mismatch ) {
				self::log_not_reused( $source, $session_id, $mismatch );
				return $supplied_decision;
			}

			try {
				// As a verification would, so the classic checkout order gets this attempt's session ID.
				$this->session_verifier->store_reused_session_id_in_session( $session_id );
			} catch ( \Throwable $e ) {
				// The record is already claimed, and the decision doesn't depend on the stored ID.
				FraudProtectionController::log(
					'error',
					'Storing the reused session ID in the WooCommerce session failed; reusing the decision',
					array(
						'event_source'      => $source,
						'session_id'        => $session_id,
						'hook'              => 'session_id_association',
						'exception_class'   => $e::class,
						'exception_message' => $e->getMessage(),
					),
					true
				);
			}

			FraudProtectionController::log(
				'info',
				'Checkout submission sent a session ID already verified for the same attempt; reusing its decision',
				array(
					'event_source' => $source,
					'session_id'   => $session_id,
					'decision'     => $record['decision']->value,
				)
			);

			return new SuppliedDecision( $record['decision'], $session_id );
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Reusing a checkout decision for a repeated submission failed; the submission will be verified',
				array(
					'event_source'      => $source,
					'session_id'        => $session_id,
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				),
				true
			);

			return $supplied_decision;
		}
	}

	/**
	 * Get what differs between a submission and the attempt of a kept record.
	 *
	 * @param array  $record       The record, as validate_record() returns it.
	 * @param string $source       Verification source of the submission.
	 * @param array  $request_data Request data with payment_method, billing_address and shipping_address.
	 * @return string|null What differs, or null when the submission is the same attempt.
	 */
	private static function get_mismatch( array $record, string $source, array $request_data ): ?string {
		$customer = self::get_customer_hash();

		return match ( true ) {
			$record['source'] !== $source => 'source',
			null === $customer || ! hash_equals( $record['customer'], $customer ) => 'customer',
			self::get_gateway_id( $request_data ) !== $record['gateway'] => 'gateway',
			CartItemsHash::of_current_cart() !== $record['cart_hash'] => 'cart',
			! hash_equals( $record['details'], self::get_details_hash( $request_data ) ) => 'details',
			default => null,
		};
	}

	/**
	 * Log that a kept record was found but not reused, so the submission is verified.
	 *
	 * @param string $source     Verification source of the submission.
	 * @param string $session_id The session ID the browser sent.
	 * @param string $reason     Why the record wasn't reused.
	 * @return void
	 */
	private static function log_not_reused( string $source, string $session_id, string $reason ): void {
		FraudProtectionController::log(
			'info',
			'Kept checkout decision not reused; verifying the submission',
			array(
				'event_source' => $source,
				'session_id'   => $session_id,
				'reason'       => $reason,
			)
		);
	}

	/**
	 * Get the name of the transient that keeps the decision for a session ID.
	 *
	 * @param string $session_id The session ID.
	 * @return string The transient name.
	 */
	private static function get_transient_name( string $session_id ): string {
		return self::TRANSIENT_PREFIX . md5( $session_id );
	}

	/**
	 * Get a hash of the current WooCommerce session's customer ID.
	 *
	 * @return string|null The hash, or null without a WooCommerce session.
	 */
	private static function get_customer_hash(): ?string {
		if ( ! function_exists( 'WC' ) || ! WC()->session instanceof \WC_Session ) {
			return null;
		}

		$customer_id = (string) WC()->session->get_customer_id();

		return '' === $customer_id ? null : hash( 'sha256', $customer_id );
	}

	/**
	 * Get the gateway ID from the request data.
	 *
	 * @param array $request_data Request data with payment_method.
	 * @return string The gateway ID, or an empty string.
	 */
	private static function get_gateway_id( array $request_data ): string {
		return is_string( $request_data['payment_method'] ?? null ) ? $request_data['payment_method'] : '';
	}

	/**
	 * Get a hash of the billing and shipping details of the submission.
	 *
	 * The details include the billing email. Values that aren't scalar are left out.
	 *
	 * @param array $request_data Request data with billing_address and shipping_address.
	 * @return string The SHA-256 hash.
	 */
	private static function get_details_hash( array $request_data ): string {
		$details = array();
		foreach ( array( 'billing_address', 'shipping_address' ) as $key ) {
			$address = is_array( $request_data[ $key ] ?? null ) ? array_filter( $request_data[ $key ], 'is_scalar' ) : array();
			ksort( $address );
			$details[ $key ] = $address;
		}

		return hash( 'sha256', (string) wp_json_encode( $details, JSON_INVALID_UTF8_SUBSTITUTE ) );
	}

	/**
	 * Validate a stored record.
	 *
	 * @param mixed $stored The stored record.
	 * @return ?array{source: string, decision: FraudDecision, customer: string, gateway: string, cart_hash: string, details: string} The record, or null when it is unusable.
	 */
	private static function validate_record( mixed $stored ): ?array {
		if ( ! is_array( $stored ) ) {
			return null;
		}

		$decision = is_string( $stored['decision'] ?? null ) ? FraudDecision::tryFrom( $stored['decision'] ) : null;

		foreach ( array( 'source', 'customer', 'gateway', 'cart_hash', 'details' ) as $field ) {
			if ( ! is_string( $stored[ $field ] ?? null ) ) {
				return null;
			}
		}

		if ( ! in_array( $decision, FraudDecision::ACTIONABLE, true ) ) {
			return null;
		}

		return array(
			'source'    => $stored['source'],
			'decision'  => $decision,
			'customer'  => $stored['customer'],
			'gateway'   => $stored['gateway'],
			'cart_hash' => $stored['cart_hash'],
			'details'   => $stored['details'],
		);
	}
}
