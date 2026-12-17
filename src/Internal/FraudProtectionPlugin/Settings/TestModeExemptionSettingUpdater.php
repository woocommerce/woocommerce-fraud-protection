<?php
/**
 * TestModeExemptionSettingUpdater class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Updates the test mode exemption and records confirmed changes.
 */
class TestModeExemptionSettingUpdater {

	/**
	 * Test mode exemption setting.
	 *
	 * @var TestModeExemptionSetting
	 */
	private TestModeExemptionSetting $setting;

	/**
	 * Settings telemetry.
	 *
	 * @var SettingsTelemetry
	 */
	private SettingsTelemetry $telemetry;

	/**
	 * Initialize with dependencies.
	 *
	 * @internal
	 *
	 * @param TestModeExemptionSetting $setting   Test mode exemption setting.
	 * @param SettingsTelemetry        $telemetry Settings telemetry.
	 */
	final public function init( TestModeExemptionSetting $setting, SettingsTelemetry $telemetry ): void {
		$this->setting   = $setting;
		$this->telemetry = $telemetry;
	}

	/**
	 * Store an explicit test mode exemption state.
	 *
	 * @param bool                  $enabled Whether automatic blocking skips payments made in test mode.
	 * @param SettingsChangeChannel $channel Change channel.
	 * @return bool Whether the requested value is stored.
	 */
	public function set_enabled( bool $enabled, SettingsChangeChannel $channel ): bool {
		$before = $this->setting->get_status();
		if ( ! $this->setting->set_enabled( $enabled ) ) {
			return false;
		}

		if ( $before !== $this->setting->get_status() ) {
			$this->telemetry->record_test_mode_exemption_change( $enabled ? TestModeExemptionChange::Enabled : TestModeExemptionChange::Disabled, $channel );
		}

		return true;
	}

	/**
	 * Reset the test mode exemption to its code default.
	 *
	 * @param SettingsChangeChannel $channel Change channel.
	 * @return bool Whether the stored value is absent.
	 */
	public function reset( SettingsChangeChannel $channel ): bool {
		$before = $this->setting->get_status();
		if ( ! $this->setting->reset() ) {
			return false;
		}

		if ( $before !== $this->setting->get_status() ) {
			$this->telemetry->record_test_mode_exemption_change( TestModeExemptionChange::Reset, $channel );
		}

		return true;
	}
}
