<?php
/**
 * TestModeExemptionChange enum file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Describes a test mode exemption setting change.
 */
enum TestModeExemptionChange: string {
	case Enabled  = 'enabled';
	case Disabled = 'disabled';
	case Reset    = 'reset';
}
