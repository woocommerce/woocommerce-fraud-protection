<?php
/**
 * TestModeExemptionSettingUpdaterTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\FraudProtectionPlugin\Settings;

use Automattic\WooCommerce\FraudProtection\Tests\FraudProtectionUnitTestCase;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\SettingStatus;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\SettingsChangeChannel;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\SettingsTelemetry;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\TestModeExemptionChange;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\TestModeExemptionSetting;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\TestModeExemptionSettingUpdater;

/**
 * Tests for TestModeExemptionSettingUpdater.
 */
class TestModeExemptionSettingUpdaterTest extends FraudProtectionUnitTestCase {

	private const OPTION_NAME = 'woocommerce_fraud_protection_test_mode_exemption';

	/**
	 * The System Under Test.
	 *
	 * @var TestModeExemptionSettingUpdater
	 */
	private $sut;

	/** @var TestModeExemptionSetting */
	private $setting;

	/** @var SettingsTelemetry&\PHPUnit\Framework\MockObject\MockObject */
	private $telemetry;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->setting = new TestModeExemptionSetting();
		$this->setting->reset();
		$this->telemetry = $this->createMock( SettingsTelemetry::class );
		$this->sut       = new TestModeExemptionSettingUpdater();
		$this->sut->init( $this->setting, $this->telemetry );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		remove_all_filters( 'pre_update_option_' . self::OPTION_NAME );
		$this->setting->reset();
		parent::tearDown();
	}

	/**
	 * @testdox A changed write records its change and channel.
	 *
	 * @dataProvider changed_write_provider
	 *
	 * @param ?bool                   $before  The stored state before the write, or null for the default.
	 * @param bool                    $enabled Requested state.
	 * @param SettingsChangeChannel   $channel Change channel.
	 * @param TestModeExemptionChange $change  Expected recorded change.
	 */
	public function test_changed_write_records_change( ?bool $before, bool $enabled, SettingsChangeChannel $channel, TestModeExemptionChange $change ): void {
		if ( null !== $before ) {
			$this->setting->set_enabled( $before );
		}
		$this->telemetry->expects( $this->once() )
			->method( 'record_test_mode_exemption_change' )
			->with( $change, $channel );

		$this->assertTrue( $this->sut->set_enabled( $enabled, $channel ) );
		$this->assertSame( $enabled, $this->setting->is_enabled() );
	}

	/**
	 * Provide changed writes.
	 *
	 * @return array<string, array{?bool, bool, SettingsChangeChannel, TestModeExemptionChange}>
	 */
	public function changed_write_provider(): array {
		return array(
			'enable from default in settings' => array( null, true, SettingsChangeChannel::Settings, TestModeExemptionChange::Enabled ),
			'explicitly disable a default'    => array( null, false, SettingsChangeChannel::Cli, TestModeExemptionChange::Disabled ),
			'disable from enabled'            => array( true, false, SettingsChangeChannel::Settings, TestModeExemptionChange::Disabled ),
		);
	}

	/**
	 * @testdox A write that keeps the stored state records nothing.
	 */
	public function test_unchanged_write_records_nothing(): void {
		$this->setting->set_enabled( true );
		$this->telemetry->expects( $this->never() )->method( 'record_test_mode_exemption_change' );

		$this->assertTrue( $this->sut->set_enabled( true, SettingsChangeChannel::Settings ) );
	}

	/**
	 * @testdox A failed write records nothing.
	 */
	public function test_failed_write_records_nothing(): void {
		add_filter( 'pre_update_option_' . self::OPTION_NAME, '__return_false' );
		$this->telemetry->expects( $this->never() )->method( 'record_test_mode_exemption_change' );

		$this->assertFalse( $this->sut->set_enabled( true, SettingsChangeChannel::Settings ) );
	}

	/**
	 * @testdox A reset records the change only when a state was stored.
	 */
	public function test_reset_records_change_only_when_state_was_stored(): void {
		$this->telemetry->expects( $this->once() )
			->method( 'record_test_mode_exemption_change' )
			->with( TestModeExemptionChange::Reset, SettingsChangeChannel::Cli );

		$this->assertTrue( $this->sut->reset( SettingsChangeChannel::Cli ), 'Resetting the default must succeed' );

		$this->setting->set_enabled( true );
		$this->assertTrue( $this->sut->reset( SettingsChangeChannel::Cli ) );
		$this->assertSame( SettingStatus::DefaultDisabled, $this->setting->get_status() );
	}
}
