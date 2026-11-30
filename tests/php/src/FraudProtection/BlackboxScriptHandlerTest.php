<?php
/**
 * BlackboxScriptHandlerTest class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\FraudProtection;

use Automattic\WooCommerce\FraudProtection\BlackboxScriptHandler;
use Automattic\WooCommerce\FraudProtection\Tests\FraudProtectionUnitTestCase;
use Automattic\WooCommerce\Internal\FraudProtectionPlugin\Sessions\SessionIdentityManager;

/**
 * Tests for BlackboxScriptHandler.
 *
 * @covers \Automattic\WooCommerce\FraudProtection\BlackboxScriptHandler
 */
class BlackboxScriptHandlerTest extends FraudProtectionUnitTestCase {

	/**
	 * Handle of the gateway script that the register_scripts_for() tests use.
	 */
	private const GATEWAY_SCRIPT = 'my-gateway-checkout';

	/**
	 * The system under test.
	 *
	 * @var BlackboxScriptHandler
	 */
	private BlackboxScriptHandler $sut;

	/**
	 * Mock session identity manager.
	 *
	 * @var SessionIdentityManager&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $session_identity_manager;

	/**
	 * Jetpack option filters added by this test.
	 *
	 * @var callable[]
	 */
	private array $jetpack_option_filters = array();

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->jetpack_option_filters = array();

		$this->session_identity_manager = $this->createMock( SessionIdentityManager::class );
		$this->session_identity_manager->method( 'get_identity_cookie_settings' )->willReturn(
			array(
				'name'   => 'wfp_id',
				'path'   => '/',
				'domain' => '',
			)
		);

		$this->sut = new BlackboxScriptHandler();
		$this->sut->init( $this->session_identity_manager );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
		remove_filter( 'pre_option_jetpack_options', '__return_empty_array' );
		foreach ( $this->jetpack_option_filters as $filter ) {
			remove_filter( 'jetpack_options', $filter, 10 );
		}
		$this->jetpack_option_filters = array();
		delete_transient( 'wc_fraud_protection_missing_blog_id_log' );
		remove_filter( 'print_scripts_array', array( $this->sut, 'leave_out_shared_scripts_on_excluded_pages' ) );
		remove_filter( 'wp_script_attributes', array( $this->sut, 'add_script_attributes' ) );
		remove_filter( 'wp_inline_script_attributes', array( $this->sut, 'add_script_attributes' ) );
		remove_all_filters( 'woocommerce_fraud_protection_script_attributes' );
		wp_dequeue_script( self::GATEWAY_SCRIPT );
		wp_deregister_script( self::GATEWAY_SCRIPT );
		wp_scripts()->done = array_values( array_diff( wp_scripts()->done, array( self::GATEWAY_SCRIPT ) ) );
		$this->reset_fraud_protection_scripts();
		$this->leave_excluded_render_context();

		global $wp;
		unset( $wp->query_vars['order-pay'] );
		unset( $wp->query_vars['order-received'] );
		if ( WC()->session instanceof \WC_Session ) {
			WC()->session->set( SessionIdentityManager::CUSTOMER_IDENTITY_ID_KEY, null );
		}

		parent::tearDown();
	}

	/**
	 * @testdox request_scripts() enqueues and configures the shared SDK and init script.
	 */
	public function test_request_scripts_enqueues_shared_scripts(): void {
		$this->mock_jetpack_blog_id( 42 );

		$this->assertTrue( $this->sut->request_scripts() );
		$this->assertTrue( wp_script_is( 'wc-fraud-protection-blackbox', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'wc-fraud-protection-blackbox-init', 'registered' ) );
		$this->assertTrue( wp_script_is( 'wc-fraud-protection-blackbox-init', 'enqueued' ) );

		$init_script = wp_scripts()->query( 'wc-fraud-protection-blackbox-init', 'registered' );
		$this->assertNotFalse( $init_script );
		$this->assertSame(
			plugins_url( 'assets/js/blackbox-init.js', WC_FRAUD_PROTECTION_PLUGIN_FILE ),
			$init_script->src
		);
		$this->assertSame( array( 'wc-fraud-protection-blackbox' ), $init_script->deps );

		$data = (string) wp_scripts()->get_data( 'wc-fraud-protection-blackbox-init', 'data' );
		$this->assertStringContainsString( '"apiKey":"woo:42"', $data );
		$this->assertStringNotContainsString( 'identityKey', $data );
		// Decode instead of matching the string: older WordPress versions escape "/" as "\/".
		$this->assertSame( 1, preg_match( '/\Avar wcFraudProtection = (.*);\z/s', $data, $matches ) );
		$localized = json_decode( $matches[1], true );
		$this->assertIsArray( $localized );
		$this->assertSame(
			array(
				'name'   => 'wfp_id',
				'path'   => '/',
				'domain' => '',
			),
			$localized['config']['identityCookie'] ?? null
		);
		$this->assertStringContainsString( '"timeout":3000', $data );
		$this->assertStringContainsString( '"sessionIdField":"wc_fraud_protection_session_id"', $data );
		$this->assertStringContainsString( '"sessionIdErrorField":"wc_fraud_protection_session_id_error"', $data );
	}

	/**
	 * @testdox request_pay_for_order_script() enqueues the shared scripts and the pay-for-order script.
	 */
	public function test_request_pay_for_order_script_enqueues_pay_form_script(): void {
		$this->mock_jetpack_blog_id( 42 );

		$this->assertTrue( $this->sut->request_pay_for_order_script() );
		$this->assertTrue( wp_script_is( 'wc-fraud-protection-blackbox-init', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'wc-fraud-protection-pay-for-order', 'enqueued' ) );

		$script = wp_scripts()->query( 'wc-fraud-protection-pay-for-order', 'registered' );
		$this->assertNotFalse( $script );
		$this->assertSame( plugins_url( 'assets/js/pay-for-order.js', WC_FRAUD_PROTECTION_PLUGIN_FILE ), $script->src );
		$this->assertSame( array( 'wc-fraud-protection-blackbox-init', 'jquery' ), $script->deps );
	}

	/**
	 * @testdox register_scripts_for() registers the shared scripts without enqueueing them, and makes the given script depend on the init script, once.
	 */
	public function test_register_scripts_for_adds_the_init_dependency(): void {
		$this->mock_jetpack_blog_id( 42 );
		wp_register_script( self::GATEWAY_SCRIPT, 'https://example.test/checkout.js', array( 'jquery' ), '1.0.0', true );

		$this->assertTrue( $this->sut->register_scripts_for( self::GATEWAY_SCRIPT ) );
		$this->assertTrue( $this->sut->register_scripts_for( self::GATEWAY_SCRIPT ) );

		$this->assertSame( array( 'jquery', 'wc-fraud-protection-blackbox-init' ), wp_scripts()->query( self::GATEWAY_SCRIPT, 'registered' )->deps );
		$this->assertTrue( wp_script_is( 'wc-fraud-protection-blackbox-init', 'registered' ) );
		$this->assertFalse( wp_script_is( 'wc-fraud-protection-blackbox-init', 'enqueued' ), 'Nothing loads until the script is enqueued' );
		$data = (string) wp_scripts()->get_data( 'wc-fraud-protection-blackbox-init', 'data' );
		$this->assertStringContainsString( '"apiKey":"woo:42"', $data );
		$this->assertSame( 1, substr_count( $data, 'var wcFraudProtection' ) );
	}

	/**
	 * @testdox A script registered with register_scripts_for() prints after the shared scripts once it is enqueued.
	 */
	public function test_register_scripts_for_prints_the_shared_scripts_with_the_enqueued_script(): void {
		$this->mock_jetpack_blog_id( 42 );
		wp_register_script( self::GATEWAY_SCRIPT, 'https://example.test/checkout.js', array(), '1.0.0', true );
		$this->assertTrue( $this->sut->register_scripts_for( self::GATEWAY_SCRIPT ) );
		wp_enqueue_script( self::GATEWAY_SCRIPT );

		$output = $this->print_gateway_script();

		$init_position    = strpos( $output, 'assets/js/blackbox-init.js' );
		$gateway_position = strpos( $output, 'https://example.test/checkout.js' );
		$this->assertStringContainsString( 'https://blackbox-api.wp.com/v1/dist/v.js', $output );
		$this->assertNotFalse( $init_position );
		$this->assertNotFalse( $gateway_position );
		$this->assertLessThan( $gateway_position, $init_position );
	}

	/**
	 * @testdox The shared script tags opt out of caching plugins' script optimization, and other tags are left alone.
	 */
	public function test_shared_script_tags_opt_out_of_script_optimization(): void {
		$opt_outs = $this->get_script_tag_attributes(
			$this->print_shared_scripts_with_gateway_script(),
			array( 'nowprocket', 'data-no-minify', 'nitro-exclude' )
		);

		$opted_out = array( true, '1', true );
		$this->assertSame(
			array(
				'wc-fraud-protection-blackbox-js'      => $opted_out,
				'wc-fraud-protection-blackbox-init-js-extra' => $opted_out,
				'wc-fraud-protection-blackbox-init-js' => $opted_out,
				self::GATEWAY_SCRIPT . '-js'           => array( null, null, null ),
			),
			$opt_outs
		);
	}

	/**
	 * @testdox The woocommerce_fraud_protection_script_attributes filter receives the opt-outs and the tag ID of each shared script tag, and sets the attributes that are added.
	 */
	public function test_script_attributes_filter_sets_the_added_attributes(): void {
		$received = array();
		add_filter(
			'woocommerce_fraud_protection_script_attributes',
			function ( $added_attributes, $tag_id ) use ( &$received ) {
				$received[ $tag_id ] = $added_attributes;
				unset( $added_attributes['nitro-exclude'] );
				$added_attributes['data-cfasync'] = 'false';
				return $added_attributes;
			},
			10,
			2
		);

		$attributes = $this->get_script_tag_attributes(
			$this->print_shared_scripts_with_gateway_script(),
			array( 'nowprocket', 'data-no-minify', 'nitro-exclude', 'data-cfasync' )
		);

		$default = array(
			'nowprocket'     => true,
			'data-no-minify' => '1',
			'nitro-exclude'  => true,
		);
		$this->assertSame(
			array(
				'wc-fraud-protection-blackbox-js'      => $default,
				'wc-fraud-protection-blackbox-init-js-extra' => $default,
				'wc-fraud-protection-blackbox-init-js' => $default,
			),
			$received
		);

		$filtered = array( true, '1', null, 'false' );
		$this->assertSame(
			array(
				'wc-fraud-protection-blackbox-js'      => $filtered,
				'wc-fraud-protection-blackbox-init-js-extra' => $filtered,
				'wc-fraud-protection-blackbox-init-js' => $filtered,
				self::GATEWAY_SCRIPT . '-js'           => array( null, null, null, null ),
			),
			$attributes
		);
	}

	/**
	 * @testdox The woocommerce_fraud_protection_script_attributes filter replaces or removes attributes that a shared script tag already has.
	 */
	public function test_script_attributes_filter_replaces_existing_attributes(): void {
		add_filter(
			'woocommerce_fraud_protection_script_attributes',
			function ( $added_attributes, $tag_id ) {
				$added_attributes['type'] = 'wc-fraud-protection-blackbox-js' === $tag_id ? 'text/plain' : false;
				return $added_attributes;
			},
			10,
			2
		);
		$this->mock_jetpack_blog_id( 42 );
		wp_register_script( self::GATEWAY_SCRIPT, 'https://example.test/checkout.js', array(), '1.0.0', true );
		$this->assertTrue( $this->sut->register_scripts_for( self::GATEWAY_SCRIPT ) );

		// The attributes that older WordPress versions pass for themes without HTML5 script support.
		$output  = wp_get_script_tag(
			array(
				'type' => 'text/javascript',
				'src'  => 'https://blackbox-api.wp.com/v1/dist/v.js',
				'id'   => 'wc-fraud-protection-blackbox-js',
			)
		);
		$output .= wp_get_inline_script_tag(
			'var wcFraudProtection = {};',
			array(
				'type' => 'text/javascript',
				'id'   => 'wc-fraud-protection-blackbox-init-js-extra',
			)
		);

		$this->assertSame(
			array(
				'wc-fraud-protection-blackbox-js' => array( 'text/plain', true ),
				'wc-fraud-protection-blackbox-init-js-extra' => array( null, true ),
			),
			$this->get_script_tag_attributes( $output, array( 'type', 'nowprocket' ) )
		);
	}

	/**
	 * @testdox The woocommerce_fraud_protection_script_attributes filter replaces or removes an existing attribute spelled with different letter case.
	 */
	public function test_script_attributes_filter_matches_existing_attributes_case_insensitively(): void {
		add_filter(
			'woocommerce_fraud_protection_script_attributes',
			function ( $added_attributes, $tag_id ) {
				$added_attributes['type'] = 'wc-fraud-protection-blackbox-js' === $tag_id ? 'text/plain' : false;
				return $added_attributes;
			},
			10,
			2
		);
		$this->mock_jetpack_blog_id( 42 );
		wp_register_script( self::GATEWAY_SCRIPT, 'https://example.test/checkout.js', array(), '1.0.0', true );
		$this->assertTrue( $this->sut->register_scripts_for( self::GATEWAY_SCRIPT ) );

		// Attributes as another plugin's attribute filter could spell them.
		$output  = wp_get_script_tag(
			array(
				'src'  => 'https://blackbox-api.wp.com/v1/dist/v.js',
				'id'   => 'wc-fraud-protection-blackbox-js',
				'TYPE' => 'text/javascript',
			)
		);
		$output .= wp_get_inline_script_tag(
			'var wcFraudProtection = {};',
			array(
				'id'   => 'wc-fraud-protection-blackbox-init-js-extra',
				'Type' => 'text/javascript',
			)
		);

		$this->assertSame(
			array(
				'wc-fraud-protection-blackbox-js' => array( 'text/plain' ),
				'wc-fraud-protection-blackbox-init-js-extra' => array( null ),
			),
			$this->get_script_tag_attributes( $output, array( 'type' ) )
		);
		$this->assertSame( 1, substr_count( strtolower( $output ), 'type=' ) );
	}

	/**
	 * @testdox The woocommerce_fraud_protection_script_attributes filter replaces or removes a default attribute through a name spelled with different letter case.
	 */
	public function test_script_attributes_filter_matches_added_attributes_case_insensitively(): void {
		add_filter(
			'woocommerce_fraud_protection_script_attributes',
			function ( $added_attributes ) {
				$added_attributes['NOWPROCKET']     = false;
				$added_attributes['Data-No-Minify'] = '0';
				return $added_attributes;
			}
		);

		$attributes = $this->get_script_tag_attributes(
			$this->print_shared_scripts_with_gateway_script(),
			array( 'nowprocket', 'data-no-minify', 'nitro-exclude' )
		);

		$filtered = array( null, '0', true );
		$this->assertSame(
			array(
				'wc-fraud-protection-blackbox-js'      => $filtered,
				'wc-fraud-protection-blackbox-init-js-extra' => $filtered,
				'wc-fraud-protection-blackbox-init-js' => $filtered,
				self::GATEWAY_SCRIPT . '-js'           => array( null, null, null ),
			),
			$attributes
		);
	}

	/**
	 * @testdox The woocommerce_fraud_protection_script_attributes filter cannot set id or src on a shared script tag, and invalid entries are skipped.
	 */
	public function test_script_attributes_filter_cannot_set_id_or_src_and_skips_invalid_entries(): void {
		add_filter(
			'woocommerce_fraud_protection_script_attributes',
			fn() => array(
				'id'             => 'replaced',
				'SRC'            => 'https://example.test/replaced.js',
				'bad name'       => '1',
				'"><img'         => '1',
				'onload=x'       => '1',
				"data-x\n"       => '1',
				''               => '1',
				0                => 'nowprocket',
				'nitro-exclude'  => array( 'not', 'scalar' ),
				'data-no-minify' => '1',
				'@load'          => 'kept',
			)
		);

		$output = $this->print_shared_scripts_with_gateway_script();

		$this->assertStringNotContainsString( 'replaced', $output );
		$this->assertStringNotContainsString( '<img', $output );
		$this->assertStringNotContainsString( 'onload', $output );
		$this->assertStringNotContainsString( 'data-x', $output );
		$this->assertStringContainsString( 'https://blackbox-api.wp.com/v1/dist/v.js', $output );

		$attributes = $this->get_script_tag_attributes( $output, array( 'data-no-minify', 'nowprocket', 'nitro-exclude', '@load' ) );
		$this->assertSame( array( '1', null, null, 'kept' ), $attributes['wc-fraud-protection-blackbox-js'] ?? null );
		$this->assertSame( array( '1', null, null, 'kept' ), $attributes['wc-fraud-protection-blackbox-init-js'] ?? null );
	}

	/**
	 * @testdox The shared script tags get the opt-outs when the woocommerce_fraud_protection_script_attributes filter fails with $_dataName.
	 * @dataProvider invalid_script_attributes_filter_provider
	 *
	 * @param callable $callback     The filter callback.
	 * @param string   $expected_log Substring of the expected warning.
	 * @param bool     $forwarded    Whether the warning is forwarded to the platform log.
	 */
	public function test_script_attributes_filter_falls_back_to_the_opt_outs( callable $callback, string $expected_log, bool $forwarded ): void {
		$this->spy_on_controller_logging();
		add_filter( 'woocommerce_fraud_protection_script_attributes', $callback );

		$attributes = $this->get_script_tag_attributes(
			$this->print_shared_scripts_with_gateway_script(),
			array( 'nowprocket', 'data-no-minify', 'nitro-exclude' )
		);

		$opted_out = array( true, '1', true );
		$this->assertSame( $opted_out, $attributes['wc-fraud-protection-blackbox-js'] ?? null );
		$this->assertSame( $opted_out, $attributes['wc-fraud-protection-blackbox-init-js'] ?? null );
		$this->assertLogged(
			'warning',
			$expected_log,
			array( 'filter' => 'woocommerce_fraud_protection_script_attributes' ),
			$forwarded
		);
	}

	/**
	 * Data provider for test_script_attributes_filter_falls_back_to_the_opt_outs().
	 *
	 * @return array<string, array{callable, string, bool}>
	 */
	public function invalid_script_attributes_filter_provider(): array {
		return array(
			'a non-array value' => array( fn() => 'nowprocket', 'returned an unexpected type', false ),
			'an exception'      => array(
				function () {
					throw new \RuntimeException( 'Filter failure' );
				},
				'threw',
				true,
			),
		);
	}

	/**
	 * @testdox register_scripts_for() also works for a script that is already enqueued.
	 */
	public function test_register_scripts_for_accepts_an_enqueued_script(): void {
		$this->mock_jetpack_blog_id( 42 );
		wp_enqueue_script( self::GATEWAY_SCRIPT, 'https://example.test/checkout.js', array(), '1.0.0', true );

		$this->assertTrue( $this->sut->register_scripts_for( self::GATEWAY_SCRIPT ) );

		$this->assertTrue( wp_script_is( 'wc-fraud-protection-blackbox-init', 'enqueued' ), 'The init script is enqueued through the dependency' );
	}

	/**
	 * @testdox The shared scripts are left out on excluded pages, and the dependent script still prints.
	 *
	 * @dataProvider excluded_page_provider
	 *
	 * @param callable $enter_context Puts the request into a page that must not load the shared scripts.
	 */
	public function test_register_scripts_for_leaves_out_the_shared_scripts_on_excluded_pages( callable $enter_context ): void {
		$this->mock_jetpack_blog_id( 42 );
		wp_register_script( self::GATEWAY_SCRIPT, 'https://example.test/checkout.js', array(), '1.0.0', true );
		$this->assertTrue( $this->sut->register_scripts_for( self::GATEWAY_SCRIPT ) );
		wp_enqueue_script( self::GATEWAY_SCRIPT );
		$enter_context( $this );

		$output = $this->print_gateway_script();

		$this->assertStringContainsString( 'https://example.test/checkout.js', $output );
		$this->assertStringNotContainsString( 'assets/js/blackbox-init.js', $output );
		$this->assertStringNotContainsString( 'https://blackbox-api.wp.com/v1/dist/v.js', $output );
	}

	/**
	 * Pages that must not load the shared scripts.
	 *
	 * @return array<string, array{0: callable}>
	 */
	public function excluded_page_provider(): array {
		return array_merge(
			$this->excluded_render_context_provider(),
			array(
				'order confirmation' => array(
					function (): void {
						add_filter( 'woocommerce_is_order_received_page', '__return_true' );
					},
				),
			)
		);
	}

	/**
	 * @testdox register_scripts_for() leaves the script unchanged when the shared scripts are unavailable.
	 *
	 * @dataProvider unavailable_shared_scripts_provider
	 *
	 * @param callable $make_unavailable Makes the shared scripts unavailable.
	 */
	public function test_register_scripts_for_leaves_the_script_without_shared_scripts( callable $make_unavailable ): void {
		$this->mock_jetpack_blog_id( 42 );
		$make_unavailable();
		wp_register_script( self::GATEWAY_SCRIPT, 'https://example.test/checkout.js', array( 'jquery' ), '1.0.0', true );

		$this->assertFalse( $this->sut->register_scripts_for( self::GATEWAY_SCRIPT ) );

		$this->assertFalse( wp_script_is( 'wc-fraud-protection-blackbox-init', 'registered' ) );
		$this->assertSame( array( 'jquery' ), wp_scripts()->query( self::GATEWAY_SCRIPT, 'registered' )->deps );
	}

	/**
	 * Ways the shared scripts can be unavailable when a script is registered.
	 *
	 * @return array<string, array{0: callable}>
	 */
	public function unavailable_shared_scripts_provider(): array {
		return array(
			'no Jetpack connection' => array(
				function (): void {
					add_filter( 'pre_option_jetpack_options', '__return_empty_array' );
				},
			),
			'admin'                 => array(
				function (): void {
					set_current_screen( 'dashboard' );
				},
			),
		);
	}

	/**
	 * @testdox register_scripts_for() changes nothing and logs a warning for a script that is not registered or was already printed.
	 *
	 * @dataProvider unusable_script_provider
	 *
	 * @param bool $register Whether the script is registered.
	 */
	public function test_register_scripts_for_rejects_an_unusable_script( bool $register ): void {
		$this->spy_on_controller_logging();
		$this->mock_jetpack_blog_id( 42 );
		if ( $register ) {
			wp_register_script( self::GATEWAY_SCRIPT, 'https://example.test/checkout.js', array(), '1.0.0', true );
			wp_scripts()->done[] = self::GATEWAY_SCRIPT;
		}

		$this->assertFalse( $this->sut->register_scripts_for( self::GATEWAY_SCRIPT ) );

		$this->assertFalse( wp_script_is( 'wc-fraud-protection-blackbox-init', 'registered' ) );
		$this->assertLogged( 'warning', 'not registered or was already printed', array( 'script_handle' => self::GATEWAY_SCRIPT ) );
	}

	/**
	 * Scripts that cannot get the dependency.
	 *
	 * @return array<string, array{bool}>
	 */
	public function unusable_script_provider(): array {
		return array(
			'not registered'  => array( false ),
			'already printed' => array( true ),
		);
	}

	/**
	 * @testdox request_pay_for_order_script() enqueues nothing when the shared scripts are unavailable.
	 */
	public function test_request_pay_for_order_script_skips_without_shared_scripts(): void {
		add_filter( 'pre_option_jetpack_options', '__return_empty_array' );

		$this->assertFalse( $this->sut->request_pay_for_order_script() );
		$this->assertFalse( wp_script_is( 'wc-fraud-protection-blackbox-init', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'wc-fraud-protection-pay-for-order', 'enqueued' ) );
	}

	/**
	 * @testdox request_scripts() does not render the session identity or set the identity cookie.
	 */
	public function test_request_scripts_does_not_render_session_identity(): void {
		$this->mock_jetpack_blog_id( 42 );
		$identity = '0123456789abcdef0123456789abcdef';
		WC()->session->set( SessionIdentityManager::CUSTOMER_IDENTITY_ID_KEY, $identity );
		$had_cookie = array_key_exists( SessionIdentityManager::IDENTITY_COOKIE_NAME, $_COOKIE );

		$handler = new BlackboxScriptHandler();
		$handler->init( new SessionIdentityManager() );

		$this->assertTrue( $handler->request_scripts() );
		$data = (string) wp_scripts()->get_data( 'wc-fraud-protection-blackbox-init', 'data' );
		$this->assertStringNotContainsString( $identity, $data, 'Pages must stay cacheable, so the identity is read from the cookie in the browser' );
		$this->assertSame( $had_cookie, array_key_exists( SessionIdentityManager::IDENTITY_COOKIE_NAME, $_COOKIE ), 'Rendering the scripts must not create the identity cookie' );
	}

	/**
	 * @testdox A managed URL correction registered after bootstrap applies when scripts are requested.
	 */
	public function test_request_scripts_resolves_init_url_after_a_late_url_correction(): void {
		$this->mock_jetpack_blog_id( 42 );
		$correction = function ( $url, $path, $plugin_file ) {
			unset( $plugin_file );

			return 'assets/js/blackbox-init.js' === $path ? 'https://managed.example.test/woocommerce-fraud-protection/assets/js/blackbox-init.js' : $url;
		};
		add_filter( 'plugins_url', $correction, 10, 3 );

		$this->assertTrue( $this->sut->request_scripts() );
		$init_script = wp_scripts()->query( 'wc-fraud-protection-blackbox-init', 'registered' );
		$this->assertNotFalse( $init_script );
		$this->assertSame( 'https://managed.example.test/woocommerce-fraud-protection/assets/js/blackbox-init.js', $init_script->src );
	}

	/**
	 * @testdox Repeated requests use one SDK registration and one init configuration.
	 */
	public function test_request_scripts_is_idempotent(): void {
		$this->mock_jetpack_blog_id( 12345 );
		$identity_manager = $this->createMock( SessionIdentityManager::class );
		$identity_manager->expects( $this->once() )->method( 'get_identity_cookie_settings' )->willReturn(
			array(
				'name'   => 'wfp_id',
				'path'   => '/',
				'domain' => '',
			)
		);
		$handler = new BlackboxScriptHandler();
		$handler->init( $identity_manager );

		$this->assertTrue( $handler->request_scripts() );
		$first_data = wp_scripts()->get_data( 'wc-fraud-protection-blackbox-init', 'data' );

		$this->assertTrue( $handler->request_scripts() );

		$this->assertSame( $first_data, wp_scripts()->get_data( 'wc-fraud-protection-blackbox-init', 'data' ) );
		$this->assertSame( 1, substr_count( (string) $first_data, 'var wcFraudProtection' ) );
		$this->assertSame( 1, array_count_values( wp_scripts()->queue )['wc-fraud-protection-blackbox'] );
		$this->assertSame( 1, array_count_values( wp_scripts()->queue )['wc-fraud-protection-blackbox-init'] );
	}

	/**
	 * @testdox request_scripts() after register_scripts_for() enqueues the shared scripts and keeps one init configuration.
	 */
	public function test_request_scripts_after_register_scripts_for_configures_once(): void {
		$this->mock_jetpack_blog_id( 42 );
		wp_register_script( self::GATEWAY_SCRIPT, 'https://example.test/checkout.js', array(), '1.0.0', true );
		$this->assertTrue( $this->sut->register_scripts_for( self::GATEWAY_SCRIPT ) );

		$this->assertTrue( $this->sut->request_scripts() );

		$this->assertTrue( wp_script_is( 'wc-fraud-protection-blackbox', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'wc-fraud-protection-blackbox-init', 'enqueued' ) );
		$this->assertSame( 1, substr_count( (string) wp_scripts()->get_data( 'wc-fraud-protection-blackbox-init', 'data' ), 'var wcFraudProtection' ) );
	}

	/**
	 * @testdox A queued consumer dependency does not prevent request_scripts() from configuring the init handle.
	 */
	public function test_request_scripts_configures_an_unregistered_init_dependency(): void {
		$this->mock_jetpack_blog_id( 12345 );
		wp_register_script(
			'wc-fraud-protection-extension-flow',
			'https://example.com/extension-flow.js',
			array( 'wc-fraud-protection-blackbox-init' ),
			'1.0',
			true
		);
		wp_enqueue_script( 'wc-fraud-protection-extension-flow' );

		$this->assertTrue( wp_script_is( 'wc-fraud-protection-blackbox-init', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'wc-fraud-protection-blackbox-init', 'registered' ) );
		$this->assertTrue( $this->sut->request_scripts() );
		$this->assertTrue( wp_script_is( 'wc-fraud-protection-blackbox-init', 'registered' ) );
		$this->assertStringContainsString(
			'"apiKey":"woo:12345"',
			(string) wp_scripts()->get_data( 'wc-fraud-protection-blackbox-init', 'data' )
		);
	}

	/**
	 * @testdox A missing blog ID is checked on every request_scripts() call and logged once per hour.
	 */
	public function test_missing_blog_id_is_checked_each_time_and_logged_once_per_hour(): void {
		$logging_spy  = $this->spy_on_controller_logging();
		$option_reads = 0;
		$this->add_jetpack_option_filter(
			function ( $value, string $name ) use ( &$option_reads ) {
				if ( 'id' === $name ) {
					++$option_reads;
					return false;
				}

				return $value;
			}
		);

		$this->assertFalse( $this->sut->request_scripts() );
		$this->assertFalse( $this->sut->request_scripts() );
		$this->assertFalse( $this->sut->request_scripts() );

		$this->assertSame( 3, $option_reads );
		$this->assertFalse( wp_script_is( 'wc-fraud-protection-blackbox-init', 'enqueued' ) );

		$matching_logs = array_filter(
			$logging_spy->entries,
			function ( array $entry ): bool {
				return str_contains( $entry['message'], 'Jetpack blog ID not available' );
			}
		);
		$this->assertCount( 1, $matching_logs );
		$this->assertTrue( reset( $matching_logs )['forwarded'] );
		$this->assertGreaterThanOrEqual( time() + HOUR_IN_SECONDS - 5, get_option( '_transient_timeout_wc_fraud_protection_missing_blog_id_log' ) );
		$this->assertLessThanOrEqual( time() + HOUR_IN_SECONDS, get_option( '_transient_timeout_wc_fraud_protection_missing_blog_id_log' ) );
	}

	/**
	 * @testdox A handler recovers immediately when the blog ID becomes available after a miss.
	 */
	public function test_missing_blog_id_check_recovers_in_the_same_request(): void {
		add_filter( 'pre_option_jetpack_options', '__return_empty_array' );
		$this->assertFalse( $this->sut->request_scripts() );

		remove_filter( 'pre_option_jetpack_options', '__return_empty_array' );
		$this->mock_jetpack_blog_id( 12345 );

		$this->assertTrue( $this->sut->request_scripts(), 'The next check must see the newly available Jetpack blog ID.' );
	}

	/**
	 * @testdox The missing-blog-ID log is emitted again after the hourly throttle is cleared.
	 */
	public function test_missing_blog_id_log_recovers_after_throttle_expiry(): void {
		$logging_spy = $this->spy_on_controller_logging();
		add_filter( 'pre_option_jetpack_options', '__return_empty_array' );

		$this->assertFalse( $this->sut->request_scripts() );
		$this->assertFalse( $this->sut->request_scripts() );
		delete_transient( 'wc_fraud_protection_missing_blog_id_log' );
		$this->assertFalse( $this->sut->request_scripts() );

		$matching_logs = array_filter(
			$logging_spy->entries,
			function ( array $entry ): bool {
				return str_contains( $entry['message'], 'Jetpack blog ID not available' );
			}
		);
		$this->assertCount( 2, $matching_logs );
	}

	/**
	 * @testdox Invalid Jetpack blog IDs make the shared scripts unavailable.
	 *
	 * @dataProvider invalid_blog_id_provider
	 *
	 * @param mixed $blog_id Invalid Jetpack blog ID.
	 */
	public function test_invalid_blog_id_prevents_scripts( $blog_id ): void {
		$this->add_jetpack_option_filter(
			function ( $value, string $name ) use ( $blog_id ) {
				return 'id' === $name ? $blog_id : $value;
			}
		);

		$this->assertFalse( $this->sut->request_scripts() );
		$this->assertFalse( wp_script_is( 'wc-fraud-protection-blackbox-init', 'enqueued' ) );
	}

	/**
	 * Invalid Jetpack blog IDs.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function invalid_blog_id_provider(): array {
		return array(
			'zero'        => array( 0 ),
			'negative'    => array( -1 ),
			'non-numeric' => array( 'not-a-blog-id' ),
		);
	}

	/**
	 * @testdox request_scripts() declines excluded render contexts.
	 *
	 * @dataProvider excluded_render_context_provider
	 *
	 * @param callable $enter_context Puts the request into a non-purchase context.
	 */
	public function test_request_scripts_declines_excluded_render_contexts( callable $enter_context ): void {
		$this->mock_jetpack_blog_id( 12345 );
		$enter_context( $this );

		$this->assertFalse( $this->sut->request_scripts() );
		$this->assertFalse( wp_script_is( 'wc-fraud-protection-blackbox-init', 'enqueued' ) );
	}

	/**
	 * @testdox request_scripts() declines order confirmation pages without a pay form.
	 */
	public function test_request_scripts_declines_order_confirmation_page(): void {
		$this->mock_jetpack_blog_id( 12345 );
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );

		$this->assertFalse( $this->sut->request_scripts() );
		$this->assertFalse( wp_script_is( 'wc-fraud-protection-blackbox-init', 'enqueued' ) );
	}

	/**
	 * @testdox An anonymous preview query does not disable a real payment surface.
	 */
	public function test_anonymous_preview_query_does_not_disable_scripts(): void {
		$this->mock_jetpack_blog_id( 12345 );
		$GLOBALS['wp_query']->is_preview = true;
		wp_set_current_user( 0 );

		$this->assertTrue( $this->sut->request_scripts() );
	}

	/**
	 * @testdox A wp-json substring in an ordinary URL does not disable a real payment surface.
	 */
	public function test_rest_prefix_in_query_string_does_not_disable_scripts(): void {
		$this->mock_jetpack_blog_id( 12345 );
		$this->set_server_variables( array( 'REQUEST_URI' => '/checkout/?source=wp-json/' ) );

		$this->assertTrue( $this->sut->request_scripts() );
	}

	/**
	 * @testdox An order-received query value outside checkout does not disable a real form.
	 */
	public function test_order_received_query_value_outside_checkout_does_not_disable_scripts(): void {
		global $wp;

		$this->mock_jetpack_blog_id( 12345 );
		$wp->query_vars['order-received'] = '123';

		$this->assertFalse( is_order_received_page() );
		$this->assertTrue( $this->sut->request_scripts() );
	}

	/**
	 * Render contexts that must not load payment telemetry.
	 *
	 * @return array<string, array{0: callable}>
	 */
	public function excluded_render_context_provider(): array {
		return array(
			'site editor'         => array(
				function (): void {
					set_current_screen( 'site-editor' );
				},
			),
			'REST/SSR render'     => array(
				function (): void {
					add_filter( 'wp_is_rest_endpoint', '__return_true' );
				},
			),
			'editor post preview' => array(
				function ( self $test ): void {
					$test->enter_editor_preview();
				},
			),
			'customizer preview'  => array(
				function ( self $test ): void {
					$test->enter_customizer_preview();
				},
			),
		);
	}

	/**
	 * Put the request into a Customizer preview.
	 */
	private function enter_customizer_preview(): void {
		require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';

		$manager_class = new \ReflectionClass( \WP_Customize_Manager::class );
		$manager       = $manager_class->newInstanceWithoutConstructor();
		$previewing    = $manager_class->getProperty( 'previewing' );
		$previewing->setValue( $manager, true );

		$GLOBALS['wp_customize'] = $manager; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test enters the WordPress customizer state.
	}

	/**
	 * Put the request into an authorized post preview.
	 */
	private function enter_editor_preview(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		if ( 0 === get_queried_object_id() ) {
			$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );

			$GLOBALS['wp_query']->queried_object    = get_post( $page_id );
			$GLOBALS['wp_query']->queried_object_id = $page_id;
		}

		$GLOBALS['wp_query']->is_preview = true;
	}

	/**
	 * Restore the frontend render context.
	 */
	private function leave_excluded_render_context(): void {
		remove_filter( 'wp_is_rest_endpoint', '__return_true' );
		$GLOBALS['wp_query']->is_preview        = false;
		$GLOBALS['wp_query']->queried_object    = null;
		$GLOBALS['wp_query']->queried_object_id = 0;
		unset( $GLOBALS['wp_customize'] );
		wp_set_current_user( 0 );
		set_current_screen( 'front' );
	}

	/**
	 * Print the gateway script and its dependencies the way WordPress prints the page's scripts.
	 *
	 * @return string The printed script tags.
	 */
	private function print_gateway_script(): string {
		ob_start();
		wp_scripts()->do_items( array( self::GATEWAY_SCRIPT ) );

		return (string) ob_get_clean();
	}

	/**
	 * Register the gateway script with register_scripts_for(), enqueue it, and print it with the shared scripts.
	 *
	 * @return string The printed script tags.
	 */
	private function print_shared_scripts_with_gateway_script(): string {
		$this->mock_jetpack_blog_id( 42 );
		wp_register_script( self::GATEWAY_SCRIPT, 'https://example.test/checkout.js', array(), '1.0.0', true );
		$this->assertTrue( $this->sut->register_scripts_for( self::GATEWAY_SCRIPT ) );
		wp_enqueue_script( self::GATEWAY_SCRIPT );

		return $this->print_gateway_script();
	}

	/**
	 * Read attributes from the printed script tags.
	 *
	 * Older WordPress versions print a boolean attribute as `name="name"` on themes without HTML5
	 * script support, so that form is read as `true`, like a bare `name`.
	 *
	 * @param string   $output The printed script tags.
	 * @param string[] $names  Names of the attributes to read.
	 * @return array<string, array<int, string|true|null>> The values of the attributes, in the order of `$names`, keyed by tag ID.
	 */
	private function get_script_tag_attributes( string $output, array $names ): array {
		$processor  = new \WP_HTML_Tag_Processor( $output );
		$attributes = array();
		while ( $processor->next_tag( 'SCRIPT' ) ) {
			$attributes[ (string) $processor->get_attribute( 'id' ) ] = array_map(
				function ( string $name ) use ( $processor ) {
					$value = $processor->get_attribute( $name );
					return $name === $value ? true : $value;
				},
				$names
			);
		}

		return $attributes;
	}

	/**
	 * Add a Jetpack option filter and track it for cleanup.
	 *
	 * @param callable $filter Filter callback.
	 */
	private function add_jetpack_option_filter( callable $filter ): void {
		add_filter( 'jetpack_options', $filter, 10, 2 );
		$this->jetpack_option_filters[] = $filter;
	}
}
