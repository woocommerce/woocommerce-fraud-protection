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
	 *
	 * @throws \RuntimeException When the cart items can't be encoded, so that no decision is kept or reused for them.
	 */
	public static function of_current_cart(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return '';
		}

		$quantities = array();
		foreach ( WC()->cart->get_cart() as $key => $item ) {
			$quantity = is_array( $item ) && is_numeric( $item['quantity'] ?? null ) ? (float) $item['quantity'] : 0;
			// JSON can't encode INF or NAN, which a store that accepts decimal quantities can hold.
			$quantities[ (string) $key ] = is_float( $quantity ) && ! is_finite( $quantity ) ? (string) $quantity : $quantity;
		}
		ksort( $quantities );

		if ( array() === $quantities ) {
			return '';
		}

		$encoded = wp_json_encode( $quantities );
		if ( false === $encoded ) {
			throw new \RuntimeException( 'The cart items could not be encoded.' );
		}

		return md5( $encoded );
	}
}
