<?php
/**
 * DecisionHandlerTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\FraudProtectionPlugin;

use Automattic\WooCommerce\FraudProtection\Schemas\FraudDecision;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\DecisionHandler;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Rules\RuleEvaluator;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Schemas\Rule;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Schemas\SessionTrigger;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Schemas\VerifyResult;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionEventRecorder;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\AutomaticProtectionSource;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\AutomaticProtectionSetting;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\SettingStatus;
use Automattic\WooCommerce\FraudProtection\Tests\FraudProtectionUnitTestCase;

/**
 * Tests for the DecisionHandler class.
 */
class DecisionHandlerTest extends FraudProtectionUnitTestCase {

	/**
	 * The System Under Test.
	 *
	 * @var DecisionHandler
	 */
	private $sut;

	/**
	 * The session handler in place before the test, restored in tearDown().
	 *
	 * @var \WC_Session|null
	 */
	private $original_session;

	/**
	 * Mock session event recorder.
	 *
	 * @var SessionEventRecorder&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $event_recorder;

	/**
	 * Mock rule evaluator, reporting no rule match by default.
	 *
	 * @var RuleEvaluator&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $rule_evaluator;

	/**
	 * Automatic-protection setting.
	 *
	 * @var AutomaticProtectionSetting
	 */
	private $automatic_protection;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->original_session = WC()->session;

		$this->event_recorder       = $this->createMock( SessionEventRecorder::class );
		$this->rule_evaluator       = $this->createMock( RuleEvaluator::class );
		$this->automatic_protection = new AutomaticProtectionSetting();
		$this->automatic_protection->reset();
		$this->sut = new DecisionHandler();
		$this->sut->init( $this->event_recorder, $this->rule_evaluator, $this->automatic_protection );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		WC()->session = $this->original_session;
		remove_all_filters( 'woocommerce_fraud_protection_automated_decision' );
		$this->automatic_protection->reset();
		remove_all_filters( 'woocommerce_fraud_protection_block_test_mode_payments' );
		remove_all_actions( 'woocommerce_fraud_protection_rule_applied' );
		parent::tearDown();
	}

	/**
	 * @testdox Prepares every automatic-protection status and source value for verification.
	 * @dataProvider automatic_protection_context_provider
	 *
	 * @param SettingStatus             $status The setting status.
	 * @param AutomaticProtectionSource $source The setting source.
	 */
	public function test_prepares_automatic_protection_context( SettingStatus $status, AutomaticProtectionSource $source ): void {
		$automatic_protection = $this->createMock( AutomaticProtectionSetting::class );
		$automatic_protection->expects( $this->once() )->method( 'get_status' )->willReturn( $status );
		$automatic_protection->expects( $this->once() )->method( 'get_source' )->willReturn( $source );
		$this->sut->init( $this->event_recorder, $this->rule_evaluator, $automatic_protection );

		$prepared = $this->sut->prepare_verification( array( 'source' => 'blocks_checkout' ) );

		$this->assertSame( $status->value, $prepared['context']['automatic_protection_status'] );
		$this->assertSame( $source->value, $prepared['context']['automatic_protection_source'] );
	}

	/**
	 * Automatic-protection context cases.
	 *
	 * @return array<string, array{SettingStatus, AutomaticProtectionSource}>
	 */
	public function automatic_protection_context_provider(): array {
		return array(
			'default enabled'       => array( SettingStatus::DefaultEnabled, AutomaticProtectionSource::AutoEnroll ),
			'default disabled'      => array( SettingStatus::DefaultDisabled, AutomaticProtectionSource::None ),
			'enabled manually'      => array( SettingStatus::Enabled, AutomaticProtectionSource::Manual ),
			'disabled manually'     => array( SettingStatus::Disabled, AutomaticProtectionSource::Manual ),
			'enabled by enrollment' => array( SettingStatus::Enabled, AutomaticProtectionSource::AutoEnroll ),
		);
	}

	/**
	 * @testdox Prepares the winning rule action and type, or explicit none values.
	 * @dataProvider matched_rule_context_provider
	 *
	 * @param ?FraudDecision $action         The matched rule action.
	 * @param ?string        $field           The matched rule field.
	 * @param string         $expected_action The expected context action.
	 * @param string         $expected_type   The expected context type.
	 */
	public function test_prepares_matched_rule_context( ?FraudDecision $action, ?string $field, string $expected_action, string $expected_type ): void {
		$matched_rule = is_null( $action ) ? null : $this->a_matching_rule( $action, (string) $field );
		$session_data = array( 'source' => 'blocks_checkout' );

		$this->rule_evaluator
			->expects( $this->once() )
			->method( 'evaluate_for_session' )
			->with( $session_data )
			->willReturn( $matched_rule );

		$prepared = $this->sut->prepare_verification( $session_data );

		$this->assertSame(
			array(
				'automatic_protection_status' => 'default_enabled',
				'automatic_protection_source' => 'auto_enroll',
				'matched_rule_action'         => $expected_action,
				'matched_rule_type'           => $expected_type,
			),
			$prepared['context']
		);
		$this->assertSame( $matched_rule, $prepared['matched_rule'] );
	}

	/**
	 * @testdox Keeps the matched rule and safe request values when automatic-protection context fails.
	 * @dataProvider automatic_protection_failure_provider
	 *
	 * @param bool $status_fails Whether the status read fails before the source read.
	 */
	public function test_preparation_failure_keeps_matched_rule_and_safe_context( bool $status_fails ): void {
		$matched_rule = $this->a_matching_rule( FraudDecision::Block );
		$this->rule_evaluator->expects( $this->once() )->method( 'evaluate_for_session' )->willReturn( $matched_rule );

		$automatic_protection = $this->createMock( AutomaticProtectionSetting::class );
		if ( $status_fails ) {
			$automatic_protection->expects( $this->once() )->method( 'get_status' )->willThrowException( new \RuntimeException( 'Broken option filter' ) );
			$automatic_protection->expects( $this->never() )->method( 'get_source' );
		} else {
			$automatic_protection->expects( $this->once() )->method( 'get_status' )->willReturn( SettingStatus::Enabled );
			$automatic_protection->expects( $this->once() )->method( 'get_source' )->willThrowException( new \RuntimeException( 'Broken option filter' ) );
		}
		$this->sut->init( $this->event_recorder, $this->rule_evaluator, $automatic_protection );

		$prepared = $this->sut->prepare_verification( array( 'source' => 'blocks_checkout' ) );

		$this->assertSame(
			array(
				'automatic_protection_status' => 'default_disabled',
				'automatic_protection_source' => 'none',
				'matched_rule_action'         => 'block',
				'matched_rule_type'           => 'email',
			),
			$prepared['context']
		);
		$this->assertSame( $matched_rule, $prepared['matched_rule'] );
		$this->assertLogged( 'warning', 'Automatic-protection request context could not be resolved; using defaults.' );
	}

	/**
	 * Automatic-protection context failure cases.
	 *
	 * @return array<string, array{bool}>
	 */
	public function automatic_protection_failure_provider(): array {
		return array(
			'status read fails' => array( true ),
			'source read fails' => array( false ),
		);
	}

	/**
	 * Matched-rule context cases.
	 *
	 * @return array<string, array{?FraudDecision, ?string, string, string}>
	 */
	public function matched_rule_context_provider(): array {
		return array(
			'allow email rule' => array( FraudDecision::Allow, 'email', 'allow', 'email' ),
			'block IP rule'    => array( FraudDecision::Block, 'ip', 'block', 'ip' ),
			'no matching rule' => array( null, null, 'none', 'none' ),
		);
	}

	/**
	 * Test apply allow decision.
	 *
	 * @testdox Should return the allow decision unchanged.
	 */
	public function test_apply_allow_decision(): void {
		$result = $this->sut->apply_decision( VerifyResult::create( FraudDecision::Allow, 'test-session' ), array( 'session_id' => 'test' ), null );

		$this->assertSame( FraudDecision::Allow, $result );
	}

	/**
	 * Test apply block decision.
	 *
	 * @testdox Should return the block decision when automatic protection is enabled.
	 */
	public function test_apply_block_decision(): void {
		$this->automatic_protection->set_enabled( true );

		$result = $this->sut->apply_decision( VerifyResult::create( FraudDecision::Block, 'test-session' ), array( 'session_id' => 'test' ), null );

		$this->assertSame( FraudDecision::Block, $result );
	}

	/**
	 * Test that block decisions are not sticky across attempts.
	 *
	 * Regression test: a block verdict must apply only to the attempt that
	 * produced it. A subsequent verify returning allow must be honored, so
	 * false positives can retry and the `woocommerce_fraud_protection_automated_decision`
	 * whitelist filter remains a working recovery path.
	 *
	 * @testdox Should honor an allow decision on the attempt following a block.
	 */
	public function test_block_decision_is_not_sticky_across_attempts(): void {
		$this->automatic_protection->set_enabled( true );

		$first_result  = $this->sut->apply_decision( VerifyResult::create( FraudDecision::Block, 'test-session' ), array( 'session_id' => 'test' ), null );
		$second_result = $this->sut->apply_decision( VerifyResult::create( FraudDecision::Allow, 'test-session' ), array( 'session_id' => 'test' ), null );

		$this->assertSame( FraudDecision::Block, $first_result );
		$this->assertSame( FraudDecision::Allow, $second_result );
	}

	/**
	 * Test that a block decision has no session or cart side effects.
	 *
	 * Regression test: blocking must not write any state to the WC session
	 * (the old sticky clearance status) nor empty the shopper's cart.
	 *
	 * @testdox Should leave the WC session and cart untouched on a block decision.
	 */
	public function test_block_decision_leaves_session_and_cart_untouched(): void {
		$this->automatic_protection->set_enabled( true );

		WC()->session = new \WC_Session_Handler();
		WC()->session->init();

		$product = \WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$cart_count = WC()->cart->get_cart_contents_count();
		$this->assertGreaterThan( 0, $cart_count );

		$result = $this->sut->apply_decision( VerifyResult::create( FraudDecision::Block, 'test-session' ), array( 'session_id' => 'test' ), null );

		$this->assertSame( FraudDecision::Block, $result );
		$this->assertSame( $cart_count, WC()->cart->get_cart_contents_count(), 'Cart should not be emptied on block' );
		$this->assertNull( WC()->session->get( '_fraud_protection_clearance_status' ), 'No clearance status should be written to the session' );

		WC()->cart->empty_cart();
		$product->delete( true );
	}

	/**
	 * Test non-actionable decision input fails open to allow.
	 *
	 * @testdox Should coerce a non-actionable decision (challenge) to allow.
	 */
	public function test_non_actionable_decision_defaults_to_allow(): void {
		$result = $this->sut->apply_decision( VerifyResult::create( FraudDecision::Challenge, 'test-session' ), array( 'session_id' => 'test' ), null );

		$this->assertSame( FraudDecision::Allow, $result );
		$this->assertLogged( 'warning', 'Non-actionable decision "challenge" received' );
	}

	/**
	 * Test filter can override block to allow.
	 *
	 * @testdox Should allow filter to override decision from block to allow.
	 */
	public function test_filter_can_override_block_to_allow(): void {
		add_filter(
			'woocommerce_fraud_protection_automated_decision',
			function () {
				return FraudDecision::Allow;
			}
		);

		$result = $this->sut->apply_decision( VerifyResult::create( FraudDecision::Block, 'test-session' ), array( 'session_id' => 'test' ), null );

		$this->assertSame( FraudDecision::Allow, $result );
		$this->assertLogged( 'info', 'Decision overridden by filter `woocommerce_fraud_protection_automated_decision`' );
	}

	/**
	 * Test filter can override allow to block.
	 *
	 * @testdox Should allow filter to override decision from allow to block.
	 */
	public function test_filter_can_override_allow_to_block(): void {
		$this->automatic_protection->set_enabled( true );

		add_filter(
			'woocommerce_fraud_protection_automated_decision',
			function () {
				return FraudDecision::Block;
			}
		);

		$result = $this->sut->apply_decision( VerifyResult::create( FraudDecision::Allow, 'test-session' ), array( 'session_id' => 'test' ), null );

		$this->assertSame( FraudDecision::Block, $result );
		$this->assertLogged( 'info', 'Decision overridden by filter `woocommerce_fraud_protection_automated_decision`' );
	}

	/**
	 * Test filter invalid return uses original decision.
	 *
	 * @testdox Should reject invalid filter return value and use original decision.
	 */
	public function test_filter_invalid_return_uses_original_decision(): void {
		$this->automatic_protection->set_enabled( true );

		add_filter(
			'woocommerce_fraud_protection_automated_decision',
			function () {
				return 'totally_invalid';
			}
		);

		$result = $this->sut->apply_decision( VerifyResult::create( FraudDecision::Block, 'test-session' ), array( 'session_id' => 'test' ), null );

		$this->assertSame( FraudDecision::Block, $result );
		$this->assertLogged( 'warning', 'Filter `woocommerce_fraud_protection_automated_decision` returned invalid decision "totally_invalid"' );
	}

	/**
	 * @testdox A throwing automated-decision filter uses and records the decision that entered it.
	 * @dataProvider automated_filter_throw_scenarios
	 *
	 * @param FraudDecision $entry_decision         The decision that enters the filter.
	 * @param \Throwable    $throwable              The error from the filter callback.
	 * @param bool          $add_allow_before_throw Whether an earlier callback returns Allow.
	 */
	public function test_automated_filter_throw_uses_entry_decision_and_records( FraudDecision $entry_decision, \Throwable $throwable, bool $add_allow_before_throw ): void {
		$this->automatic_protection->set_enabled( true );

		if ( $add_allow_before_throw ) {
			add_filter(
				'woocommerce_fraud_protection_automated_decision',
				function () {
					return FraudDecision::Allow;
				},
				10
			);
		}

		add_filter(
			'woocommerce_fraud_protection_automated_decision',
			function () use ( $throwable ) {
				throw $throwable;
			},
			20
		);

		$verify_result = VerifyResult::create( $entry_decision, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, $entry_decision, $this->anything() );

		$result = $this->sut->apply_decision( $verify_result, array( 'session_id' => 'test' ), null );

		$this->assertSame( $entry_decision, $result );
		$this->assertLogged(
			'warning',
			'Filter `woocommerce_fraud_protection_automated_decision` threw. Using the decision that entered the filter.',
			array(
				'filter'            => 'woocommerce_fraud_protection_automated_decision',
				'decision_received' => $entry_decision->value,
				'exception_class'   => $throwable::class,
				'exception_message' => $throwable->getMessage(),
				'exception_file'    => $throwable->getFile(),
				'exception_line'    => $throwable->getLine(),
			),
			true
		);
	}

	/**
	 * Automated-decision filter error scenarios.
	 *
	 * @return array<string, array{FraudDecision, \Throwable, bool}>
	 */
	public function automated_filter_throw_scenarios(): array {
		return array(
			'block after an earlier Allow' => array( FraudDecision::Block, new \RuntimeException( 'Broken decision filter' ), true ),
			'allow'                        => array( FraudDecision::Allow, new \RuntimeException( 'Broken decision filter' ), false ),
			'Error'                        => array( FraudDecision::Block, new \Error( 'Broken decision filter' ), false ),
		);
	}

	/**
	 * @testdox Disabled automatic protection suppresses a Block recovered after an automated-decision filter error.
	 */
	public function test_automated_filter_throw_still_applies_automatic_protection_setting(): void {
		$this->automatic_protection->set_enabled( false );
		add_filter(
			'woocommerce_fraud_protection_automated_decision',
			function () {
				throw new \RuntimeException( 'Broken decision filter' );
			}
		);

		$verify_result = VerifyResult::create( FraudDecision::Block, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Allow, $this->anything() );

		$result = $this->sut->apply_decision( $verify_result, array( 'session_id' => 'test' ), null );

		$this->assertSame( FraudDecision::Allow, $result );
	}

	/**
	 * @testdox Exposes the intentional verify_result subset (no session ID) to the decision filter.
	 */
	public function test_decision_filter_receives_intentional_verify_result(): void {
		$session_data = array(
			'session'                     => array( 'wc_identity_id' => 'identity-1' ),
			'payment'                     => array( 'gateway' => 'woocommerce_payments' ),
			'automatic_protection_status' => 'enabled',
			'automatic_protection_source' => 'manual',
			'matched_rule_action'         => 'none',
			'matched_rule_type'           => 'none',
		);

		$received_by_filter = null;
		add_filter(
			'woocommerce_fraud_protection_automated_decision',
			function ( $decision, $data ) use ( &$received_by_filter ) {
				$received_by_filter = $data;
				return $decision;
			},
			10,
			2
		);

		$this->sut->apply_decision( VerifyResult::create( FraudDecision::Allow, 'session-abc', 0.42 ), $session_data, null );

		$this->assertIsArray( $received_by_filter );
		$this->assertSame(
			array(
				'risk_score'     => 0.42,
				'payment_method' => 'woocommerce_payments',
			),
			$received_by_filter['verify_result'],
			'The verify_result subset should carry exactly the risk score and payment method, no session ID'
		);
		$this->assertSame( array( 'wc_identity_id' => 'identity-1' ), $received_by_filter['session'], 'The rest of the session data should pass through unchanged' );
		$this->assertSame( 'enabled', $received_by_filter['automatic_protection_status'] );
		$this->assertSame( 'manual', $received_by_filter['automatic_protection_source'] );
		$this->assertSame( 'none', $received_by_filter['matched_rule_action'] );
		$this->assertSame( 'none', $received_by_filter['matched_rule_type'] );
	}

	/**
	 * @testdox Exposes a null risk score and empty payment method to the decision filter when the verify produced none.
	 */
	public function test_decision_filter_receives_empty_verify_result_when_data_missing(): void {
		$received_by_filter = null;
		add_filter(
			'woocommerce_fraud_protection_automated_decision',
			function ( $decision, $data ) use ( &$received_by_filter ) {
				$received_by_filter = $data;
				return $decision;
			},
			10,
			2
		);

		$this->sut->apply_decision( VerifyResult::create( FraudDecision::Allow, 'test-session' ), array( 'session_id' => 'test' ), null );

		$this->assertSame(
			array(
				'risk_score'     => null,
				'payment_method' => '',
			),
			$received_by_filter['verify_result']
		);
	}

	/**
	 * @testdox Passes the verify result and the original session data, without the filter-only verify_result key, to the recorder.
	 */
	public function test_recorder_receives_result_and_original_session_data(): void {
		$session_data = array(
			'payment' => array( 'gateway' => 'woocommerce_payments' ),
		);
		$result       = VerifyResult::create( FraudDecision::Allow, 'session-abc', 0.42 );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $result, FraudDecision::Allow, $session_data );

		$this->sut->apply_decision( $result, $session_data, null );
	}

	/*
	|--------------------------------------------------------------------------
		| Automatic Protection Tests
	|--------------------------------------------------------------------------
	*/

	/**
	 * @testdox Disabled automatic protection suppresses a block decision from the service.
	 */
	public function test_disabled_automatic_protection_suppresses_block(): void {
		$this->automatic_protection->set_enabled( false );

		$result = $this->sut->apply_decision( VerifyResult::create( FraudDecision::Block, 'test-session' ), array( 'session_id' => 'test' ), null );

		$this->assertSame( FraudDecision::Allow, $result );
		$this->assertLogged( 'info', 'Automatic protection is disabled: suppressing the "block" decision' );
	}

	/**
	 * @testdox A store that never chose a setting enforces a block decision from the service.
	 */
	public function test_enabled_default_enforces_block(): void {
		$result = $this->sut->apply_decision( VerifyResult::create( FraudDecision::Block, 'test-session' ), array( 'session_id' => 'test' ), null );

		$this->assertSame( FraudDecision::Block, $result );
	}

	/**
	 * @testdox Disabled automatic protection suppresses a filter override to block.
	 */
	public function test_disabled_automatic_protection_suppresses_filter_override_to_block(): void {
		$this->automatic_protection->set_enabled( false );
		add_filter(
			'woocommerce_fraud_protection_automated_decision',
			function () {
				return FraudDecision::Block;
			}
		);

		$result = $this->sut->apply_decision( VerifyResult::create( FraudDecision::Allow, 'test-session' ), array( 'session_id' => 'test' ), null );

		$this->assertSame( FraudDecision::Allow, $result );
		$this->assertLogged( 'info', 'Automatic protection is disabled: suppressing the "block" decision' );
	}

	/**
	 * @testdox Records the received block with the applied allow when automatic protection suppresses it.
	 */
	public function test_records_suppressed_block_decision(): void {
		$this->automatic_protection->set_enabled( false );
		$result = VerifyResult::create( FraudDecision::Block, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $result, FraudDecision::Allow, $this->anything() );

		$this->sut->apply_decision( $result, array( 'session_id' => 'test' ), null );
	}

	/**
	 * @testdox Records the block decision as both received and applied when enforcement is active.
	 */
	public function test_records_enforced_block_decision(): void {
		$this->automatic_protection->set_enabled( true );

		$verify_result = VerifyResult::create( FraudDecision::Block, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Block, $this->anything() );

		$result = $this->sut->apply_decision( $verify_result, array( 'session_id' => 'test' ), null );

		$this->assertSame( FraudDecision::Block, $result );
	}

	/**
	 * @testdox Records the received challenge decision with the applied allow while returning allow.
	 */
	public function test_records_challenge_decision_and_returns_allow(): void {
		$verify_result = VerifyResult::create( FraudDecision::Challenge, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Allow, $this->anything() );

		$result = $this->sut->apply_decision( $verify_result, array( 'session_id' => 'test' ), null );

		$this->assertSame( FraudDecision::Allow, $result );
	}

	/**
	 * @testdox Records the allow decision as both received and applied.
	 */
	public function test_records_allow_decision(): void {
		$verify_result = VerifyResult::create( FraudDecision::Allow, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Allow, $this->anything() );

		$this->sut->apply_decision( $verify_result, array( 'session_id' => 'test' ), null );
	}

	/**
	 * @testdox Forwards a fail-open verify result to the recorder unchanged, so it can derive the verify_error trigger.
	 */
	public function test_forwards_fail_open_result_to_the_recorder(): void {
		$verify_result = VerifyResult::fail_open();

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Allow, $this->anything() );

		$this->sut->apply_decision( $verify_result, array( 'session_id' => 'test' ), null );
	}

	/*
	|--------------------------------------------------------------------------
	| Test Mode Exemption Tests
	|--------------------------------------------------------------------------
	*/

	/**
	 * Session data whose resolved payment data reports the given transaction mode.
	 *
	 * @param mixed $transaction_mode The transaction_mode value of the payment data.
	 * @return array<string, mixed>
	 */
	private static function session_data_with_transaction_mode( $transaction_mode ): array {
		return array(
			'session_id' => 'test',
			'payment'    => array(
				'gateway'          => 'woocommerce_payments',
				'transaction_mode' => $transaction_mode,
			),
		);
	}

	/**
	 * @testdox Allows and records a block for a test mode payment.
	 */
	public function test_test_mode_payment_block_is_allowed(): void {
		$this->automatic_protection->set_enabled( true );
		$verify_result = VerifyResult::create( FraudDecision::Block, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Allow, $this->anything(), null, SessionTrigger::TestMode );

		$result = $this->sut->apply_decision( $verify_result, self::session_data_with_transaction_mode( 'test' ), null );

		$this->assertSame( FraudDecision::Allow, $result, 'A test mode payment must not be blocked automatically' );
		$this->assertLogged( 'info', 'The payment was made in test mode, which automatic blocking skips' );
	}

	/**
	 * @testdox Enforces a block for a payment that is not reported in test mode.
	 * @dataProvider not_test_mode_provider
	 *
	 * @param array<string, mixed> $session_data The session data.
	 */
	public function test_block_is_enforced_when_the_payment_is_not_in_test_mode( array $session_data ): void {
		$this->automatic_protection->set_enabled( true );
		$filter_calls  = $this->count_block_test_mode_payments_filter_calls();
		$verify_result = VerifyResult::create( FraudDecision::Block, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Block, $this->anything(), null, null );

		$result = $this->sut->apply_decision( $verify_result, $session_data, null );

		$this->assertSame( FraudDecision::Block, $result );
		$this->assertSame( 0, $filter_calls->count, 'The filter only runs for test mode payments' );
	}

	/**
	 * Session data whose payment is not reported in test mode.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public function not_test_mode_provider(): array {
		return array(
			'live mode payment'                  => array( self::session_data_with_transaction_mode( 'live' ) ),
			'unknown mode payment'               => array( self::session_data_with_transaction_mode( 'unknown' ) ),
			'non-string transaction mode'        => array( self::session_data_with_transaction_mode( array( 'test' ) ) ),
			'payment data without a mode'        => array( array( 'payment' => array( 'gateway' => 'woocommerce_payments' ) ) ),
			'payment data that was not resolved' => array( array( 'payment' => null ) ),
			'no payment data'                    => array( array( 'session_id' => 'test' ) ),
		);
	}

	/**
	 * @testdox Blocks a test mode payment when the block_test_mode_payments filter returns true.
	 */
	public function test_filter_keeps_automatic_blocking_for_test_mode_payments(): void {
		$this->automatic_protection->set_enabled( true );
		$received = null;
		add_filter(
			'woocommerce_fraud_protection_block_test_mode_payments',
			function ( $block, $session_data ) use ( &$received ) {
				$received = array( $block, $session_data );
				return true;
			},
			10,
			2
		);
		$verify_result = VerifyResult::create( FraudDecision::Block, 'test-session', 0.9 );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Block, $this->anything(), null, null );

		$result = $this->sut->apply_decision( $verify_result, self::session_data_with_transaction_mode( 'test' ), null );

		$this->assertSame( FraudDecision::Block, $result );
		$this->assertIsArray( $received, 'The filter must run for a flagged test mode payment' );
		$this->assertFalse( $received[0], 'The filter defaults to not blocking' );
		$this->assertSame( 'test', $received[1]['payment']['transaction_mode'] );
		$this->assertSame(
			array(
				'risk_score'     => 0.9,
				'payment_method' => 'woocommerce_payments',
			),
			$received[1]['verify_result']
		);
	}

	/**
	 * @testdox Keeps a test mode payment exempt when the block_test_mode_payments filter returns a value that is not a boolean.
	 * @dataProvider invalid_block_test_mode_payments_value_provider
	 *
	 * @param mixed  $value         The value the filter returns.
	 * @param string $argument_type The type the warning reports.
	 */
	public function test_invalid_filter_value_keeps_the_exemption( $value, string $argument_type ): void {
		$this->automatic_protection->set_enabled( true );
		add_filter( 'woocommerce_fraud_protection_block_test_mode_payments', fn() => $value );
		$verify_result = VerifyResult::create( FraudDecision::Block, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Allow, $this->anything(), null, SessionTrigger::TestMode );

		$result = $this->sut->apply_decision( $verify_result, self::session_data_with_transaction_mode( 'test' ), null );

		$this->assertSame( FraudDecision::Allow, $result );
		$this->assertLogged(
			'warning',
			'returned a value that is not a boolean',
			array(
				'filter'        => 'woocommerce_fraud_protection_block_test_mode_payments',
				'argument_type' => $argument_type,
			),
			true
		);
	}

	/**
	 * Values that are not booleans.
	 *
	 * @return array<string, array{mixed, string}>
	 */
	public function invalid_block_test_mode_payments_value_provider(): array {
		return array(
			'string'  => array( 'yes', 'string' ),
			'integer' => array( 1, 'integer' ),
			'null'    => array( null, 'NULL' ),
		);
	}

	/**
	 * @testdox Keeps a test mode payment exempt when the block_test_mode_payments filter throws.
	 */
	public function test_throwing_filter_keeps_the_exemption(): void {
		$this->automatic_protection->set_enabled( true );
		add_filter(
			'woocommerce_fraud_protection_block_test_mode_payments',
			function () {
				throw new \RuntimeException( 'Broken callback' );
			}
		);
		$verify_result = VerifyResult::create( FraudDecision::Block, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Allow, $this->anything(), null, SessionTrigger::TestMode );

		$result = $this->sut->apply_decision( $verify_result, self::session_data_with_transaction_mode( 'test' ), null );

		$this->assertSame( FraudDecision::Allow, $result );
		$this->assertLogged(
			'warning',
			'Filter `woocommerce_fraud_protection_block_test_mode_payments` threw',
			array(
				'filter'          => 'woocommerce_fraud_protection_block_test_mode_payments',
				'exception_class' => \RuntimeException::class,
			),
			true
		);
	}

	/**
	 * @testdox Allows and records as exempt a block that the automated-decision filter returns for a test mode payment.
	 */
	public function test_test_mode_payment_allows_a_filter_block(): void {
		$this->automatic_protection->set_enabled( true );
		add_filter( 'woocommerce_fraud_protection_automated_decision', fn() => FraudDecision::Block );
		$verify_result = VerifyResult::create( FraudDecision::Allow, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Allow, $this->anything(), null, SessionTrigger::TestMode );

		$result = $this->sut->apply_decision( $verify_result, self::session_data_with_transaction_mode( 'test' ), null );

		$this->assertSame( FraudDecision::Allow, $result, 'The exemption applies after the filter, like the automatic-protection setting' );
	}

	/**
	 * @testdox Records a block suppressed by disabled automatic protection as flagged, not as a test mode allow.
	 */
	public function test_disabled_automatic_protection_takes_precedence_over_the_exemption(): void {
		$this->automatic_protection->set_enabled( false );
		$filter_calls  = $this->count_block_test_mode_payments_filter_calls();
		$verify_result = VerifyResult::create( FraudDecision::Block, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Allow, $this->anything(), null, null );

		$result = $this->sut->apply_decision( $verify_result, self::session_data_with_transaction_mode( 'test' ), null );

		$this->assertSame( FraudDecision::Allow, $result );
		$this->assertSame( 0, $filter_calls->count, 'The filter does not run when automatic blocking is off' );
	}

	/**
	 * @testdox Records an allow for a test mode payment as a plain allow.
	 */
	public function test_allow_for_a_test_mode_payment_is_not_marked_as_exempt(): void {
		$filter_calls  = $this->count_block_test_mode_payments_filter_calls();
		$verify_result = VerifyResult::create( FraudDecision::Allow, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Allow, $this->anything(), null, null );

		$result = $this->sut->apply_decision( $verify_result, self::session_data_with_transaction_mode( 'test' ), null );

		$this->assertSame( FraudDecision::Allow, $result );
		$this->assertSame( 0, $filter_calls->count, 'The filter only runs for payments that would be blocked' );
	}

	/**
	 * @testdox A matching merchant block rule still blocks a test mode payment.
	 */
	public function test_block_rule_enforces_for_a_test_mode_payment(): void {
		$this->rule_evaluator->expects( $this->once() )->method( 'evaluate_for_session' )->willReturn( $this->a_matching_rule( FraudDecision::Block ) );

		$result = $this->apply_prepared_decision( VerifyResult::create( FraudDecision::Block, 'test-session' ), self::session_data_with_transaction_mode( 'test' ) );

		$this->assertSame( FraudDecision::Block, $result, 'The merchant block rule must enforce for test mode payments' );
	}

	/**
	 * Count the calls to the block_test_mode_payments filter, leaving its value unchanged.
	 *
	 * @return \stdClass An object whose `count` property holds the number of calls.
	 */
	private function count_block_test_mode_payments_filter_calls(): \stdClass {
		$calls        = new \stdClass();
		$calls->count = 0;
		add_filter(
			'woocommerce_fraud_protection_block_test_mode_payments',
			function ( $block ) use ( $calls ) {
				++$calls->count;
				return $block;
			}
		);

		return $calls;
	}

	/*
	|--------------------------------------------------------------------------
	| Merchant Rules Tests
	|--------------------------------------------------------------------------
	*/

	/**
	 * A rule with the given action, as the evaluator would return it.
	 *
	 * @param FraudDecision $action The rule action.
	 * @param string        $field  The rule condition field.
	 * @return Rule
	 */
	private function a_matching_rule( FraudDecision $action, string $field = 'email' ): Rule {
		return Rule::from_row(
			array(
				'id'         => 7,
				'action'     => $action->value,
				'status'     => 'active',
				'position'   => 1,
				'conditions' => wp_json_encode(
					array(
						'field'    => $field,
						'operator' => 'equals',
						'value'    => 'someone@example.com',
					)
				),
				'created_at' => '2026-07-27 00:00:00',
			)
		);
	}

	/**
	 * Prepare verification context and apply the decision with the same rule result.
	 *
	 * @param VerifyResult         $result       The verification result.
	 * @param array<string, mixed> $session_data The verification context.
	 * @return FraudDecision
	 */
	private function apply_prepared_decision( VerifyResult $result, array $session_data ): FraudDecision {
		$prepared = $this->sut->prepare_verification( $session_data );

		return $this->sut->apply_decision( $result, $session_data, $prepared['matched_rule'] );
	}

	/**
	 * @testdox A matching merchant block rule enforces when automatic protection is disabled.
	 */
	public function test_matching_block_rule_enforces_when_automatic_protection_is_disabled(): void {
		$this->rule_evaluator->expects( $this->once() )->method( 'evaluate_for_session' )->willReturn( $this->a_matching_rule( FraudDecision::Block ) );

		$result = $this->apply_prepared_decision( VerifyResult::create( FraudDecision::Allow, 'test-session' ), array( 'session_id' => 'test' ) );

		$this->assertSame( FraudDecision::Block, $result, 'The merchant block rule must enforce while automatic protection is disabled' );
		$this->assertLogged( 'info', 'Merchant rule 7 decided the session: "block"' );
	}

	/**
	 * @testdox A matching merchant allow rule overrides a Blackbox block verdict.
	 */
	public function test_matching_allow_rule_overrides_block_verdict(): void {
		$this->rule_evaluator->method( 'evaluate_for_session' )->willReturn( $this->a_matching_rule( FraudDecision::Allow ) );

		$result = $this->apply_prepared_decision( VerifyResult::create( FraudDecision::Block, 'test-session' ), array( 'session_id' => 'test' ) );

		$this->assertSame( FraudDecision::Allow, $result );
	}

	/**
	 * @testdox A matching rule bypasses the decision filter entirely.
	 */
	public function test_matching_rule_bypasses_decision_filter(): void {
		$filter_called = false;
		add_filter(
			'woocommerce_fraud_protection_automated_decision',
			function ( $decision ) use ( &$filter_called ) {
				unset( $decision );
				$filter_called = true;
				return FraudDecision::Block;
			}
		);

		$this->rule_evaluator->method( 'evaluate_for_session' )->willReturn( $this->a_matching_rule( FraudDecision::Allow ) );

		$result = $this->apply_prepared_decision( VerifyResult::create( FraudDecision::Block, 'test-session' ), array( 'session_id' => 'test' ) );

		$this->assertSame( FraudDecision::Allow, $result, 'The rule action must be final' );
		$this->assertFalse( $filter_called, 'The decision filter must not run when a merchant rule decided the session' );
	}

	/**
	 * @testdox Records the received decision with the rule action and the matched rule when a rule decides.
	 */
	public function test_records_matched_rule(): void {
		$rule = $this->a_matching_rule( FraudDecision::Block );
		$this->rule_evaluator->method( 'evaluate_for_session' )->willReturn( $rule );

		$verify_result = VerifyResult::create( FraudDecision::Allow, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Block, $this->anything(), $rule );

		$this->apply_prepared_decision( $verify_result, array( 'session_id' => 'test' ) );
	}

	/**
	 * @testdox Records no matched rule when no rule decided the session.
	 */
	public function test_records_null_matched_rule_when_no_rule_matches(): void {
		$verify_result = VerifyResult::create( FraudDecision::Allow, 'test-session' );

		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( $verify_result, FraudDecision::Allow, $this->anything(), null );

		$this->apply_prepared_decision( $verify_result, array( 'session_id' => 'test' ) );
	}

	/**
	 * @testdox Fires the rule_applied action with the rule id and the applied and received decisions when a rule decides.
	 */
	public function test_rule_applied_action_fires_with_rule_details(): void {
		$this->rule_evaluator->method( 'evaluate_for_session' )->willReturn( $this->a_matching_rule( FraudDecision::Block ) );

		$action_args = null;
		add_action(
			'woocommerce_fraud_protection_rule_applied',
			function ( ...$args ) use ( &$action_args ) {
				$action_args = $args;
			},
			10,
			4
		);

		$session_data = array( 'session_id' => 'test' );
		$prepared     = $this->sut->prepare_verification( $session_data );
		$session_data = array_merge( $session_data, $prepared['context'] );
		$this->sut->apply_decision( VerifyResult::create( FraudDecision::Allow, 'test-session', 0.42 ), $session_data, $prepared['matched_rule'] );

		$expected_session_data = array(
			'session_id'                  => 'test',
			'automatic_protection_status' => 'default_enabled',
			'automatic_protection_source' => 'auto_enroll',
			'matched_rule_action'         => 'block',
			'matched_rule_type'           => 'email',
			'verify_result'               => array(
				'risk_score'     => 0.42,
				'payment_method' => '',
			),
		);
		$this->assertSame( array( 7, FraudDecision::Block, FraudDecision::Allow, $expected_session_data ), $action_args );
	}

	/**
	 * @testdox Does not fire the rule_applied action when no rule decided the session.
	 */
	public function test_rule_applied_action_does_not_fire_without_rule_match(): void {
		$action_fired = false;
		add_action(
			'woocommerce_fraud_protection_rule_applied',
			function () use ( &$action_fired ) {
				$action_fired = true;
			}
		);

		$this->apply_prepared_decision( VerifyResult::create( FraudDecision::Allow, 'test-session' ), array( 'session_id' => 'test' ) );

		$this->assertFalse( $action_fired, 'The action must only fire for rule-decided sessions' );
	}

	/**
	 * @testdox A throwing rule_applied listener does not change the rule outcome.
	 */
	public function test_throwing_rule_applied_listener_does_not_change_the_outcome(): void {
		$this->rule_evaluator->method( 'evaluate_for_session' )->willReturn( $this->a_matching_rule( FraudDecision::Block ) );

		add_action(
			'woocommerce_fraud_protection_rule_applied',
			function () {
				throw new \RuntimeException( 'Broken listener' );
			}
		);

		$result = $this->apply_prepared_decision( VerifyResult::create( FraudDecision::Allow, 'test-session' ), array( 'session_id' => 'test' ) );

		$this->assertSame( FraudDecision::Block, $result, 'The rule decision must survive a throwing listener' );
		$this->assertLogged( 'warning', 'A callback hooked to `woocommerce_fraud_protection_rule_applied` threw an exception.' );
	}

	/**
	 * @testdox A rule that matches the current request replaces a supplied decision, which is recorded and announced as the received decision.
	 */
	public function test_matching_rule_replaces_a_supplied_decision(): void {
		$rule         = $this->a_matching_rule( FraudDecision::Block );
		$session_data = array(
			'source'  => 'blocks_checkout',
			'payment' => array( 'gateway' => 'my_gateway' ),
		);
		$this->rule_evaluator->expects( $this->once() )->method( 'evaluate_for_session' )->with( $session_data )->willReturn( $rule );
		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->with( VerifyResult::create( FraudDecision::Allow, 'earlier-session' ), FraudDecision::Block, $session_data, $rule );

		$action_args = null;
		add_action(
			'woocommerce_fraud_protection_rule_applied',
			function ( ...$args ) use ( &$action_args ) {
				$action_args = $args;
			},
			10,
			4
		);

		$result = $this->sut->apply_rules_to_supplied_decision( FraudDecision::Allow, 'earlier-session', $session_data );

		$this->assertSame( FraudDecision::Block, $result );
		$this->assertSame( array( 7, FraudDecision::Block, FraudDecision::Allow ), array_slice( $action_args, 0, 3 ) );
		$this->assertSame( 'my_gateway', $action_args[3]['verify_result']['payment_method'] );
		$this->assertLogged( 'info', 'Merchant rule 7 decided the session: "block" (received decision was "allow").' );
	}

	/**
	 * @testdox Without a matching rule, a supplied decision is left to the caller and nothing is recorded or announced.
	 */
	public function test_supplied_decision_is_left_alone_without_a_matching_rule(): void {
		$this->rule_evaluator->method( 'evaluate_for_session' )->willReturn( null );
		$this->event_recorder->expects( $this->never() )->method( 'record_decision' );

		$action_fired = false;
		add_action(
			'woocommerce_fraud_protection_rule_applied',
			function () use ( &$action_fired ) {
				$action_fired = true;
			}
		);

		$this->assertNull( $this->sut->apply_rules_to_supplied_decision( FraudDecision::Block, 'earlier-session', array( 'source' => 'blocks_checkout' ) ) );
		$this->assertFalse( $action_fired );
	}

	/**
	 * @testdox A rule that matches the current request still replaces a supplied decision when applying the rule throws, and the error is logged and forwarded.
	 */
	public function test_matching_rule_replaces_a_supplied_decision_when_applying_it_throws(): void {
		$this->spy_on_controller_logging();
		$this->rule_evaluator->method( 'evaluate_for_session' )->willReturn( $this->a_matching_rule( FraudDecision::Block ) );
		$this->event_recorder
			->expects( $this->once() )
			->method( 'record_decision' )
			->willThrowException( new \RuntimeException( 'Recorder exploded' ) );

		$result = $this->sut->apply_rules_to_supplied_decision( FraudDecision::Allow, 'earlier-session', array( 'source' => 'blocks_checkout' ) );

		$this->assertSame( FraudDecision::Block, $result );
		$this->assertLogged(
			'error',
			'Applying a merchant rule to a supplied decision failed, applying the matched merchant rule',
			array(
				'event_source'      => 'blocks_checkout',
				'session_id'        => 'earlier-session',
				'matched_rule_id'   => 7,
				'final_decision'    => 'block',
				'decision_received' => 'allow',
				'exception_class'   => \RuntimeException::class,
			),
			true
		);
	}

	/**
	 * @testdox An error while evaluating the rules for a supplied decision is left to the caller.
	 */
	public function test_rule_evaluation_error_for_a_supplied_decision_propagates(): void {
		$this->rule_evaluator->method( 'evaluate_for_session' )->willThrowException( new \RuntimeException( 'Rule store exploded' ) );
		$this->event_recorder->expects( $this->never() )->method( 'record_decision' );

		$this->expectException( \RuntimeException::class );

		$this->sut->apply_rules_to_supplied_decision( FraudDecision::Block, 'earlier-session', array( 'source' => 'blocks_checkout' ) );
	}
}
