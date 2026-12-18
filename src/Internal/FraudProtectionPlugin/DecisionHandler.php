<?php
/**
 * DecisionHandler class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin;

use Automattic\WooCommerce\FraudProtection\Schemas\FraudDecision;
use Automattic\WooCommerce\FraudProtection\Schemas\PaymentMode;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Rules\RuleEvaluator;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Schemas\Rule;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Schemas\SessionTrigger;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Schemas\VerifyResult;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionEventRecorder;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\AutomaticProtectionSource;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\AutomaticProtectionSetting;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\SettingStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Handles fraud protection decision application.
 *
 * This class is responsible for:
 * - Evaluating the merchant ruleset against the session
 * - Validating decisions and applying extension override filters for whitelisting
 * - Applying the automatic-protection setting and the test mode exemption
 * - Recording actionable verdicts into the sessions log via SessionEventRecorder
 *
 * Stateless by design: the returned decision applies only to the current
 * checkout/payment attempt, and enforcement is up to the caller (e.g. throwing
 * a RouteException or adding a checkout error). No blocking state is persisted,
 * so every new attempt is verified from scratch — a block does not follow the
 * shopper. For automated blocks the
 * `woocommerce_fraud_protection_automated_decision` filter can override the
 * verdict on any subsequent attempt; for rule-decided blocks the recovery path
 * is the merchant editing or deleting the rule (the filter does not apply to
 * them). The sessions log is a write-only record; it never feeds back into
 * decisions (merchant rules, which do feed decisions, live in their own
 * table).
 */
class DecisionHandler {

	/**
	 * Session event recorder instance.
	 *
	 * @var SessionEventRecorder
	 */
	private SessionEventRecorder $event_recorder;

	/**
	 * Rule evaluator instance.
	 *
	 * @var RuleEvaluator
	 */
	private RuleEvaluator $rule_evaluator;

	/**
	 * Automatic-protection setting.
	 *
	 * @var AutomaticProtectionSetting
	 */
	private AutomaticProtectionSetting $automatic_protection;

	/**
	 * Initialize with dependencies.
	 *
	 * @internal
	 *
	 * @param SessionEventRecorder       $event_recorder       The session event recorder instance.
	 * @param RuleEvaluator              $rule_evaluator       The rule evaluator instance.
	 * @param AutomaticProtectionSetting $automatic_protection Automatic-protection setting.
	 */
	final public function init( SessionEventRecorder $event_recorder, RuleEvaluator $rule_evaluator, AutomaticProtectionSetting $automatic_protection ): void {
		$this->event_recorder       = $event_recorder;
		$this->rule_evaluator       = $rule_evaluator;
		$this->automatic_protection = $automatic_protection;
	}

	/**
	 * Prepare origin context and the matching rule for a verification request.
	 *
	 * @param array<string, mixed> $session_data The session data to evaluate.
	 * @return array{context: array{automatic_protection_status: string, automatic_protection_source: string, matched_rule_action: string, matched_rule_type: string}, matched_rule: ?Rule}
	 */
	public function prepare_verification( array $session_data ): array {
		$matched_rule = $this->rule_evaluator->evaluate_for_session( $session_data );
		$status       = SettingStatus::DefaultDisabled;
		$source       = AutomaticProtectionSource::None;

		try {
			$status = $this->automatic_protection->get_status();
			$source = $this->automatic_protection->get_source();
		} catch ( \Throwable $e ) {
			$status = SettingStatus::DefaultDisabled;
			$source = AutomaticProtectionSource::None;

			FraudProtectionController::log(
				'warning',
				'Automatic-protection request context could not be resolved; using defaults.',
				array(
					'event_source'      => 'automatic_protection_context',
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
				)
			);
		}

		return array(
			'context'      => array(
				'automatic_protection_status' => $status->value,
				'automatic_protection_source' => $source->value,
				'matched_rule_action'         => $matched_rule?->action->value ?? 'none',
				'matched_rule_type'           => (string) ( $matched_rule?->conditions['field'] ?? 'none' ),
			),
			'matched_rule' => $matched_rule,
		);
	}

	/**
	 * Apply a fraud protection decision.
	 *
	 * This method processes a verify result from the API, applies any override
	 * filters, validates the result, and returns the final decision for the
	 * caller to enforce on the current attempt.
	 *
	 * The result decision is any valid FraudDecision parsed by ApiClient;
	 * non-actionable decisions (Challenge) are coerced to Allow here.
	 *
	 * The decision flow:
	 * 1. Evaluate the merchant ruleset: a matching active rule decides the
	 *    outcome directly - it takes precedence over the Blackbox verdict and
	 *    bypasses the decision filter and the automatic-protection gate below.
	 *    In particular, a merchant block rule always enforces.
	 *    The `woocommerce_fraud_protection_rule_applied` action announces the
	 *    outcome to extensions.
	 * 2. Coerce non-actionable decisions to Allow
	 * 3. Apply the `woocommerce_fraud_protection_automated_decision` filter for overrides
	 * 4. Validate the filtered decision (third-party filters may return invalid values)
	 * 5. Apply the automatic-protection setting, then the test mode exemption:
	 *    a block is not enforced while automatic protection is disabled, or when
	 *    the resolved payment data reports the gateway's test mode, unless the
	 *    `woocommerce_fraud_protection_block_test_mode_payments` filter returns true
	 * 6. Record the received decision into the sessions log (fail-open)
	 *
	 * @param VerifyResult         $result       The verify result from the API.
	 * @param array<string, mixed> $session_data The collected session data for this verification.
	 * @param ?Rule                $matched_rule The rule matched before the verification request, if any.
	 * @return FraudDecision The final applied decision after any filter overrides.
	 */
	public function apply_decision( VerifyResult $result, array $session_data, ?Rule $matched_rule ): FraudDecision {
		if ( ! is_null( $matched_rule ) ) {
			return $this->apply_matched_rule( $result, $session_data, $matched_rule );
		}

		$decision          = $result->decision;
		$log_context       = $this->get_log_context( $session_data );
		$hook_session_data = $this->get_hook_session_data( $result, $session_data );

		// The result may carry FraudDecision::Challenge, which is not actionable and not yet
		// supported. Fail open on any non-actionable decision so only actionable decisions are
		// returned to the caller. The decision as received ($result->decision) is still recorded below.
		if ( ! in_array( $decision, FraudDecision::ACTIONABLE, true ) ) {
			FraudProtectionController::log(
				'warning',
				sprintf( 'Non-actionable decision "%s" received. Defaulting to "allow".', $decision->value ),
				array_merge( $log_context, array( 'decision_received' => $decision->value ) ),
				true
			);
			$decision = FraudDecision::Allow;
		}

		$original_decision = $decision;

		try {
			/**
			 * Filters the automated fraud protection decision before it is applied.
			 *
			 * This filter allows extensions to override automated fraud protection
			 * decisions to implement custom whitelisting logic. It does not apply
			 * to sessions decided by a merchant rule: an explicit rule set by the
			 * merchant takes precedence over extension code (see the
			 * `woocommerce_fraud_protection_rule_applied` action). Common use cases:
			 * - Whitelist specific users (e.g., admins, trusted customers)
			 * - Whitelist specific conditions (e.g., certain IP ranges, logged-in users)
			 * - Integrate with external fraud detection services
			 *
			 * The decision is passed and expected back as a {@see FraudDecision}
			 * (`FraudDecision::Allow` or `FraudDecision::Block`). Any other value is
			 * rejected and the original decision is used.
			 *
			 * A Block returned here is not enforced while automatic protection is
			 * disabled, nor for a payment that its gateway reports in test mode
			 * unless the `woocommerce_fraud_protection_block_test_mode_payments`
			 * filter returns true.
			 *
			 * The session data includes a `verify_result` key with details of the
			 * verify response: `risk_score` (float|null) and `payment_method`
			 * (string). The risk score is informational only: it may be
			 * recalibrated server-side at any time, so do not build threshold
			 * rules on top of it.
			 *
			 * @since 0.1.0
			 * @since 0.1.6 Renamed from `woocommerce_fraud_protection_decision`.
			 * @since 0.1.8 A throwing callback uses the actionable decision that entered the filter.
			 *
			 * @param FraudDecision        $decision     The decision from the API (Allow or Block).
			 * @param array<string, mixed> $session_data The session data that was analyzed, including the `verify_result` details.
			 */
			$filtered = apply_filters( 'woocommerce_fraud_protection_automated_decision', $decision, $hook_session_data );
		} catch ( \Throwable $e ) {
			$filtered = $original_decision;

			FraudProtectionController::log(
				'warning',
				'Filter `woocommerce_fraud_protection_automated_decision` threw. Using the decision that entered the filter.',
				array_merge(
					$log_context,
					array(
						'filter'            => 'woocommerce_fraud_protection_automated_decision',
						'decision_received' => $original_decision->value,
						'exception_class'   => $e::class,
						'exception_message' => $e->getMessage(),
						'exception_file'    => $e->getFile(),
						'exception_line'    => $e->getLine(),
					)
				),
				true
			);
		}

		/**
		 * A third-party callback may return any type.
		 *
		 * @var mixed $filtered
		 */
		// Validate filtered decision (third-party filters may return any value).
		if ( $filtered instanceof FraudDecision && in_array( $filtered, FraudDecision::ACTIONABLE, true ) ) {
			$decision = $filtered;
		} else {
			if ( $filtered instanceof FraudDecision ) {
				$filtered_value = $filtered->value;
			} elseif ( is_scalar( $filtered ) ) {
				$filtered_value = (string) $filtered;
			} else {
				$filtered_value = gettype( $filtered );
			}

			FraudProtectionController::log(
				'warning',
				sprintf( 'Filter `woocommerce_fraud_protection_automated_decision` returned invalid decision "%s". Using original decision "%s".', $filtered_value, $original_decision->value ),
				array_merge(
					$log_context,
					array(
						'filter'            => 'woocommerce_fraud_protection_automated_decision',
						'decision_received' => $filtered_value,
						'argument_type'     => gettype( $filtered ),
						'original_decision' => $original_decision->value,
						'filtered_decision' => $filtered_value,
					)
				),
				true
			);
			$decision = $original_decision;
		}

		// Log if decision was overridden.
		if ( $decision !== $original_decision ) {
			FraudProtectionController::log(
				'info',
				sprintf( 'Decision overridden by filter `woocommerce_fraud_protection_automated_decision`: "%s" -> "%s"', $original_decision->value, $decision->value ),
				array_merge(
					$log_context,
					array(
						'original_decision' => $original_decision->value,
						'final_decision'    => $decision->value,
					)
				)
			);
		}

		if ( FraudDecision::Block === $decision && ! $this->automatic_protection->is_enabled() ) {
			FraudProtectionController::log(
				'info',
				'Automatic protection is disabled: suppressing the "block" decision and allowing the session.',
				$log_context
			);
			$decision = FraudDecision::Allow;
		}

		$trigger = null;
		if ( FraudDecision::Block === $decision && $this->is_exempt_test_mode_payment( $session_data, $hook_session_data, $log_context ) ) {
			FraudProtectionController::log(
				'info',
				'The payment was made in test mode, which automatic blocking skips: suppressing the "block" decision and allowing the session.',
				$log_context
			);
			$decision = FraudDecision::Allow;
			$trigger  = SessionTrigger::TestMode;
		}

		// Record the received decision (not the enforcement outcome), so suppressed
		// blocks and challenges are recorded faithfully. The recorder is fail-open.
		$this->event_recorder->record_decision( $result, $decision, $session_data, null, $trigger );

		return $decision;
	}

	/**
	 * Apply the merchant rules to a decision supplied for an earlier verification of the same attempt.
	 *
	 * A matching rule decides the outcome as it does in {@see apply_decision()}, with the supplied
	 * decision as the one received, and is recorded in the sessions log. An error after a rule
	 * matched is logged and still returns the rule's action; an error while evaluating the rules
	 * propagates to the caller.
	 *
	 * @param FraudDecision        $supplied_decision The supplied decision.
	 * @param string               $session_id        The response-backed session ID of the earlier verification, or an empty string.
	 * @param array<string, mixed> $session_data      The collected session data for the current request.
	 * @return ?FraudDecision The matching rule's action, or null when no rule matches.
	 */
	public function apply_rules_to_supplied_decision( FraudDecision $supplied_decision, string $session_id, array $session_data ): ?FraudDecision {
		$matched_rule = $this->rule_evaluator->evaluate_for_session( $session_data );
		if ( is_null( $matched_rule ) ) {
			return null;
		}

		try {
			return $this->apply_matched_rule( VerifyResult::create( $supplied_decision, $session_id ), $session_data, $matched_rule );
		} catch ( \Throwable $e ) {
			// Built here rather than through get_log_context(), which may be what failed.
			FraudProtectionController::log(
				'error',
				'Applying a merchant rule to a supplied decision failed, applying the matched merchant rule',
				array(
					'event_source'      => is_string( $session_data['source'] ?? null ) ? $session_data['source'] : 'unknown',
					'session_id'        => $session_id,
					'matched_rule_id'   => $matched_rule->id,
					'final_decision'    => $matched_rule->action->value,
					'decision_received' => $supplied_decision->value,
					'exception_class'   => $e::class,
					'exception_message' => $e->getMessage(),
					'exception_file'    => $e->getFile(),
					'exception_line'    => $e->getLine(),
				),
				true
			);

			return $matched_rule->action;
		}
	}

	/**
	 * Apply the merchant rule that decides the outcome, record it and announce it.
	 *
	 * @param VerifyResult         $result       The verify result, carrying the received decision.
	 * @param array<string, mixed> $session_data The collected session data for this verification.
	 * @param Rule                 $matched_rule The rule that decides the outcome.
	 * @return FraudDecision The rule's action.
	 */
	private function apply_matched_rule( VerifyResult $result, array $session_data, Rule $matched_rule ): FraudDecision {
		$decision          = $result->decision;
		$log_context       = $this->get_log_context( $session_data );
		$hook_session_data = $this->get_hook_session_data( $result, $session_data );

		FraudProtectionController::log(
			'info',
			sprintf( 'Merchant rule %d decided the session: "%s" (received decision was "%s").', $matched_rule->id, $matched_rule->action->value, $decision->value ),
			array_merge(
				$log_context,
				array(
					'matched_rule_id'   => $matched_rule->id,
					'final_decision'    => $matched_rule->action->value,
					'decision_received' => $decision->value,
				)
			)
		);
		$this->event_recorder->record_decision( $result, $matched_rule->action, $session_data, $matched_rule );

		try {
			/**
			 * Fires when a merchant rule has decided the session outcome.
			 *
			 * It does not fire when verification fails with an unexpected error after
			 * the rule matched, including a rule that supersedes a supplied decision:
			 * the rule's action is still enforced, but this action and the recorded
			 * attempt are skipped.
			 *
			 * @since 0.1.6
			 * @since 0.4.0 Also fires when a rule supersedes a decision supplied through `woocommerce_fraud_protection_skip_session_verify`.
			 *
			 * @param int                  $rule_id           The id of the rule that decided the session.
			 * @param FraudDecision        $applied_decision  The enforced decision (the rule's action).
			 * @param FraudDecision        $received_decision The automated decision received from the API, or the decision supplied for an earlier verification of the attempt, superseded by the rule.
			 * @param array<string, mixed> $session_data      The session data that was analyzed, including the same `verify_result` subset the `woocommerce_fraud_protection_automated_decision` filter receives (see its docblock; the risk score is informational only).
			 */
			do_action( 'woocommerce_fraud_protection_rule_applied', $matched_rule->id, $matched_rule->action, $decision, $hook_session_data );
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'A callback hooked to `woocommerce_fraud_protection_rule_applied` threw an exception.',
				array_merge(
					$log_context,
					array(
						'hook'              => 'woocommerce_fraud_protection_rule_applied',
						'exception'         => $e,
						'exception_class'   => $e::class,
						'exception_message' => $e->getMessage(),
					)
				),
				true
			);
		}

		return $matched_rule->action;
	}

	/**
	 * Check whether the attempt is a test mode payment that automatic blocking skips.
	 *
	 * Only a transaction mode that the resolved payment data reports as test counts:
	 * an unknown mode, or session data without resolved payment data, keeps the
	 * attempt protected. The mode comes from the gateway's configuration on this
	 * server, through its compatibility layer or its own payment data resolver,
	 * never from the request. The
	 * `woocommerce_fraud_protection_block_test_mode_payments` filter can keep
	 * automatic blocking for test mode payments; a callback that throws or returns
	 * a value other than a boolean leaves the payment exempt.
	 *
	 * @param array<string, mixed>                           $session_data      The collected session data.
	 * @param array<string, mixed>                           $hook_session_data The session data the public hooks receive.
	 * @param array{identity_id: mixed, event_source: mixed} $log_context       The log context of the verification.
	 * @return bool
	 */
	private function is_exempt_test_mode_payment( array $session_data, array $hook_session_data, array $log_context ): bool {
		$payment = $session_data['payment'] ?? null;
		if ( ! is_array( $payment ) || PaymentMode::Test->value !== ( $payment['transaction_mode'] ?? null ) ) {
			return false;
		}

		try {
			/**
			 * Filters whether automatic blocking applies to payments made in test mode.
			 *
			 * By default, a payment that its gateway reports in test mode is not
			 * blocked automatically, so automated checkout tests can run while the
			 * gateway is in test mode. The attempt is still recorded, and shows as
			 * allowed in test mode in the payment activity list. Return true to block
			 * flagged test mode payments as if they were live, for example to test
			 * automatic blocking itself. Block rules apply in test mode either way.
			 *
			 * The filter runs only for a payment in test mode that automatic blocking
			 * would otherwise block. A value other than a boolean is ignored.
			 *
			 * @since 0.4.1
			 *
			 * @param bool                 $block        Whether to block the payment. Default false.
			 * @param array<string, mixed> $session_data The session data that was analyzed, including the same `verify_result` details the `woocommerce_fraud_protection_automated_decision` filter receives.
			 */
			$block = apply_filters( 'woocommerce_fraud_protection_block_test_mode_payments', false, $hook_session_data );
		} catch ( \Throwable $e ) {
			FraudProtectionController::log(
				'warning',
				'Filter `woocommerce_fraud_protection_block_test_mode_payments` threw. Not blocking the test mode payment.',
				array_merge(
					$log_context,
					array(
						'filter'            => 'woocommerce_fraud_protection_block_test_mode_payments',
						'exception_class'   => $e::class,
						'exception_message' => $e->getMessage(),
						'exception_file'    => $e->getFile(),
						'exception_line'    => $e->getLine(),
					)
				),
				true
			);

			return true;
		}

		if ( ! is_bool( $block ) ) {
			FraudProtectionController::log(
				'warning',
				'Filter `woocommerce_fraud_protection_block_test_mode_payments` returned a value that is not a boolean. Not blocking the test mode payment.',
				array_merge(
					$log_context,
					array(
						'filter'        => 'woocommerce_fraud_protection_block_test_mode_payments',
						'argument_type' => gettype( $block ),
					)
				),
				true
			);

			return true;
		}

		return ! $block;
	}

	/**
	 * Get the log context of a verification.
	 *
	 * @param array<string, mixed> $session_data The collected session data.
	 * @return array{identity_id: mixed, event_source: mixed}
	 */
	private function get_log_context( array $session_data ): array {
		$session = is_array( $session_data['session'] ?? null ) ? $session_data['session'] : array();

		return array(
			'identity_id'  => $session['wc_identity_id'] ?? 'unknown',
			'event_source' => $session_data['source'] ?? 'unknown',
		);
	}

	/**
	 * Get the payload the public hooks receive.
	 *
	 * The rule_applied action and the automated_decision filter receive the session data
	 * extended with the intentional `verify_result` subset (no session ID) documented on
	 * the filter in {@see apply_decision()}.
	 *
	 * @param VerifyResult         $result       The verify result.
	 * @param array<string, mixed> $session_data The collected session data.
	 * @return array<string, mixed>
	 */
	private function get_hook_session_data( VerifyResult $result, array $session_data ): array {
		$session_data['verify_result'] = array(
			'risk_score'     => $result->risk_score,
			'payment_method' => (string) ( $session_data['payment']['gateway'] ?? '' ),
		);

		return $session_data;
	}
}
