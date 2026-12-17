<?php
/**
 * TestModeExemptionSettingTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\FraudProtectionPlugin\Settings;

use Automattic\WooCommerce\FraudProtection\Tests\FraudProtectionUnitTestCase;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\SettingStatus;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\TestModeExemptionSetting;

/**
 * Tests for the TestModeExemptionSetting class.
 */
class TestModeExemptionSettingTest extends FraudProtectionUnitTestCase {

	private const OPTION_NAME = 'woocommerce_fraud_protection_test_mode_exemption';

	/**
	 * The System Under Test.
	 *
	 * @var TestModeExemptionSetting
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		delete_option( self::OPTION_NAME );
		$this->sut = new TestModeExemptionSetting();
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		delete_option( self::OPTION_NAME );
		parent::tearDown();
	}

	/**
	 * @testdox Test mode payments are not exempt from automatic blocking by default.
	 */
	public function test_absent_setting_is_default_disabled(): void {
		$this->assertSame( SettingStatus::DefaultDisabled, $this->sut->get_status() );
		$this->assertFalse( $this->sut->is_enabled() );
	}

	/**
	 * @testdox Reads the stored state, treating an unexpected stored value as the default.
	 * @dataProvider stored_value_provider
	 *
	 * @param mixed         $stored_value    The stored option value.
	 * @param SettingStatus $expected_status The expected status.
	 * @param bool          $expected_on     Whether the exemption is expected to be enabled.
	 */
	public function test_reads_stored_state( $stored_value, SettingStatus $expected_status, bool $expected_on ): void {
		update_option( self::OPTION_NAME, $stored_value );

		$this->assertSame( $expected_status, $this->sut->get_status() );
		$this->assertSame( $expected_on, $this->sut->is_enabled() );
	}

	/**
	 * Stored values and the state they represent.
	 *
	 * @return array<string, array{mixed, SettingStatus, bool}>
	 */
	public function stored_value_provider(): array {
		return array(
			'enabled'          => array( 'yes', SettingStatus::Enabled, true ),
			'disabled'         => array( 'no', SettingStatus::Disabled, false ),
			'unexpected value' => array( '1', SettingStatus::DefaultDisabled, false ),
			'non-string value' => array( array( 'yes' ), SettingStatus::DefaultDisabled, false ),
		);
	}

	/**
	 * @testdox Stores an explicit state and resets to the default.
	 */
	public function test_set_and_reset(): void {
		$this->assertTrue( $this->sut->set_enabled( true ) );
		$this->assertSame( SettingStatus::Enabled, $this->sut->get_status() );

		$this->assertTrue( $this->sut->set_enabled( false ) );
		$this->assertSame( SettingStatus::Disabled, $this->sut->get_status() );

		$this->assertTrue( $this->sut->reset() );
		$this->assertSame( SettingStatus::DefaultDisabled, $this->sut->get_status() );
		$this->assertFalse( get_option( self::OPTION_NAME, false ) );
	}
}
