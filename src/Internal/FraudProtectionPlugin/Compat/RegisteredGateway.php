<?php
/**
 * RegisteredGateway class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Tells which plugin owns a payment gateway registered with WooCommerce.
 *
 * A compatibility layer registers its resolver for a gateway ID pattern, and another plugin's
 * gateway can have an ID that matches it. Before a layer reports a setting that belongs to the
 * plugin it supports, such as that plugin's site-wide test mode, it checks that the attempt's
 * gateway is one of that plugin's own.
 */
final class RegisteredGateway {

	/**
	 * This class only exposes static helpers.
	 */
	private function __construct() {}

	/**
	 * Check whether the registered gateway with an ID is an instance of one of some classes.
	 *
	 * @param string   $gateway_id  The gateway ID.
	 * @param string[] $class_names The class names. A class that isn't loaded matches no gateway.
	 * @return bool False also when no gateway with the ID is registered.
	 */
	public static function is_instance_of( string $gateway_id, array $class_names ): bool {
		$gateway = self::find( $gateway_id );
		if ( null === $gateway ) {
			return false;
		}

		foreach ( $class_names as $class_name ) {
			if ( $gateway instanceof $class_name ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check whether the class of the registered gateway with an ID is in a namespace.
	 *
	 * @param string $gateway_id       The gateway ID.
	 * @param string $namespace_prefix The namespace, without leading or trailing backslashes.
	 * @return bool False also when no gateway with the ID is registered.
	 */
	public static function is_in_namespace( string $gateway_id, string $namespace_prefix ): bool {
		$gateway = self::find( $gateway_id );

		return null !== $gateway && str_starts_with( get_class( $gateway ), $namespace_prefix . '\\' );
	}

	/**
	 * Find the registered gateway with an ID.
	 *
	 * @param string $gateway_id The gateway ID.
	 * @return object|null The gateway, or null when none is registered with the ID or the gateways can't be read.
	 */
	private static function find( string $gateway_id ): ?object {
		try {
			$gateways = WC()->payment_gateways()->payment_gateways();
		} catch ( \Throwable $e ) {
			return null;
		}

		$gateway = is_array( $gateways ) ? ( $gateways[ $gateway_id ] ?? null ) : null;

		return is_object( $gateway ) ? $gateway : null;
	}
}
