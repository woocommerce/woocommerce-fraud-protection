<?php
/**
 * SettingsRestControllerTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\FraudProtectionPlugin\Settings;

use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Logging\FraudProtectionLogger;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionEventStore;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\AutomaticProtectionSetting;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\AutomaticProtectionSettingUpdater;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\SettingsChangeChannel;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\SettingsRestController;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\SettingsTelemetry;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\TestModeExemptionChange;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\TestModeExemptionSetting;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\TestModeExemptionSettingUpdater;

/**
 * Tests for SettingsRestController.
 */
class SettingsRestControllerTest extends \WC_REST_Unit_Test_Case {

	private const OPTION_NAME              = 'woocommerce_fraud_protection_automatic_protection';
	private const OPT_OUT_DATE_OPTION_NAME = 'woocommerce_fraud_protection_automatic_protection_opted_out_at';
	private const TEST_MODE_OPTION_NAME    = 'woocommerce_fraud_protection_test_mode_exemption';

	/** @var AutomaticProtectionSetting */
	private $setting;

	/** @var SessionEventStore&\PHPUnit\Framework\MockObject\MockObject */
	private $event_store;

	/** @var TestModeExemptionSetting */
	private $test_mode_exemption;

	/** @var TestModeExemptionSettingUpdater */
	private $test_mode_exemption_updater;

	/** @var AutomaticProtectionSettingUpdater */
	private $updater;

	/** @var SettingsTelemetry&\PHPUnit\Framework\MockObject\MockObject */
	private $telemetry;

	/** @var array{flagged_by_fraud_prevention: int, blocked_automatically: int, allowed_by_rules: int, blocked_by_rules: int} */
	private $performance_counts;

	/**
	 * The System Under Test.
	 *
	 * @var SettingsRestController
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->server              = new \WP_REST_Server();
		$GLOBALS['wp_rest_server'] = $this->server;
		$this->setting             = new AutomaticProtectionSetting();
		$this->setting->reset();
		$this->test_mode_exemption = new TestModeExemptionSetting();
		$this->test_mode_exemption->reset();
		$this->performance_counts = array(
			'flagged_by_fraud_prevention' => 0,
			'blocked_automatically'       => 0,
			'allowed_by_rules'            => 0,
			'blocked_by_rules'            => 0,
		);
		$this->event_store        = $this->createMock( SessionEventStore::class );
		$this->event_store->method( 'get_performance_counts' )->willReturnCallback( fn() => $this->performance_counts );
		$this->telemetry = $this->createMock( SettingsTelemetry::class );
		$this->updater   = new AutomaticProtectionSettingUpdater();
		$this->updater->init( $this->setting, $this->telemetry, $this->createMock( FraudProtectionLogger::class ) );
		$this->test_mode_exemption_updater = new TestModeExemptionSettingUpdater();
		$this->test_mode_exemption_updater->init( $this->test_mode_exemption, $this->telemetry );
		$this->sut = new SettingsRestController();
		$this->sut->init( $this->setting, $this->updater, $this->event_store, $this->test_mode_exemption, $this->test_mode_exemption_updater );
		$this->sut->register_routes();
		wp_set_current_user( 1 );
	}

	/**
	 * @testdox An authorized read returns the enabled default without writing it.
	 */
	public function test_get_returns_effective_default_without_write(): void {
		$response = $this->server->dispatch( new \WP_REST_Request( 'GET', '/wc-admin/fraud-protection/settings' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'automatic_protection'            => true,
				'automatic_protection_opted_out'  => false,
				'automatic_protection_enabled_at' => null,
				'test_mode_exemption'             => false,
				'performance'                     => $this->performance_counts,
			),
			$response->get_data()
		);
		$this->assertNull( get_option( self::OPTION_NAME, null ) );
	}

	/**
	 * @testdox An authorized read returns the recorded performance counts.
	 */
	public function test_get_returns_performance_counts(): void {
		$this->performance_counts = array(
			'flagged_by_fraud_prevention' => 12,
			'blocked_automatically'       => 3,
			'allowed_by_rules'            => 4,
			'blocked_by_rules'            => 5,
		);

		$response = $this->server->dispatch( new \WP_REST_Request( 'GET', '/wc-admin/fraud-protection/settings' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $this->performance_counts, $response->get_data()['performance'] );
	}

	/**
	 * @testdox An enabled update stores and returns the setting.
	 */
	public function test_post_stores_enabled_setting(): void {
		update_option( self::OPTION_NAME, 'no' );
		$this->event_store->expects( $this->never() )->method( 'get_performance_counts' );

		$response = $this->server->dispatch( $this->post_request( array( 'automatic_protection' => true ) ) );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( true, $data['automatic_protection'] );
		$this->assertSame( false, $data['automatic_protection_opted_out'] );
		// Turning protection on records the enable date, returned as RFC3339.
		$this->assertMatchesRegularExpression(
			'/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/',
			$data['automatic_protection_enabled_at']
		);
		$this->assertSame( 'yes', get_option( self::OPTION_NAME ) );
	}

	/**
	 * @testdox A disabled update stores and returns the setting.
	 */
	public function test_post_stores_explicit_disabled_choice(): void {
		$this->setting->set_enabled( true );

		$response = $this->server->dispatch( $this->post_request( array( 'automatic_protection' => false ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'automatic_protection'            => false,
				'automatic_protection_opted_out'  => false,
				'automatic_protection_enabled_at' => null,
				'test_mode_exemption'             => false,
			),
			$response->get_data()
		);
		$this->assertSame( 'no', get_option( self::OPTION_NAME ) );
	}

	/**
	 * @testdox A performance query failure returns the generic settings load error.
	 */
	public function test_get_returns_error_when_performance_query_fails(): void {
		$event_store = $this->createMock( SessionEventStore::class );
		$event_store->method( 'get_performance_counts' )->willThrowException( new \RuntimeException( 'Database details' ) );
		$this->sut->init( $this->setting, $this->updater, $event_store, $this->test_mode_exemption, $this->test_mode_exemption_updater );

		$response = $this->server->dispatch( new \WP_REST_Request( 'GET', '/wc-admin/fraud-protection/settings' ) );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'woocommerce_fraud_protection_settings_not_loaded', $response->get_data()['code'] );
		$this->assertSame( 'The fraud prevention settings could not be loaded.', $response->get_data()['message'] );
	}

	/**
	 * @testdox Missing and invalid values do not change the setting.
	 *
	 * @dataProvider invalid_request_provider
	 *
	 * @param array<string, mixed> $data Request body.
	 */
	public function test_invalid_requests_do_not_change_setting( array $data ): void {
		$response = $this->server->dispatch( $this->post_request( $data ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertNull( get_option( self::OPTION_NAME, null ) );
		$this->assertNull( get_option( self::TEST_MODE_OPTION_NAME, null ) );
	}

	/**
	 * Provide invalid settings requests.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public function invalid_request_provider(): array {
		return array(
			'missing setting'          => array( array() ),
			'invalid value'            => array( array( 'automatic_protection' => 'invalid' ) ),
			'invalid test mode value'  => array( array( 'test_mode_exemption' => 'invalid' ) ),
			'one invalid value of two' => array(
				array(
					'automatic_protection' => true,
					'test_mode_exemption'  => 'invalid',
				),
			),
		);
	}

	/**
	 * @testdox A test mode exemption update stores and returns it without changing automatic blocking.
	 */
	public function test_post_stores_test_mode_exemption_only(): void {
		$this->telemetry->expects( $this->once() )
			->method( 'record_test_mode_exemption_change' )
			->with( TestModeExemptionChange::Enabled, SettingsChangeChannel::Settings );
		$this->telemetry->expects( $this->never() )->method( 'record_automatic_protection_change' );

		$response = $this->server->dispatch( $this->post_request( array( 'test_mode_exemption' => true ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['test_mode_exemption'] );
		$this->assertSame( 'yes', get_option( self::TEST_MODE_OPTION_NAME ) );
		$this->assertNull( get_option( self::OPTION_NAME, null ), 'Automatic blocking must keep its default when the request leaves it out' );

		$read = $this->server->dispatch( new \WP_REST_Request( 'GET', '/wc-admin/fraud-protection/settings' ) );
		$this->assertTrue( $read->get_data()['test_mode_exemption'] );
	}

	/**
	 * @testdox An update with both settings stores both.
	 */
	public function test_post_stores_both_settings(): void {
		$this->test_mode_exemption->set_enabled( true );

		$response = $this->server->dispatch(
			$this->post_request(
				array(
					'automatic_protection' => false,
					'test_mode_exemption'  => false,
				)
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['automatic_protection'] );
		$this->assertFalse( $response->get_data()['test_mode_exemption'] );
		$this->assertSame( 'no', get_option( self::OPTION_NAME ) );
		$this->assertSame( 'no', get_option( self::TEST_MODE_OPTION_NAME ) );
	}

	/**
	 * @testdox A test mode exemption storage failure after a stored automatic blocking change returns an error with the stored values.
	 */
	public function test_test_mode_exemption_storage_failure_returns_error_with_stored_values(): void {
		add_filter( 'pre_update_option_' . self::TEST_MODE_OPTION_NAME, '__return_false' );

		$response = $this->server->dispatch(
			$this->post_request(
				array(
					'automatic_protection' => false,
					'test_mode_exemption'  => true,
				)
			)
		);

		remove_filter( 'pre_update_option_' . self::TEST_MODE_OPTION_NAME, '__return_false' );
		$this->assertSame( 500, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'woocommerce_fraud_protection_setting_not_saved', $data['code'] );
		$this->assertSame( 'The test mode setting could not be saved.', $data['message'] );
		$this->assertSame( 'no', get_option( self::OPTION_NAME ), 'The automatic blocking change was stored before the failure' );
		$this->assertSame(
			array(
				'automatic_protection'            => false,
				'automatic_protection_opted_out'  => false,
				'automatic_protection_enabled_at' => null,
				'test_mode_exemption'             => false,
			),
			$data['data']['settings'],
			'The error must carry the stored values, so the client can show them'
		);
	}

	/**
	 * @testdox A storage failure returns an error.
	 */
	public function test_storage_failure_returns_error(): void {
		add_filter( 'pre_update_option_' . self::OPTION_NAME, '__return_false' );

		$response = $this->server->dispatch( $this->post_request( array( 'automatic_protection' => true ) ) );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'woocommerce_fraud_protection_setting_not_saved', $response->get_data()['code'] );
	}

	/**
	 * @testdox An early-access opt-out is reported and kept when protection is turned on.
	 */
	public function test_early_access_opt_out_is_reported_and_kept_on_enable(): void {
		update_option( self::OPTION_NAME, 'no' );
		update_option( self::OPT_OUT_DATE_OPTION_NAME, '2026-09-22 10:00:00' );

		$response = $this->server->dispatch( new \WP_REST_Request( 'GET', '/wc-admin/fraud-protection/settings' ) );
		$this->assertFalse( $response->get_data()['automatic_protection'] );
		$this->assertTrue( $response->get_data()['automatic_protection_opted_out'] );

		$update = $this->server->dispatch( $this->post_request( array( 'automatic_protection' => true ) ) );
		$this->assertTrue( $update->get_data()['automatic_protection'] );
		$this->assertTrue( $update->get_data()['automatic_protection_opted_out'] );
		$this->assertSame( '2026-09-22 10:00:00', get_option( self::OPT_OUT_DATE_OPTION_NAME ) );
	}

	/**
	 * @testdox The early-access opt-out route is no longer available.
	 */
	public function test_opt_out_route_is_not_registered(): void {
		$this->assertArrayNotHasKey( '/wc-admin/fraud-protection/settings/opt-out', $this->server->get_routes() );
	}

	/**
	 * @testdox Unauthenticated and unauthorized users cannot read or update settings.
	 */
	public function test_permissions_require_woocommerce_management(): void {
		$this->setting->set_enabled( true );

		wp_set_current_user( 0 );
		$unauthenticated_get  = $this->server->dispatch( new \WP_REST_Request( 'GET', '/wc-admin/fraud-protection/settings' ) );
		$unauthenticated_post = $this->server->dispatch( $this->post_request( array( 'automatic_protection' => false ) ) );

		$customer_id = wc_create_new_customer( 'settings-customer@example.com', 'settings-customer', 'password' );
		wp_set_current_user( $customer_id );
		$unauthorized_get  = $this->server->dispatch( new \WP_REST_Request( 'GET', '/wc-admin/fraud-protection/settings' ) );
		$unauthorized_post = $this->server->dispatch( $this->post_request( array( 'automatic_protection' => false ) ) );

		$this->assertSame( 401, $unauthenticated_get->get_status() );
		$this->assertSame( 401, $unauthenticated_post->get_status() );
		$this->assertSame( 403, $unauthorized_get->get_status() );
		$this->assertSame( 403, $unauthorized_post->get_status() );
		$this->assertSame( 'yes', get_option( self::OPTION_NAME ) );
	}

	/**
	 * Create a JSON settings update request.
	 *
	 * @param array<string, mixed> $data Request body.
	 */
	private function post_request( array $data ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/wc-admin/fraud-protection/settings' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $data ) );

		return $request;
	}
}
