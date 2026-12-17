<?php
/**
 * PayPalPaymentsGatewayStub class file.
 */

declare( strict_types = 1 );

// The PayPal Payments plugin's gateways are identified by their namespace, so the stub lives in it.
namespace WooCommerce\PayPalCommerce\Tests;

if ( ! class_exists( __NAMESPACE__ . '\PayPalPaymentsGatewayStub', false ) ) {
	/**
	 * A gateway of the PayPal Payments plugin, with a chosen ID.
	 */
	class PayPalPaymentsGatewayStub extends \WC_Payment_Gateway {

		/**
		 * Constructor.
		 *
		 * @param string $id Gateway ID.
		 */
		public function __construct( string $id ) {
			$this->id      = $id;
			$this->enabled = 'yes';
		}
	}
}
