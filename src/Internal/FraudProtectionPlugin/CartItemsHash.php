<?php
/**
 * CartItemsHash class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin;

defined( 'ABSPATH' ) || exit;

/**
 * Hashes the items of the current cart, to tell whether a kept decision still covers them.
 */
final class CartItemsHash {

	/**
	 * This class only exposes static helpers.
	 */
	private function __construct() {}

	/**
	 * Get a hash of the current cart items and their quantities.
	 *
	 * Unlike `WC_Cart::get_cart_hash()`, it leaves out the total, which changes when shipping
	 * or taxes are calculated after the verified request. Each cart item key already identifies
	 * the product, its variation and its item data.
	 *
	 * @return string The hash, or an empty string without cart items.
	 */
	public static function of_current_cart(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return '';
		}

		$quantities = array();
		foreach ( WC()->cart->get_cart() as $key => $item ) {
			$quantities[ (string) $key ] = is_array( $item ) && is_numeric( $item['quantity'] ?? null ) ? (float) $item['quantity'] : 0;
		}
		ksort( $quantities );

		return array() === $quantities ? '' : md5( (string) wp_json_encode( $quantities ) );
	}
}
