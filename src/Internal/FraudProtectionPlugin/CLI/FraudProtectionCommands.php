<?php
/**
 * FraudProtectionCommands class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\CLI;

use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\ExtensionNativeSupport;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Compat\GatewayNativeSupport;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Database\SchemaManager;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\PluginInitializer;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionEventPruner;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\AutomaticProtectionSetting;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\AutomaticProtectionSettingUpdater;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\MerchantFacingFeaturesGate;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\SettingsChangeChannel;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\TestModeExemptionSetting;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Settings\TestModeExemptionSettingUpdater;
use Automattic\WooCommerce\Proxies\LegacyProxy;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Fraud Protection diagnostic and maintenance commands.
 */
class FraudProtectionCommands {

	/**
	 * Fields of each row listed by `wc fraud-protection native-integrations list`.
	 */
	private const NATIVE_INTEGRATION_FIELDS = array( 'type', 'id', 'integration' );

	/**
	 * Schema manager instance.
	 *
	 * @var SchemaManager
	 */
	private SchemaManager $schema_manager;

	/**
	 * Session pruner instance.
	 *
	 * @var SessionEventPruner
	 */
	private SessionEventPruner $session_event_pruner;

	/**
	 * Legacy proxy instance.
	 *
	 * @var LegacyProxy
	 */
	private LegacyProxy $legacy_proxy;

	/**
	 * Merchant-facing features gate.
	 *
	 * @var MerchantFacingFeaturesGate
	 */
	private MerchantFacingFeaturesGate $merchant_facing_features_gate;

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
	private AutomaticProtectionSettingUpdater $automatic_protection_updater;

	/**
	 * Custom rules commands.
	 *
	 * @var CustomRulesCommands
	 */
	private CustomRulesCommands $custom_rules_commands;

	/**
	 * Payment attempts commands.
	 *
	 * @var PaymentAttemptsCommands
	 */
	private PaymentAttemptsCommands $payment_attempts_commands;

	/**
	 * Native gateway support lookup.
	 *
	 * @var GatewayNativeSupport
	 */
	private GatewayNativeSupport $native_support;

	/**
	 * Native extension support lookup.
	 *
	 * @var ExtensionNativeSupport
	 */
	private ExtensionNativeSupport $extension_native_support;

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
	 * @param SchemaManager                     $schema_manager               The schema manager instance.
	 * @param SessionEventPruner                $session_event_pruner         The session pruner instance.
	 * @param LegacyProxy                       $legacy_proxy                 The legacy proxy instance.
	 * @param MerchantFacingFeaturesGate        $merchant_facing_features_gate Merchant-facing features gate.
	 * @param AutomaticProtectionSetting        $automatic_protection         Automatic-protection setting.
	 * @param AutomaticProtectionSettingUpdater $automatic_protection_updater Automatic-protection setting updater.
	 * @param CustomRulesCommands               $custom_rules_commands        Custom rules commands.
	 * @param PaymentAttemptsCommands           $payment_attempts_commands    Payment attempts commands.
	 * @param GatewayNativeSupport              $native_support               Native gateway support lookup.
	 * @param ExtensionNativeSupport            $extension_native_support     Native extension support lookup.
	 * @param TestModeExemptionSetting          $test_mode_exemption          Test mode exemption setting.
	 * @param TestModeExemptionSettingUpdater   $test_mode_exemption_updater  Test mode exemption setting updater.
	 */
	final public function init(
		SchemaManager $schema_manager,
		SessionEventPruner $session_event_pruner,
		LegacyProxy $legacy_proxy,
		MerchantFacingFeaturesGate $merchant_facing_features_gate,
		AutomaticProtectionSetting $automatic_protection,
		AutomaticProtectionSettingUpdater $automatic_protection_updater,
		CustomRulesCommands $custom_rules_commands,
		PaymentAttemptsCommands $payment_attempts_commands,
		GatewayNativeSupport $native_support,
		ExtensionNativeSupport $extension_native_support,
		TestModeExemptionSetting $test_mode_exemption,
		TestModeExemptionSettingUpdater $test_mode_exemption_updater
	): void {
		$this->schema_manager                = $schema_manager;
		$this->session_event_pruner          = $session_event_pruner;
		$this->legacy_proxy                  = $legacy_proxy;
		$this->merchant_facing_features_gate = $merchant_facing_features_gate;
		$this->automatic_protection          = $automatic_protection;
		$this->automatic_protection_updater  = $automatic_protection_updater;
		$this->custom_rules_commands         = $custom_rules_commands;
		$this->payment_attempts_commands     = $payment_attempts_commands;
		$this->native_support                = $native_support;
		$this->extension_native_support      = $extension_native_support;
		$this->test_mode_exemption           = $test_mode_exemption;
		$this->test_mode_exemption_updater   = $test_mode_exemption_updater;
	}

	/**
	 * Register commands after WordPress finishes loading.
	 */
	public function register(): void {
		$this->legacy_proxy->call_static( WP_CLI::class, 'add_hook', 'after_wp_load', array( $this, 'register_commands' ) );
	}

	/**
	 * Register the supported command leaves.
	 *
	 * The payment attempts and custom rules data commands follow the
	 * merchant-facing features gate, like the matching settings pages. Pruning
	 * stays available because attempts are recorded either way.
	 *
	 * @internal
	 */
	public function register_commands(): void {
		$this->legacy_proxy->call_static(
			WP_CLI::class,
			'add_command',
			'wc fraud-protection merchant-facing-features set',
			array( $this, 'merchant_facing_features_set' ),
			array( 'shortdesc' => __( 'Set the merchant-facing Fraud Protection features for this site.', 'woocommerce-fraud-protection' ) )
		);
		$this->legacy_proxy->call_static(
			WP_CLI::class,
			'add_command',
			'wc fraud-protection automatic-protection set',
			array( $this, 'automatic_protection_set' ),
			array( 'shortdesc' => __( 'Set automatic blocking for this site.', 'woocommerce-fraud-protection' ) )
		);
		$this->legacy_proxy->call_static(
			WP_CLI::class,
			'add_command',
			'wc fraud-protection test-mode-exemption set',
			array( $this, 'test_mode_exemption_set' ),
			array( 'shortdesc' => __( 'Set whether automatic blocking skips payments made in test mode for this site.', 'woocommerce-fraud-protection' ) )
		);
		$this->legacy_proxy->call_static(
			WP_CLI::class,
			'add_command',
			'wc fraud-protection status',
			array( $this, 'status' ),
			array( 'shortdesc' => __( 'Show Fraud Protection status.', 'woocommerce-fraud-protection' ) )
		);
		$this->legacy_proxy->call_static(
			WP_CLI::class,
			'add_command',
			'wc fraud-protection native-integrations list',
			array( $this, 'native_integrations_list' ),
			array(
				'shortdesc' => __( 'List the native Fraud Protection integrations that payment gateways and other extensions declare.', 'woocommerce-fraud-protection' ),
				'synopsis'  => array(
					array(
						'type'        => 'assoc',
						'name'        => 'id',
						'description' => __( 'Gateway ID or plugin slug. Lists only the integrations it declares, one per line, and ignores --fields and --format.', 'woocommerce-fraud-protection' ),
						'optional'    => true,
					),
					array(
						'type'        => 'assoc',
						'name'        => 'fields',
						'description' => __( 'Limit the output to specific fields: type, id, integration.', 'woocommerce-fraud-protection' ),
						'optional'    => true,
					),
					array(
						'type'        => 'assoc',
						'name'        => 'format',
						'description' => __( 'Render the output in a particular format.', 'woocommerce-fraud-protection' ),
						'optional'    => true,
						'default'     => 'table',
						'options'     => array( 'table', 'csv', 'json', 'yaml', 'count' ),
					),
				),
			)
		);
		$this->legacy_proxy->call_static(
			WP_CLI::class,
			'add_command',
			'wc fraud-protection database install',
			array( $this, 'database_install' ),
			array( 'shortdesc' => __( 'Install or repair the Fraud Protection database schema.', 'woocommerce-fraud-protection' ) )
		);
		$this->legacy_proxy->call_static(
			WP_CLI::class,
			'add_command',
			PaymentAttemptsCommands::COMMAND . ' prune',
			array( $this, 'payment_attempts_prune' ),
			array( 'shortdesc' => __( 'Prune expired payment attempts.', 'woocommerce-fraud-protection' ) )
		);
		$this->legacy_proxy->call_static(
			WP_CLI::class,
			'add_command',
			'wc fraud-protection sessions prune',
			array( $this, 'sessions_prune' ),
			array( 'shortdesc' => __( 'Deprecated. Use "wp wc fraud-protection payment-attempts prune".', 'woocommerce-fraud-protection' ) )
		);

		if ( $this->merchant_facing_features_gate->is_enabled() ) {
			$this->payment_attempts_commands->register_commands();
			$this->custom_rules_commands->register_commands();
		}
	}

	/**
	 * Set the merchant-facing features override.
	 *
	 * @internal
	 *
	 * @param string[] $args Positional command arguments.
	 */
	public function merchant_facing_features_set( array $args ): void {
		$value = $this->validate_state_argument( $args );

		$success = 'default' === $value ? $this->merchant_facing_features_gate->reset() : $this->merchant_facing_features_gate->set_enabled( 'enabled' === $value );
		if ( ! $success ) {
			$this->legacy_proxy->call_static( WP_CLI::class, 'error', __( 'The merchant-facing features setting could not be saved.', 'woocommerce-fraud-protection' ) );
			return;
		}

		$this->legacy_proxy->call_static( WP_CLI::class, 'success', __( 'The merchant-facing features setting was updated.', 'woocommerce-fraud-protection' ) );
	}

	/**
	 * Set the automatic-protection state.
	 *
	 * @internal
	 *
	 * @param string[] $args Positional command arguments.
	 */
	public function automatic_protection_set( array $args ): void {
		$value = $this->validate_state_argument( $args );

		$success = 'default' === $value
			? $this->automatic_protection_updater->reset( SettingsChangeChannel::Cli )
			: $this->automatic_protection_updater->set_enabled( 'enabled' === $value, SettingsChangeChannel::Cli );
		if ( ! $success ) {
			$this->legacy_proxy->call_static( WP_CLI::class, 'error', __( 'The automatic blocking setting could not be saved.', 'woocommerce-fraud-protection' ) );
			return;
		}

		$this->legacy_proxy->call_static( WP_CLI::class, 'success', __( 'The automatic blocking setting was updated.', 'woocommerce-fraud-protection' ) );
	}

	/**
	 * Set whether automatic blocking skips payments made in test mode.
	 *
	 * @internal
	 *
	 * @param string[] $args Positional command arguments.
	 */
	public function test_mode_exemption_set( array $args ): void {
		$value = $this->validate_state_argument( $args );

		$success = 'default' === $value
			? $this->test_mode_exemption_updater->reset( SettingsChangeChannel::Cli )
			: $this->test_mode_exemption_updater->set_enabled( 'enabled' === $value, SettingsChangeChannel::Cli );
		if ( ! $success ) {
			$this->legacy_proxy->call_static( WP_CLI::class, 'error', __( 'The test mode setting could not be saved.', 'woocommerce-fraud-protection' ) );
			return;
		}

		$this->legacy_proxy->call_static( WP_CLI::class, 'success', __( 'The test mode setting was updated.', 'woocommerce-fraud-protection' ) );
	}

	/**
	 * Show local Fraud Protection status.
	 *
	 * @internal
	 */
	public function status(): void {
		$wpdb = $this->legacy_proxy->get_global( 'wpdb' );

		$schema_status = $this->schema_manager->get_schema_status();
		$install_state = $schema_status['install_state'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$database_defaults = $wpdb->get_row( 'SELECT @@character_set_database AS charset, @@collation_database AS collation', ARRAY_A );
		$database_defaults = is_array( $database_defaults ) ? $database_defaults : array();

		$this->write_line( __( 'Plugin version', 'woocommerce-fraud-protection' ), defined( 'WC_FRAUD_PROTECTION_VERSION' ) ? (string) WC_FRAUD_PROTECTION_VERSION : __( 'Unknown', 'woocommerce-fraud-protection' ) );
		$this->write_line( __( 'Installation type', 'woocommerce-fraud-protection' ), PluginInitializer::is_mu_plugin() ? __( 'Must-use plugin', 'woocommerce-fraud-protection' ) : __( 'Regular plugin', 'woocommerce-fraud-protection' ) );
		$this->write_line( __( 'Merchant-facing features status', 'woocommerce-fraud-protection' ), $this->merchant_facing_features_gate->get_status()->value );
		$this->write_line( __( 'Automatic blocking status', 'woocommerce-fraud-protection' ), $this->automatic_protection->get_status()->value );
		$this->write_line( __( 'Automatic blocking source', 'woocommerce-fraud-protection' ), $this->automatic_protection->get_source()->value );
		$opted_out_at = $this->automatic_protection->get_opted_out_at();
		$this->write_line( __( 'Automatic blocking opted out at', 'woocommerce-fraud-protection' ), null === $opted_out_at ? __( 'Not opted out', 'woocommerce-fraud-protection' ) : $opted_out_at . ' UTC' );
		$this->write_line( __( 'Test mode exemption status', 'woocommerce-fraud-protection' ), $this->test_mode_exemption->get_status()->value );
		$this->write_line( __( 'Jetpack blog ID', 'woocommerce-fraud-protection' ), self::value_or_unavailable( $this->get_jetpack_blog_id() ) );
		$this->write_line( __( 'Required schema version', 'woocommerce-fraud-protection' ), (string) $schema_status['required_version'] );
		$this->write_line( __( 'Installed schema version', 'woocommerce-fraud-protection' ), (string) $schema_status['installed_version'] );
		if ( '' !== $install_state['last_error'] ) {
			$this->write_line( __( 'Schema installation attempts', 'woocommerce-fraud-protection' ), (string) $install_state['attempts'] );
			$this->write_line( __( 'Last schema installation attempt', 'woocommerce-fraud-protection' ), $this->format_timestamp( $install_state['last_attempt'], __( 'Unknown', 'woocommerce-fraud-protection' ) ) );
			$this->write_line( __( 'Last schema installation error', 'woocommerce-fraud-protection' ), $install_state['last_error'] );
		}

		$table_names   = array_column( $schema_status['tables'], 'name' );
		$missing_names = array_column( array_filter( $schema_status['tables'], fn( array $table ): bool => ! $table['exists'] ), 'name' );
		$this->write_line( __( 'Tables', 'woocommerce-fraud-protection' ), implode( ', ', $table_names ) );
		if ( array() !== $missing_names ) {
			$this->write_line( __( 'Missing tables', 'woocommerce-fraud-protection' ), implode( ', ', $missing_names ) );
		}

		$this->write_line( __( 'WordPress database charset', 'woocommerce-fraud-protection' ), self::value_or_unavailable( $wpdb->charset ?? null ) );
		$this->write_line( __( 'WordPress database collation', 'woocommerce-fraud-protection' ), self::value_or_unavailable( $wpdb->collate ?? null ) );
		$this->write_line( __( 'Database default charset', 'woocommerce-fraud-protection' ), self::value_or_unavailable( $database_defaults['charset'] ?? null ) );
		$this->write_line( __( 'Database default collation', 'woocommerce-fraud-protection' ), self::value_or_unavailable( $database_defaults['collation'] ?? null ) );
		$next_pruning_action = $this->session_event_pruner->get_next_scheduled_action();
		$this->write_line( __( 'Next session pruning action', 'woocommerce-fraud-protection' ), true === $next_pruning_action ? __( 'In progress', 'woocommerce-fraud-protection' ) : $this->format_timestamp( $next_pruning_action, __( 'Not scheduled', 'woocommerce-fraud-protection' ) ) );
	}

	/**
	 * List the native integrations, one row per declared integration: gateways by ID, then extensions by plugin slug.
	 *
	 * With the `id` option, list only the integrations declared under that gateway ID or plugin slug, one per line.
	 *
	 * @internal
	 *
	 * @param string[]              $args       Positional command arguments.
	 * @param array<string, string> $assoc_args Associative command arguments.
	 */
	public function native_integrations_list( array $args, array $assoc_args ): void {
		unset( $args );

		$declarations_by_type = array(
			'gateway'   => $this->native_support->get_declarations(),
			'extension' => $this->extension_native_support->get_declarations(),
		);

		$rows = array();
		foreach ( $declarations_by_type as $type => $declarations ) {
			foreach ( $declarations as $id => $integrations ) {
				foreach ( $integrations as $integration ) {
					$rows[] = array(
						'type'        => $type,
						'id'          => (string) $id,
						'integration' => $integration,
					);
				}
			}
		}

		if ( isset( $assoc_args['id'] ) ) {
			$id            = $assoc_args['id'];
			$matching_rows = array_filter( $rows, fn( array $row ): bool => $row['id'] === $id );
			foreach ( array_unique( array_column( $matching_rows, 'integration' ) ) as $integration ) {
				$this->legacy_proxy->call_static( WP_CLI::class, 'line', $integration );
			}
			return;
		}

		$this->legacy_proxy->call_function( 'WP_CLI\Utils\format_items', $assoc_args['format'] ?? 'table', $rows, $assoc_args['fields'] ?? self::NATIVE_INTEGRATION_FIELDS );
	}

	/**
	 * Install or repair the Fraud Protection schema.
	 *
	 * @internal
	 */
	public function database_install(): void {
		$status = $this->schema_manager->get_schema_status();

		if ( $status['installed_version'] > $status['required_version'] ) {
			$this->legacy_proxy->call_static(
				WP_CLI::class,
				'error',
				sprintf(
					/* translators: 1: Installed schema version, 2: Required schema version. */
					__( 'Fraud Protection database schema version %1$d is newer than this plugin requires (%2$d). Use the matching or a newer plugin version to repair it.', 'woocommerce-fraud-protection' ),
					$status['installed_version'],
					$status['required_version']
				)
			);
			return;
		}

		if ( $status['complete'] ) {
			$this->legacy_proxy->call_static( WP_CLI::class, 'success', __( 'Fraud Protection database schema is already current.', 'woocommerce-fraud-protection' ) );
			return;
		}

		$this->schema_manager->maybe_install_schema( true );
		$status = $this->schema_manager->get_schema_status();

		if ( $status['complete'] ) {
			$this->legacy_proxy->call_static( WP_CLI::class, 'success', __( 'Fraud Protection database schema installed successfully.', 'woocommerce-fraud-protection' ) );
			return;
		}

		$error = $status['install_state']['last_error'];
		$this->legacy_proxy->call_static(
			WP_CLI::class,
			'error',
			'' !== $error
				? sprintf(
					/* translators: %s: Last schema installation error. */
					__( 'Fraud Protection database schema installation failed. %s', 'woocommerce-fraud-protection' ),
					$error
				)
				: __( 'Fraud Protection database schema installation did not complete.', 'woocommerce-fraud-protection' )
		);
	}

	/**
	 * Prune expired payment attempts through the deprecated command name.
	 *
	 * @internal
	 */
	public function sessions_prune(): void {
		$this->legacy_proxy->call_static( WP_CLI::class, 'warning', __( '"wp wc fraud-protection sessions prune" is deprecated. Use "wp wc fraud-protection payment-attempts prune".', 'woocommerce-fraud-protection' ) );

		$this->payment_attempts_prune();
	}

	/**
	 * Prune expired payment attempts.
	 *
	 * @internal
	 */
	public function payment_attempts_prune(): void {
		$status = $this->schema_manager->get_schema_status();

		if ( ! $status['complete'] ) {
			$this->legacy_proxy->call_static( WP_CLI::class, 'error', __( 'Payment attempts cannot be pruned because the database schema is incomplete.', 'woocommerce-fraud-protection' ) );
			return;
		}

		try {
			$deleted = $this->session_event_pruner->prune_sessions();
		} catch ( \RuntimeException $e ) {
			$this->legacy_proxy->call_static( WP_CLI::class, 'error', $e );
			return;
		}

		$this->legacy_proxy->call_static(
			WP_CLI::class,
			'success',
			sprintf(
				/* translators: %d: Number of deleted payment attempts. */
				_n( 'Pruned %d expired payment attempt.', 'Pruned %d expired payment attempts.', $deleted, 'woocommerce-fraud-protection' ),
				$deleted
			)
		);
	}

	/**
	 * Get the Jetpack blog ID.
	 *
	 * @return int|false
	 */
	private function get_jetpack_blog_id(): int|false {
		if ( ! class_exists( 'Jetpack_Options' ) ) {
			return false;
		}

		$blog_id = \Jetpack_Options::get_option( 'id' );

		return is_numeric( $blog_id ) && (int) $blog_id > 0 ? (int) $blog_id : false;
	}

	/**
	 * Format a status timestamp in UTC.
	 *
	 * @param int|false $timestamp The Unix timestamp.
	 * @param string    $fallback  Text used when no timestamp is available.
	 * @return string
	 */
	private static function format_timestamp( int|false $timestamp, string $fallback ): string {
		return false !== $timestamp && $timestamp > 0 ? gmdate( 'Y-m-d H:i:s \U\T\C', $timestamp ) : $fallback;
	}

	/**
	 * Format a local value or an unavailable label.
	 *
	 * @param mixed $value The local value.
	 * @return string
	 */
	private static function value_or_unavailable( $value ): string {
		return is_scalar( $value ) && '' !== (string) $value ? (string) $value : __( 'Unavailable', 'woocommerce-fraud-protection' );
	}

	/**
	 * Validate a settings command argument.
	 *
	 * @param string[] $args Positional command arguments.
	 * @return string
	 */
	private function validate_state_argument( array $args ): string {
		$value = $args[0] ?? '';
		if ( 1 !== count( $args ) || ! in_array( $value, array( 'enabled', 'disabled', 'default' ), true ) ) {
			$this->legacy_proxy->call_static( WP_CLI::class, 'error', __( 'Use one of: enabled, disabled, or default.', 'woocommerce-fraud-protection' ) );
			return '';
		}

		return $value;
	}

	/**
	 * Write one labeled status line.
	 *
	 * @param string $label The status label.
	 * @param string $value The status value.
	 */
	private function write_line( string $label, string $value ): void {
		$this->legacy_proxy->call_static(
			WP_CLI::class,
			'line',
			sprintf(
				/* translators: 1: Status label, 2: Status value. */
				__( '%1$s: %2$s', 'woocommerce-fraud-protection' ),
				$label,
				$value
			)
		);
	}
}
