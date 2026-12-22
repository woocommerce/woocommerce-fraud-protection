<?php
/**
 * ConnectionCommands class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\CLI;

use Automattic\Jetpack\Connection\External_Storage;
use Automattic\Jetpack\Connection\Manager as Jetpack_Connection_Manager;
use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Proxies\LegacyProxy;

defined( 'ABSPATH' ) || exit;

/**
 * WP-CLI commands that set up, inspect and remove the connection used to reach the fraud protection service.
 *
 * The only supported connection is a Jetpack site connection, without a user
 * connection. The command names don't mention it so that they stay valid if
 * other kinds of connection are added.
 */
class ConnectionCommands {

	/**
	 * Command namespace.
	 */
	private const COMMAND = 'wc fraud-protection connection';

	/**
	 * Terms that connecting the site accepts.
	 */
	private const TERMS_URL = 'https://wordpress.com/tos/';

	/**
	 * Connection type reported by the status command.
	 */
	private const TYPE_JETPACK = 'jetpack';

	/**
	 * The site is connected, and WordPress.com accepted its token.
	 */
	private const STATUS_CONNECTED = 'connected';

	/**
	 * The site has connection data, but WordPress.com didn't confirm that it works.
	 */
	private const STATUS_UNCONFIRMED = 'unconfirmed';

	/**
	 * The site has no usable connection data.
	 */
	private const STATUS_NOT_CONNECTED = 'not_connected';

	/**
	 * Legacy proxy instance.
	 *
	 * @var LegacyProxy
	 */
	private LegacyProxy $legacy_proxy;

	/**
	 * Command output.
	 *
	 * @var CommandOutput
	 */
	private CommandOutput $output;

	/**
	 * Initialize with dependencies.
	 *
	 * @internal
	 *
	 * @param LegacyProxy   $legacy_proxy The legacy proxy instance.
	 * @param CommandOutput $output       Command output.
	 */
	final public function init( LegacyProxy $legacy_proxy, CommandOutput $output ): void {
		$this->legacy_proxy = $legacy_proxy;
		$this->output       = $output;
	}

	/**
	 * Register the connection command leaves.
	 */
	public function register_commands(): void {
		$this->output->add_command(
			self::COMMAND . ' create',
			array( $this, 'create' ),
			__( 'Connect the site to WordPress.com, so that payment attempts can be analyzed.', 'woocommerce-fraud-protection' ),
			array(
				array(
					'type'        => 'flag',
					'name'        => 'yes',
					'description' => __( 'Accept the WordPress.com Terms of Service without asking for confirmation.', 'woocommerce-fraud-protection' ),
					'optional'    => true,
				),
			),
			sprintf(
				/* translators: %s: URL of the WordPress.com Terms of Service. */
				__( "Creates a site connection through Jetpack, without connecting any user account. The Jetpack plugin isn't needed. Does nothing when the site is already connected.\n\nConnecting accepts the WordPress.com Terms of Service (%s) on behalf of the site owner, and sends WordPress.com details of the site, such as its address and name, and the email address of the user given with --user.\n\nWordPress.com must be able to reach the site. Run the command as an administrator with the global --user argument, placed before the command name.\n\n## EXAMPLES\n\n    wp --user=admin wc fraud-protection connection create\n    wp --user=admin wc fraud-protection connection create --yes", 'woocommerce-fraud-protection' ),
				self::TERMS_URL
			)
		);
		$this->output->add_command(
			self::COMMAND . ' status',
			array( $this, 'status' ),
			__( 'Show the status of the site connection, checking it with WordPress.com.', 'woocommerce-fraud-protection' ),
			CommandOutput::format_synopsis( CommandOutput::ITEM_FORMATS ),
			__( "The status is one of:\n\n* connected: WordPress.com confirmed that the connection works.\n* unconfirmed: the site has connection data, but WordPress.com rejected it or couldn't be reached.\n* not_connected: the site isn't connected.\n\n## EXAMPLES\n\n    wp wc fraud-protection connection status\n    wp wc fraud-protection connection status --field=status", 'woocommerce-fraud-protection' )
		);
		$this->output->add_command(
			self::COMMAND . ' delete',
			array( $this, 'delete' ),
			__( 'Disconnect the site from WordPress.com. This affects every plugin and user of the connection.', 'woocommerce-fraud-protection' ),
			array(
				array(
					'type'        => 'flag',
					'name'        => 'yes',
					'description' => __( 'Disconnect the site without asking for confirmation.', 'woocommerce-fraud-protection' ),
					'optional'    => true,
				),
			),
			__( "The connection is shared by all the plugins that use Jetpack or WordPress.com services, such as Jetpack and WooPayments. Disconnecting the site stops those services and disconnects every user account. Creating the connection again doesn't reconnect the user accounts.\n\nTo replace a connection that doesn't work, run this command and then \"wp wc fraud-protection connection create\". The connection data is removed from the site even if WordPress.com can't be told about it.\n\nThe command stops without changing anything when the hosting environment or the JETPACK_BLOG_TOKEN constant supplies the connection data, because it can't remove that data.\n\nDon't run it on a copy of another site, such as a staging site, that still has the connection data of the original: it can disconnect the original site.\n\nRun the command as an administrator with the global --user argument, placed before the command name.\n\n## EXAMPLES\n\n    wp --user=admin wc fraud-protection connection delete", 'woocommerce-fraud-protection' )
		);
	}

	/**
	 * Connect the site, unless it's already connected.
	 *
	 * @internal
	 *
	 * @param string[]            $args       Positional command arguments.
	 * @param array<string, bool> $assoc_args Associative command arguments.
	 */
	public function create( array $args, array $assoc_args ): void {
		unset( $args );

		$manager = $this->get_manager();
		if ( is_null( $manager ) ) {
			return;
		}

		if ( $manager->is_connected() ) {
			$check = $manager->get_tokens()->validate_blog_token();
			if ( true !== $check ) {
				$this->output->error( __( 'The site already has connection data.', 'woocommerce-fraud-protection' ) . ' ' . self::describe_failed_check( $check ) );
				return;
			}

			$this->output->success(
				sprintf(
					/* translators: %d: WordPress.com site ID. */
					__( 'The site is already connected. Site ID: %d.', 'woocommerce-fraud-protection' ),
					self::get_site_id()
				)
			);
			return;
		}

		// WordPress.com sends the current user ID back during the handshake, and the handshake fails without one.
		if ( ! $this->require_administrator() ) {
			return;
		}

		$this->output->confirm(
			sprintf(
				/* translators: %s: URL of the WordPress.com Terms of Service. */
				__( 'Connecting the site accepts the WordPress.com Terms of Service (%s) on behalf of the site owner. Continue?', 'woocommerce-fraud-protection' ),
				self::TERMS_URL
			),
			$assoc_args
		);

		// The second argument is ignored before Jetpack Connection 9.11. It skips the wait after an earlier failure.
		$result = $manager->try_registration( true, true );

		if ( is_wp_error( $result ) ) {
			$this->output->error(
				sprintf(
					/* translators: 1: Error message, 2: Error code. */
					__( 'The site could not be connected. %1$s (%2$s)', 'woocommerce-fraud-protection' ),
					$result->get_error_message(),
					$result->get_error_code()
				)
			);
			return;
		}

		$site_id = self::get_site_id();
		if ( true !== $result || 0 === $site_id ) {
			$this->output->error( __( 'The site could not be connected.', 'woocommerce-fraud-protection' ) );
			return;
		}

		// Connection data supplied by the hosting environment takes priority over the data that was just stored.
		$check = $manager->get_tokens()->validate_blog_token();
		if ( true !== $check ) {
			$this->output->error( __( 'The site was registered with WordPress.com, but the connection may not work.', 'woocommerce-fraud-protection' ) . ' ' . self::describe_failed_check( $check ) );
			return;
		}

		$this->output->success(
			sprintf(
				/* translators: %d: WordPress.com site ID. */
				__( 'The site is now connected. Site ID: %d.', 'woocommerce-fraud-protection' ),
				$site_id
			)
		);
	}

	/**
	 * Disconnect the site, for every plugin and user of the connection.
	 *
	 * @internal
	 *
	 * @param string[]            $args       Positional command arguments.
	 * @param array<string, bool> $assoc_args Associative command arguments.
	 */
	public function delete( array $args, array $assoc_args ): void {
		unset( $args );

		$manager = $this->get_manager();
		if ( is_null( $manager ) ) {
			return;
		}

		// Jetpack keeps the site ID when it disconnects a site, so there can be an ID without a connection.
		$is_connected = $manager->is_connected();
		$site_id      = self::get_site_id();
		if ( ! $is_connected && 0 === $site_id ) {
			$this->output->success( __( 'The site is not connected, so there is nothing to disconnect.', 'woocommerce-fraud-protection' ) );
			return;
		}

		if ( ! $this->require_administrator() ) {
			return;
		}

		// Disconnecting would revoke the token at WordPress.com, and leave the site using it.
		$external_source = self::describe_external_source();
		if ( ! is_null( $external_source ) ) {
			$this->output->error( __( 'Nothing was changed.', 'woocommerce-fraud-protection' ) . ' ' . $external_source );
			return;
		}

		if ( $is_connected ) {
			$this->warn_about_disconnecting( $manager );
			$this->output->confirm( __( 'Disconnect the site for all plugins and users?', 'woocommerce-fraud-protection' ), $assoc_args );

			$manager->disconnect_site();

			// Filters can keep the tokens or supply others.
			if ( $manager->is_connected() ) {
				$this->output->error( __( 'The site still has connection data. Another plugin or the hosting environment may be protecting it.', 'woocommerce-fraud-protection' ) );
				return;
			}
		} else {
			$this->output->confirm(
				sprintf(
					/* translators: %d: WordPress.com site ID. */
					__( 'The site is not connected, but it still has the site ID of an earlier connection (%d). Remove it?', 'woocommerce-fraud-protection' ),
					$site_id
				),
				$assoc_args
			);
		}

		// Without the site ID, the plugin stops loading its scripts and calling the service.
		\Jetpack_Options::delete_option( 'id' );
		if ( 0 !== self::get_site_id() ) {
			$this->output->error( __( 'The site is disconnected, but its site ID could not be removed. Run this command again to retry.', 'woocommerce-fraud-protection' ) );
			return;
		}

		$this->output->success( __( 'The connection was removed from this site. Run "wp --user=<admin> wc fraud-protection connection create" to connect it again.', 'woocommerce-fraud-protection' ) );
	}

	/**
	 * Show the connection status.
	 *
	 * @internal
	 *
	 * @param string[]              $args       Positional command arguments.
	 * @param array<string, string> $assoc_args Associative command arguments.
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );

		$manager = $this->get_manager();
		if ( is_null( $manager ) ) {
			return;
		}

		$status = self::STATUS_NOT_CONNECTED;
		$notice = __( 'The site is not connected, so payment attempts are not analyzed. Run "wp --user=<admin> wc fraud-protection connection create" to connect it.', 'woocommerce-fraud-protection' );
		if ( $manager->is_connected() ) {
			$check  = $manager->get_tokens()->validate_blog_token();
			$status = true === $check ? self::STATUS_CONNECTED : self::STATUS_UNCONFIRMED;
			$notice = self::describe_failed_check( $check );
		}

		$site_id = self::get_site_id();
		$this->output->display_item(
			$assoc_args,
			array(
				'status'  => $status,
				'type'    => self::TYPE_JETPACK,
				'site_id' => 0 === $site_id ? '' : $site_id,
			)
		);

		if ( self::STATUS_CONNECTED !== $status ) {
			$this->output->warning( $notice );
		}
	}

	/**
	 * Describe a connection check that didn't succeed, and what to do about it.
	 *
	 * @param mixed $check Result of the blog token check.
	 * @return string
	 */
	private static function describe_failed_check( $check ): string {
		$problem = is_wp_error( $check )
			? sprintf(
				/* translators: %s: Error message. */
				__( 'The connection could not be checked with WordPress.com. %s', 'woocommerce-fraud-protection' ),
				$check->get_error_message()
			)
			// Before Jetpack Connection 9.8, false also means that the request failed.
			: __( 'WordPress.com did not confirm that the connection works.', 'woocommerce-fraud-protection' );

		return $problem . ' ' . __( 'Try "wp wc fraud-protection connection status" again later.', 'woocommerce-fraud-protection' ) . ' ' . (
			self::describe_external_source()
			?? __( 'If the problem continues, "connection delete" followed by "connection create" replaces the connection, but it also affects other plugins and users.', 'woocommerce-fraud-protection' )
		);
	}

	/**
	 * Describe where the connection data comes from when it isn't the database, so that it can't be deleted.
	 *
	 * @return ?string The description, or null when the data comes from the database.
	 */
	private static function describe_external_source(): ?string {
		// Available since Jetpack Connection 6.18.
		if ( class_exists( External_Storage::class )
			&& ! Constants::get_constant( 'JETPACK_EXTERNAL_STORAGE_DISABLED' )
			&& ( ! is_null( External_Storage::get_value( 'id' ) ) || ! is_null( External_Storage::get_value( 'blog_token' ) ) ) ) {
			return __( 'The hosting environment supplies the connection data, so these commands can\'t remove or replace it. Contact the host.', 'woocommerce-fraud-protection' );
		}

		if ( Constants::get_constant( 'JETPACK_BLOG_TOKEN' ) ) {
			return __( 'The JETPACK_BLOG_TOKEN constant sets the connection token, so these commands can\'t remove or replace it.', 'woocommerce-fraud-protection' );
		}

		return null;
	}

	/**
	 * Warn about what stops working when the site is disconnected.
	 *
	 * @param Jetpack_Connection_Manager $manager The connection manager.
	 */
	private function warn_about_disconnecting( Jetpack_Connection_Manager $manager ): void {
		$this->output->warning( __( 'THIS AFFECTS THE WHOLE SITE, NOT ONLY FRAUD PROTECTION. Every plugin that uses the WordPress.com connection, such as Jetpack or WooPayments, will stop working properly, and all connected user accounts will be disconnected. Connecting the site again does not reconnect the user accounts.', 'woocommerce-fraud-protection' ) );

		$plugins = $manager->get_connected_plugins();
		if ( is_array( $plugins ) && array() !== $plugins ) {
			$names = array_map( fn( $slug, $plugin ): string => (string) ( $plugin['name'] ?? $slug ), array_keys( $plugins ), $plugins );
			$this->output->warning(
				sprintf(
					/* translators: %s: Comma-separated plugin names. */
					__( 'Plugins that use the connection: %s.', 'woocommerce-fraud-protection' ),
					implode( ', ', $names )
				)
			);
		}

		$users = $manager->get_connected_users();
		if ( array() !== $users ) {
			$this->output->warning(
				sprintf(
					/* translators: %s: Comma-separated user logins. */
					__( 'Users that will be disconnected: %s.', 'woocommerce-fraud-protection' ),
					implode( ', ', array_column( $users, 'user_login' ) )
				)
			);
		}

		$this->output->warning( __( 'If this site is a copy of another one, such as a staging site, this can disconnect the original site too.', 'woocommerce-fraud-protection' ) );
	}

	/**
	 * Stop with an error when the current user is not an administrator.
	 *
	 * @return bool True when the current user is an administrator.
	 */
	private function require_administrator(): bool {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$this->output->error( __( 'Run this command as an administrator, with --user=<id|login|email> before the command name: wp --user=<admin> wc fraud-protection connection ...', 'woocommerce-fraud-protection' ) );
		return false;
	}

	/**
	 * Get the Jetpack connection manager.
	 *
	 * @return ?Jetpack_Connection_Manager The manager, or null after reporting that it's unavailable.
	 */
	private function get_manager(): ?Jetpack_Connection_Manager {
		if ( ! class_exists( Jetpack_Connection_Manager::class ) ) {
			$this->output->error( __( 'WooCommerce connection support is not available. Check that WooCommerce is active.', 'woocommerce-fraud-protection' ) );
			return null;
		}

		/**
		 * Jetpack connection manager.
		 *
		 * @var Jetpack_Connection_Manager $manager
		 */
		$manager = $this->legacy_proxy->get_instance_of( Jetpack_Connection_Manager::class, 'woocommerce' );

		return $manager;
	}

	/**
	 * Get the WordPress.com site ID.
	 *
	 * @return int The site ID, or 0 when there is none.
	 */
	private static function get_site_id(): int {
		$site_id = \Jetpack_Options::get_option( 'id' );

		return is_numeric( $site_id ) && $site_id > 0 ? (int) $site_id : 0;
	}
}
