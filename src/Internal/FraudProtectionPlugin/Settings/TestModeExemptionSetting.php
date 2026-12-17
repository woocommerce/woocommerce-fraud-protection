<?php
/**
 * TestModeExemptionSetting class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Stores whether automatic blocking skips payments made in test mode.
 *
 * When enabled, a flagged payment attempt is allowed instead of blocked
 * automatically if its resolved payment data reports the gateway's test mode.
 * The setting only matters while automatic protection is enabled, and it
 * never affects merchant block rules. It is off by default.
 */
class TestModeExemptionSetting {

	private const OPTION_NAME = 'woocommerce_fraud_protection_test_mode_exemption';

	/**
	 * Get the setting status.
	 */
	public function get_status(): SettingStatus {
		$option_value = get_option( self::OPTION_NAME, null );

		if ( 'yes' === $option_value ) {
			return SettingStatus::Enabled;
		}

		if ( 'no' === $option_value ) {
			return SettingStatus::Disabled;
		}

		return SettingStatus::DefaultDisabled;
	}

	/**
	 * Check whether automatic blocking skips payments made in test mode.
	 */
	public function is_enabled(): bool {
		return SettingStatus::Enabled === $this->get_status();
	}

	/**
	 * Store an explicit state.
	 *
	 * @param bool $enabled Whether automatic blocking skips payments made in test mode.
	 * @return bool Whether the requested value is stored.
	 */
	public function set_enabled( bool $enabled ): bool {
		$option_value = $enabled ? 'yes' : 'no';

		update_option( self::OPTION_NAME, $option_value );

		return get_option( self::OPTION_NAME, null ) === $option_value;
	}

	/**
	 * Delete the stored state, so the default applies.
	 *
	 * @return bool Whether the state is absent.
	 */
	public function reset(): bool {
		delete_option( self::OPTION_NAME );

		return null === get_option( self::OPTION_NAME, null );
	}
}
