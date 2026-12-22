<?php
/**
 * ConnectionCommandsTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\FraudProtectionPlugin\CLI;

use Automattic\Jetpack\Connection\External_Storage;
use Automattic\Jetpack\Connection\Manager;
use Automattic\Jetpack\Connection\Storage_Provider_Interface;
use Automattic\Jetpack\Connection\Tokens;
use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\FraudProtection\Tests\FraudProtectionUnitTestCase;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\CLI\CommandOutput;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\CLI\ConnectionCommands;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Database\SchemaManager;
use Automattic\WooCommerce\Proxies\LegacyProxy;
use WP_CLI;
use WP_CLI\Formatter;

require_once __DIR__ . '/../../../../stubs/wp-cli-formatter.php';

// phpcs:disable Squiz.Classes.ClassFileName.NoMatch
/**
 * Exception used to model WP-CLI exits in the connection command tests.
 */
class ConnectionCommandExit extends \RuntimeException {}
// phpcs:enable Squiz.Classes.ClassFileName.NoMatch

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound
/**
 * Tests for the ConnectionCommands class.
 */
class ConnectionCommandsTest extends FraudProtectionUnitTestCase {

	/**
	 * The System Under Test.
	 *
	 * @var ConnectionCommands
	 */
	private $sut;

	/** @var Manager&\PHPUnit\Framework\MockObject\MockObject */
	private $manager;

	/** @var Tokens&\PHPUnit\Framework\MockObject\MockObject */
	private $tokens;

	/**
	 * Registered command arguments, by command name.
	 *
	 * @var array<string, array>
	 */
	private array $commands = array();

	/**
	 * WP-CLI output, as [type, message] pairs.
	 *
	 * @var array<int, array{string, string}>
	 */
	private array $output = array();

	/**
	 * Arguments passed to WP_CLI::confirm(), or null when it was not called.
	 *
	 * @var ?array
	 */
	private ?array $confirmed = null;

	/**
	 * Whether WP_CLI::confirm() answers no.
	 *
	 * @var bool
	 */
	private bool $decline = false;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		Formatter::$calls = array();
		$this->register_legacy_proxy_static_mocks(
			array(
				WP_CLI::class => array(
					'add_command' => function ( string $name, callable $callback, array $args = array() ): void {
						unset( $callback );
						$this->commands[ $name ] = $args;
					},
					'success'     => function ( string $message ): void {
						$this->output[] = array( 'success', $message );
					},
					'warning'     => function ( string $message ): void {
						$this->output[] = array( 'warning', $message );
					},
					'error'       => function ( string $message ): void {
						$this->output[] = array( 'error', $message );
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The test models the WP-CLI exit.
						throw new ConnectionCommandExit( $message );
					},
					'confirm'     => function ( string $question, array $assoc_args ): void {
						$this->confirmed = array( $question, $assoc_args );
						if ( $this->decline && empty( $assoc_args['yes'] ) ) {
							throw new ConnectionCommandExit( 'declined' );
						}
					},
				),
			)
		);

		$this->tokens  = $this->createMock( Tokens::class );
		$this->manager = $this->createMock( Manager::class );
		$this->manager->method( 'get_tokens' )->willReturn( $this->tokens );
		$this->register_legacy_proxy_class_mocks( array( Manager::class => $this->manager ) );

		$legacy_proxy = wc_get_container()->get( LegacyProxy::class );
		$output       = new CommandOutput();
		$output->init( $legacy_proxy, $this->createMock( SchemaManager::class ) );

		$this->sut = new ConnectionCommands();
		$this->sut->init( $legacy_proxy, $output );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		Formatter::$calls = array();
		wp_set_current_user( 0 );
		Constants::clear_single_constant( 'JETPACK_BLOG_TOKEN' );
		if ( class_exists( External_Storage::class ) ) {
			$provider = new \ReflectionProperty( External_Storage::class, 'provider' );
			$provider->setAccessible( true );
			$provider->setValue( null, null );
		}

		parent::tearDown();
	}

	/**
	 * Run a command, capturing its WP-CLI exit.
	 *
	 * @param callable $command Runs the command.
	 * @return bool False when the command exited through WP_CLI::error().
	 */
	private static function run_command( callable $command ): bool {
		try {
			$command();
		} catch ( ConnectionCommandExit $exit ) {
			return false;
		}

		return true;
	}

	/**
	 * Log in a new user with a role.
	 *
	 * @param string $role User role.
	 */
	private function log_in_as( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * @testdox Registers the connection command leaves.
	 */
	public function test_registers_command_leaves(): void {
		$this->sut->register_commands();

		$this->assertSame(
			array( 'wc fraud-protection connection create', 'wc fraud-protection connection status', 'wc fraud-protection connection delete' ),
			array_keys( $this->commands )
		);
	}

	/**
	 * @testdox Connects a site that is not connected and reports its site ID.
	 */
	public function test_create_connects_site(): void {
		$this->tokens->method( 'validate_blog_token' )->willReturn( true );
		$this->log_in_as( 'administrator' );
		$this->manager->method( 'is_connected' )->willReturn( false );
		$this->manager->expects( $this->once() )
			->method( 'try_registration' )
			->with( true, true )
			->willReturnCallback(
				function (): bool {
					$this->mock_jetpack_blog_id( 12345 );
					return true;
				}
			);

		$this->assertTrue( self::run_command( fn() => $this->sut->create( array(), array() ) ) );
		$this->assertSame( array( array( 'success', 'The site is now connected. Site ID: 12345.' ) ), $this->output );
		$this->assertStringContainsString( 'https://wordpress.com/tos/', $this->confirmed[0] );
	}

	/**
	 * @testdox Does not connect the site when the terms are declined.
	 */
	public function test_create_stops_when_terms_declined(): void {
		$this->log_in_as( 'administrator' );
		$this->decline = true;
		$this->manager->method( 'is_connected' )->willReturn( false );
		$this->manager->expects( $this->never() )->method( 'try_registration' );

		$this->assertFalse( self::run_command( fn() => $this->sut->create( array(), array() ) ) );
	}

	/**
	 * @testdox Passes --yes to the confirmation, which skips it.
	 */
	public function test_create_skips_confirmation_with_yes(): void {
		$this->log_in_as( 'administrator' );
		$this->decline = true;
		$this->mock_jetpack_blog_id( 12345 );
		$this->tokens->method( 'validate_blog_token' )->willReturn( true );
		$this->manager->method( 'is_connected' )->willReturn( false );
		$this->manager->expects( $this->once() )->method( 'try_registration' )->willReturn( true );

		$this->assertTrue( self::run_command( fn() => $this->sut->create( array(), array( 'yes' => true ) ) ) );
	}

	/**
	 * @testdox Does not register again a site that is already connected.
	 */
	public function test_create_keeps_existing_connection(): void {
		$this->tokens->method( 'validate_blog_token' )->willReturn( true );
		$this->mock_jetpack_blog_id( 12345 );
		$this->manager->method( 'is_connected' )->willReturn( true );
		$this->manager->expects( $this->never() )->method( 'try_registration' );

		$this->assertTrue( self::run_command( fn() => $this->sut->create( array(), array() ) ) );
		$this->assertSame( array( array( 'success', 'The site is already connected. Site ID: 12345.' ) ), $this->output );
		$this->assertNull( $this->confirmed, 'There is nothing to accept when the site is already connected' );
	}

	/**
	 * @testdox Exits with an error when WordPress.com does not confirm an existing connection.
	 */
	public function test_create_reports_existing_connection_that_does_not_work(): void {
		$this->mock_jetpack_blog_id( 12345 );
		$this->manager->method( 'is_connected' )->willReturn( true );
		$this->manager->expects( $this->never() )->method( 'try_registration' );
		$this->tokens->method( 'validate_blog_token' )->willReturn( false );

		$this->assertFalse( self::run_command( fn() => $this->sut->create( array(), array() ) ) );
		$this->assertStringStartsWith( 'The site already has connection data. WordPress.com did not confirm', $this->output[0][1] );
		$this->assertStringContainsString( 'connection delete', $this->output[0][1] );
	}

	/**
	 * @testdox Exits with an error when WordPress.com does not confirm a new connection.
	 */
	public function test_create_reports_new_connection_that_does_not_work(): void {
		$this->log_in_as( 'administrator' );
		$this->mock_jetpack_blog_id( 12345 );
		$this->manager->method( 'is_connected' )->willReturn( false );
		$this->manager->method( 'try_registration' )->willReturn( true );
		$this->tokens->method( 'validate_blog_token' )->willReturn( false );

		$this->assertFalse( self::run_command( fn() => $this->sut->create( array(), array() ) ) );
		$this->assertStringStartsWith( 'The site was registered with WordPress.com, but', $this->output[0][1] );
	}

	/**
	 * @testdox Refuses to connect the site without an administrator as the current user.
	 *
	 * @testWith [""]
	 *           ["shop_manager"]
	 *
	 * @param string $role Role of the current user, or an empty string for no user.
	 */
	public function test_create_requires_administrator( string $role ): void {
		if ( '' !== $role ) {
			$this->log_in_as( $role );
		}
		$this->manager->method( 'is_connected' )->willReturn( false );
		$this->manager->expects( $this->never() )->method( 'try_registration' );

		$this->assertFalse( self::run_command( fn() => $this->sut->create( array(), array() ) ) );
		$this->assertStringContainsString( '--user', $this->output[0][1] );
	}

	/**
	 * @testdox Exits with an error when the registration fails.
	 * @dataProvider failed_registration_provider
	 *
	 * @param mixed  $result  Registration result.
	 * @param string $message Expected error message.
	 */
	public function test_create_reports_failure( $result, string $message ): void {
		$this->log_in_as( 'administrator' );
		$this->manager->method( 'is_connected' )->willReturn( false );
		$this->manager->method( 'try_registration' )->willReturn( $result );

		$this->assertFalse( self::run_command( fn() => $this->sut->create( array(), array() ) ) );
		$this->assertSame( array( array( 'error', $message ) ), $this->output );
	}

	/**
	 * Failed registration results.
	 *
	 * @return array<string, array{mixed, string}>
	 */
	public static function failed_registration_provider(): array {
		return array(
			'error'              => array( new \WP_Error( 'site_inaccessible', 'Unreachable.' ), 'The site could not be connected. Unreachable. (site_inaccessible)' ),
			'false'              => array( false, 'The site could not be connected.' ),
			'success without ID' => array( true, 'The site could not be connected.' ),
		);
	}

	/**
	 * @testdox Reports the status that WordPress.com gives for a site with connection data.
	 * @dataProvider token_check_provider
	 *
	 * @param mixed   $check   Token check result.
	 * @param string  $status  Expected status.
	 * @param ?string $warning Expected warning, or null for none.
	 */
	public function test_status_checks_connection( $check, string $status, ?string $warning ): void {
		$this->mock_jetpack_blog_id( 12345 );
		$this->manager->method( 'is_connected' )->willReturn( true );
		$this->tokens->expects( $this->once() )->method( 'validate_blog_token' )->willReturn( $check );

		$this->assertTrue( self::run_command( fn() => $this->sut->status( array(), array( 'format' => 'json' ) ) ) );

		$this->assertSame(
			array(
				'status'  => $status,
				'type'    => 'jetpack',
				'site_id' => 12345,
			),
			Formatter::$calls[0]['data']
		);
		$this->assertSame( array( 'format' => 'json' ), Formatter::$calls[0]['assoc_args'] );
		if ( is_null( $warning ) ) {
			$this->assertSame( array(), $this->output );
		} else {
			$this->assertSame( 'warning', $this->output[0][0] );
			$this->assertStringStartsWith( $warning, $this->output[0][1] );
			$this->assertStringContainsString( 'connection delete', $this->output[0][1] );
		}
	}

	/**
	 * Token check results.
	 *
	 * @return array<string, array{mixed, string, ?string}>
	 */
	public static function token_check_provider(): array {
		return array(
			'accepted' => array( true, 'connected', null ),
			'rejected' => array( false, 'unconfirmed', 'WordPress.com did not confirm that the connection works.' ),
			'failed'   => array( new \WP_Error( 'http_request_failed', 'Timed out.' ), 'unconfirmed', 'The connection could not be checked with WordPress.com. Timed out.' ),
		);
	}

	/**
	 * @testdox Reports a site without connection data as not connected, without asking WordPress.com.
	 */
	public function test_status_of_site_not_connected(): void {
		$this->manager->method( 'is_connected' )->willReturn( false );
		$this->tokens->expects( $this->never() )->method( 'validate_blog_token' );

		$this->assertTrue( self::run_command( fn() => $this->sut->status( array(), array() ) ) );

		$this->assertSame(
			array(
				'status'  => 'not_connected',
				'type'    => 'jetpack',
				'site_id' => '',
			),
			Formatter::$calls[0]['data']
		);
		$this->assertSame( 'warning', $this->output[0][0] );
		$this->assertStringContainsString( 'connection create', $this->output[0][1] );
	}

	/**
	 * @testdox Warns about the affected plugins and users, then removes the connection and the site ID.
	 */
	public function test_delete_disconnects_site(): void {
		$this->log_in_as( 'administrator' );
		$this->given_connection();
		$this->manager->expects( $this->once() )->method( 'disconnect_site' );

		$this->assertTrue( self::run_command( fn() => $this->sut->delete( array(), array( 'yes' => true ) ) ) );

		$warnings = implode( "\n", array_column( array_filter( $this->output, fn( array $entry ): bool => 'warning' === $entry[0] ), 1 ) );
		$this->assertStringContainsString( 'NOT ONLY FRAUD PROTECTION', $warnings );
		$this->assertStringContainsString( 'WooCommerce, WooPayments', $warnings );
		$this->assertStringContainsString( wp_get_current_user()->user_login, $warnings );
		$this->assertSame( 'success', end( $this->output )[0] );
		$this->assertFalse( \Jetpack_Options::get_option( 'id' ) );
	}

	/**
	 * @testdox Keeps the connection when the confirmation is declined.
	 */
	public function test_delete_stops_when_declined(): void {
		$this->log_in_as( 'administrator' );
		$this->given_connection();
		$this->decline = true;
		$this->manager->expects( $this->never() )->method( 'disconnect_site' );

		$this->assertFalse( self::run_command( fn() => $this->sut->delete( array(), array() ) ) );
		$this->assertSame( 12345, \Jetpack_Options::get_option( 'id' ) );
	}

	/**
	 * @testdox Refuses to disconnect the site without an administrator as the current user.
	 */
	public function test_delete_requires_administrator(): void {
		$this->given_connection();
		$this->manager->expects( $this->never() )->method( 'disconnect_site' );

		$this->assertFalse( self::run_command( fn() => $this->sut->delete( array(), array( 'yes' => true ) ) ) );
		$this->assertStringContainsString( '--user', $this->output[0][1] );
	}

	/**
	 * @testdox Exits with an error and keeps the site ID when the site is still connected afterwards.
	 */
	public function test_delete_reports_remaining_connection(): void {
		$this->log_in_as( 'administrator' );
		$this->given_connection( true );

		$this->assertFalse( self::run_command( fn() => $this->sut->delete( array(), array( 'yes' => true ) ) ) );
		$this->assertSame( 'error', end( $this->output )[0] );
		$this->assertSame( 12345, \Jetpack_Options::get_option( 'id' ) );
	}

	/**
	 * @testdox Does nothing when the site is not connected.
	 */
	public function test_delete_without_connection(): void {
		$this->manager->method( 'is_connected' )->willReturn( false );
		$this->manager->expects( $this->never() )->method( 'disconnect_site' );

		$this->assertTrue( self::run_command( fn() => $this->sut->delete( array(), array() ) ) );
		$this->assertSame( array( array( 'success', 'The site is not connected, so there is nothing to disconnect.' ) ), $this->output );
	}

	/**
	 * @testdox Removes the site ID left by an earlier connection, without disconnecting the site again.
	 */
	public function test_delete_removes_leftover_site_id(): void {
		$this->log_in_as( 'administrator' );
		\Jetpack_Options::update_option( 'id', 12345 );
		$this->manager->method( 'is_connected' )->willReturn( false );
		$this->manager->expects( $this->never() )->method( 'disconnect_site' );

		$this->assertTrue( self::run_command( fn() => $this->sut->delete( array(), array() ) ) );
		$this->assertStringContainsString( '12345', $this->confirmed[0] );
		$this->assertSame( array( 'success' ), array_column( $this->output, 0 ) );
		$this->assertFalse( \Jetpack_Options::get_option( 'id' ) );
	}

	/**
	 * @testdox Exits with an error when the site ID can't be removed.
	 */
	public function test_delete_reports_remaining_site_id(): void {
		$this->log_in_as( 'administrator' );
		$this->given_connection();
		$keep_value = fn( $value, $old_value ) => $old_value;
		add_filter( 'pre_update_option_jetpack_options', $keep_value, 10, 2 );

		$completed = self::run_command( fn() => $this->sut->delete( array(), array( 'yes' => true ) ) );
		remove_filter( 'pre_update_option_jetpack_options', $keep_value );

		$this->assertFalse( $completed );
		$this->assertStringContainsString( 'site ID could not be removed', end( $this->output )[1] );
	}

	/**
	 * @testdox Does not disconnect a site whose connection data is not in the database, and does not suggest it.
	 *
	 * @testWith ["constant", "JETPACK_BLOG_TOKEN"]
	 *           ["host", "hosting environment"]
	 *
	 * @param string $source  Source of the connection data.
	 * @param string $message Text expected in the messages.
	 */
	public function test_external_connection_data_is_not_deleted( string $source, string $message ): void {
		$this->log_in_as( 'administrator' );
		\Jetpack_Options::update_option( 'id', 12345 );
		if ( 'constant' === $source ) {
			Constants::set_constant( 'JETPACK_BLOG_TOKEN', 'abc.def' );
		} else {
			$this->register_host_storage();
		}
		$this->manager->method( 'is_connected' )->willReturn( true );
		$this->manager->expects( $this->never() )->method( 'disconnect_site' );
		$this->tokens->method( 'validate_blog_token' )->willReturn( false );

		$this->assertFalse( self::run_command( fn() => $this->sut->delete( array(), array( 'yes' => true ) ) ) );
		$this->assertStringStartsWith( 'Nothing was changed.', $this->output[0][1] );
		$this->assertStringContainsString( $message, $this->output[0][1] );

		$this->sut->status( array(), array() );
		$this->assertStringContainsString( $message, $this->output[1][1] );
		$this->assertStringNotContainsString( 'connection delete', $this->output[1][1] );
	}

	/**
	 * Supply the connection data from the hosting environment.
	 */
	private function register_host_storage(): void {
		if ( ! class_exists( External_Storage::class ) ) {
			$this->markTestSkipped( 'This WooCommerce version bundles a Jetpack Connection package without external storage.' );
		}

		$provider = $this->createMock( Storage_Provider_Interface::class );
		$provider->method( 'is_available' )->willReturn( true );
		$provider->method( 'should_handle' )->willReturn( true );
		$provider->method( 'get' )->willReturnMap( array( array( 'id', 12345 ), array( 'blog_token', 'abc.def' ) ) );
		External_Storage::register_provider( $provider );
	}

	/**
	 * Set up a connection used by two plugins and the current user.
	 *
	 * @param bool $remains Whether the site is still connected after disconnecting it.
	 */
	private function given_connection( bool $remains = false ): void {
		\Jetpack_Options::update_option( 'id', 12345 );
		$this->manager->method( 'is_connected' )->willReturnOnConsecutiveCalls( true, $remains );
		$this->manager->method( 'get_connected_users' )->willReturn( array( wp_get_current_user() ) );
		$this->manager->method( 'get_connected_plugins' )->willReturn(
			array(
				'woocommerce'          => array( 'name' => 'WooCommerce' ),
				'woocommerce-payments' => array( 'name' => 'WooPayments' ),
			)
		);
	}
}
