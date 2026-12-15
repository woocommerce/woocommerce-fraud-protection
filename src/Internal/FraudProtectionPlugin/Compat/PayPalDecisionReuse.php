<?php
/**
 * PayPalDecisionReuse class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Holds the PayPal verification sources that earlier versions defined here.
 *
 * {@see PayPalCompat} now keeps the decisions of all PayPal requests through
 * {@see \Automattic\WooCommerce\FraudProtection\GatewayRequestVerifier}.
 *
 * @deprecated 0.4.0 Use the PayPalCompat constants.
 */
class PayPalDecisionReuse {

	/**
	 * Create-order verification source.
	 *
	 * @deprecated 0.4.0 Use PayPalCompat::ORDER_CREATION_SOURCE.
	 */
	public const ORDER_CREATION_SOURCE = PayPalCompat::ORDER_CREATION_SOURCE;

	/**
	 * Setup-token verification source.
	 *
	 * @deprecated 0.4.0 Use PayPalCompat::SETUP_TOKEN_CREATION_SOURCE.
	 */
	public const SETUP_TOKEN_CREATION_SOURCE = PayPalCompat::SETUP_TOKEN_CREATION_SOURCE;

	/**
	 * Vault-order verification source.
	 *
	 * @deprecated 0.4.0 Use PayPalCompat::VAULT_ORDER_CREATION_SOURCE.
	 */
	public const VAULT_ORDER_CREATION_SOURCE = PayPalCompat::VAULT_ORDER_CREATION_SOURCE;
}
