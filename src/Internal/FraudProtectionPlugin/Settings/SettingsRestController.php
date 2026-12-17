<?php
/**
 * SettingsRestController class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings;

use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionEventStore;
use Automattic\WooCommerce\Internal\RestApiControllerBase;

defined( 'ABSPATH' ) || exit;

/**
 * Provides the merchant settings endpoint.
 */
class SettingsRestController extends RestApiControllerBase {

	/**
	 * Settings endpoint route, relative to the REST API root.
	 */
	public const SETTINGS_ROUTE = '/wc-admin/fraud-protection/settings';

	/**
	 * The root namespace for the JSON REST API endpoints.
	 *
	 * @var non-falsy-string
	 */
	protected string $route_namespace = 'wc-admin';

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected string $rest_base = 'fraud-protection/settings';

	/**
	 * Automatic-protection setting.
	 *
	 * @var AutomaticProtectionSetting
	 */
	private AutomaticProtectionSetting $automatic_protection;

	/**
	 * Automatic-protection setting updater.
	 *
	 * @var AutomaticProtectionSettingUpdater
	 */
	private AutomaticProtectionSettingUpdater $updater;

	/**
	 * Session event store.
	 *
	 * @var SessionEventStore
	 */
	private SessionEventStore $event_store;

	/**
	 * Test mode exemption setting.
	 *
	 * @var TestModeExemptionSetting
	 */
	private TestModeExemptionSetting $test_mode_exemption;

	/**
	 * Test mode exemption setting updater.
	 *
	 * @var TestModeExemptionSettingUpdater
	 */
	private TestModeExemptionSettingUpdater $test_mode_exemption_updater;

	/**
	 * Initialize with dependencies.
	 *
	 * @internal
	 *
	 * @param AutomaticProtectionSetting        $automatic_protection Automatic-protection setting.
	 * @param AutomaticProtectionSettingUpdater $updater              Automatic-protection setting updater.
	 * @param SessionEventStore                 $event_store          Session event store.
	 * @param TestModeExemptionSetting          $test_mode_exemption  Test mode exemption setting.
	 * @param TestModeExemptionSettingUpdater   $test_mode_exemption_updater Test mode exemption setting updater.
	 */
	final public function init( AutomaticProtectionSetting $automatic_protection, AutomaticProtectionSettingUpdater $updater, SessionEventStore $event_store, TestModeExemptionSetting $test_mode_exemption, TestModeExemptionSettingUpdater $test_mode_exemption_updater ): void {
		$this->automatic_protection        = $automatic_protection;
		$this->updater                     = $updater;
		$this->event_store                 = $event_store;
		$this->test_mode_exemption         = $test_mode_exemption;
		$this->test_mode_exemption_updater = $test_mode_exemption_updater;
	}

	/**
	 * Get the WooCommerce REST API namespace for the class.
	 *
	 * @return string
	 */
	protected function get_rest_api_namespace(): string {
		return 'wc-admin-fraud-protection-settings';
	}

	/**
	 * Register the supported settings operations.
	 *
	 * @internal
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->route_namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => fn() => $this->get_settings(),
					'permission_callback' => fn( \WP_REST_Request $request ) => $this->check_permission( $request, 'manage_woocommerce' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => fn( \WP_REST_Request $request ) => $this->update_settings( $request ),
					'permission_callback' => fn( \WP_REST_Request $request ) => $this->check_permission( $request, 'manage_woocommerce' ),
					'args'                => array(
						'automatic_protection' => array(
							'type'              => 'boolean',
							'required'          => false,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
						'test_mode_exemption'  => array(
							'type'              => 'boolean',
							'required'          => false,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
					),
				),
				'schema' => fn() => $this->get_item_schema(),
			)
		);
	}

	/**
	 * Read the effective settings.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function get_settings(): \WP_REST_Response|\WP_Error {
		try {
			$performance = $this->event_store->get_performance_counts();
		} catch ( \RuntimeException ) {
			return new \WP_Error( 'woocommerce_fraud_protection_settings_not_loaded', __( 'The fraud prevention settings could not be loaded.', 'woocommerce-fraud-protection' ), array( 'status' => 500 ) );
		}

		return rest_ensure_response(
			array(
				'automatic_protection'            => $this->automatic_protection->is_enabled(),
				'automatic_protection_opted_out'  => $this->automatic_protection->is_opted_out(),
				'automatic_protection_enabled_at' => $this->get_enabled_at_rfc3339(),
				'test_mode_exemption'             => $this->test_mode_exemption->is_enabled(),
				'performance'                     => $performance,
			)
		);
	}

	/**
	 * Update allowlisted settings.
	 *
	 * Each setting is optional, but the request must include at least one. A
	 * setting that the request leaves out keeps its stored value. The settings are
	 * stored one at a time, so a failure can follow a stored change: the error
	 * then carries the stored values in its `settings` data, for the client to show.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function update_settings( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$has_automatic_protection = $request->has_param( 'automatic_protection' );
		$has_test_mode_exemption  = $request->has_param( 'test_mode_exemption' );

		if ( ! $has_automatic_protection && ! $has_test_mode_exemption ) {
			return new \WP_Error( 'rest_missing_callback_param', __( 'Include at least one setting to update.', 'woocommerce-fraud-protection' ), array( 'status' => 400 ) );
		}

		if ( $has_automatic_protection ) {
			$enabled = true === $request->get_param( 'automatic_protection' );

			if ( ! $this->updater->set_enabled( $enabled, SettingsChangeChannel::Settings ) ) {
				return $this->setting_not_saved_error( __( 'The automatic blocking setting could not be saved.', 'woocommerce-fraud-protection' ) );
			}
		}

		if ( $has_test_mode_exemption ) {
			$exempt = true === $request->get_param( 'test_mode_exemption' );

			if ( ! $this->test_mode_exemption_updater->set_enabled( $exempt, SettingsChangeChannel::Settings ) ) {
				return $this->setting_not_saved_error( __( 'The test mode setting could not be saved.', 'woocommerce-fraud-protection' ) );
			}
		}

		return rest_ensure_response( $this->get_setting_values() );
	}

	/**
	 * Build the error for a setting that could not be stored, with the stored values.
	 *
	 * @param string $message The error message.
	 * @return \WP_Error
	 */
	private function setting_not_saved_error( string $message ): \WP_Error {
		return new \WP_Error(
			'woocommerce_fraud_protection_setting_not_saved',
			$message,
			array(
				'status'   => 500,
				'settings' => $this->get_setting_values(),
			)
		);
	}

	/**
	 * Get the response schema.
	 *
	 * @return array<string, mixed>
	 */
	private function get_item_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'woocommerce_fraud_protection_settings',
			'type'       => 'object',
			'properties' => array(
				'automatic_protection'            => array(
					'description' => __( 'Whether automatic blocking is enabled.', 'woocommerce-fraud-protection' ),
					'type'        => 'boolean',
					'context'     => array( 'view', 'edit' ),
				),
				'automatic_protection_opted_out'  => array(
					'description' => __( 'Whether automatic blocking enrollment was declined.', 'woocommerce-fraud-protection' ),
					'type'        => 'boolean',
					'context'     => array( 'view' ),
					'readonly'    => true,
				),
				'automatic_protection_enabled_at' => array(
					'description' => __( 'The date automatic blocking was last turned on, or null when off.', 'woocommerce-fraud-protection' ),
					'type'        => array( 'string', 'null' ),
					'format'      => 'date-time',
					'context'     => array( 'view' ),
					'readonly'    => true,
				),
				'test_mode_exemption'             => array(
					'description' => __( 'Whether automatic blocking skips payments made while the payment method is in test mode.', 'woocommerce-fraud-protection' ),
					'type'        => 'boolean',
					'context'     => array( 'view', 'edit' ),
				),
				'performance'                     => array(
					'description' => __( 'Payment activity summary for the previous 30 days.', 'woocommerce-fraud-protection' ),
					'type'        => 'object',
					'context'     => array( 'view' ),
					'readonly'    => true,
					'properties'  => array(
						'flagged_by_fraud_prevention' => array( 'type' => 'integer' ),
						'blocked_automatically'       => array( 'type' => 'integer' ),
						'allowed_by_rules'            => array( 'type' => 'integer' ),
						'blocked_by_rules'            => array( 'type' => 'integer' ),
					),
				),
			),
		);
	}

	/**
	 * Get the stored setting values.
	 *
	 * @return array{automatic_protection: bool, automatic_protection_opted_out: bool, automatic_protection_enabled_at: ?string, test_mode_exemption: bool}
	 */
	private function get_setting_values(): array {
		return array(
			'automatic_protection'            => $this->automatic_protection->is_enabled(),
			'automatic_protection_opted_out'  => $this->automatic_protection->is_opted_out(),
			'automatic_protection_enabled_at' => $this->get_enabled_at_rfc3339(),
			'test_mode_exemption'             => $this->test_mode_exemption->is_enabled(),
		);
	}

	/**
	 * Get the enable date as an RFC3339 UTC datetime for the client.
	 *
	 * The setting stores the date as 'Y-m-d H:i:s'; the list formats it in the
	 * site timezone, matching how session and rule dates are returned.
	 *
	 * @return string|null The RFC3339 datetime, or null when protection is off.
	 */
	private function get_enabled_at_rfc3339(): ?string {
		$enabled_at = $this->automatic_protection->get_enabled_at();

		return null === $enabled_at ? null : mysql_to_rfc3339( $enabled_at );
	}
}
