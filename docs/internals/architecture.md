# Architecture

This reference describes how the plugin's code is organized, how it starts, how its components get their dependencies, and every WordPress, WooCommerce and third-party hook it uses. For the reasoning behind the design, read [chapter 3 of the tutorial](../tutorial/03-fraud-protection.md) first.

WordPress hooks link to the WordPress developer reference. WooCommerce hooks link to WooCommerce's documentation where it describes them; the others have no stable page, so look them up by name in the [WooCommerce codebase](https://github.com/woocommerce/woocommerce/tree/trunk/plugins/woocommerce).

## Contents

- [Source layout](#source-layout)
- [Startup sequence](#startup-sequence)
- [Kill switches and copies](#kill-switches-and-copies)
- [Components and dependency injection](#components-and-dependency-injection)
- [Registration timing](#registration-timing)
- [Hook map](#hook-map)
- [Public and internal code](#public-and-internal-code)

## Source layout

```text
woocommerce-fraud-protection/
├── woocommerce-fraud-protection.php         Main plugin file (kill switches, copy detection)
├── woocommerce-fraud-protection-loader.php  MU-plugin loader for managed installations
├── src/
│   ├── FraudProtection/                     Public API (Automattic\WooCommerce\FraudProtection)
│   │   └── Schemas/                         Public value objects and enums
│   └── Internal/FraudProtectionPlugin/      Internal code
│       ├── Protectors/                      WooCommerce flows: checkouts, pay for order, add payment method
│       ├── Trackers/                        Cart, checkout, order and payment-method events
│       ├── Compat/                          Gateway and extension compatibility layers
│       ├── Rules/                           Merchant rules: storage, evaluation, management, REST
│       ├── Sessions/                        Attempts log, identity cookie, data collection, REST
│       ├── Settings/                        Settings page, automatic protection, REST, telemetry
│       ├── Database/                        Schema installation and upgrades
│       ├── CLI/                             WP-CLI commands
│       ├── Logging/                         Logger and platform-log sanitizer
│       ├── Notes/                           WooCommerce Inbox notes
│       └── Schemas/                         Internal DTOs and enums
├── assets/                                  Browser scripts and styles served as-is
├── client/                                  React + TypeScript settings app, built into build/
├── examples/                                Reference integrations exercised by the tests
├── tests/php/, tests/js/                    PHPUnit and Jest tests
└── docs/                                    This documentation
```

Composer maps `Automattic\WooCommerce\` to `src/`, so classes load on first use.

## Startup sequence

```mermaid
flowchart TD
    A["WordPress loads<br/>woocommerce-fraud-protection.php"] --> B{"PHP >= 8.1,<br/>not disabled,<br/>no other copy?"}
    B -- no --> Stop["return (plugin stays off)"]
    B -- yes --> C["PluginInitializer::run()"]
    C --> C1["define WC_FRAUD_PROTECTION_VERSION<br/>and WC_FRAUD_PROTECTION_PLUGIN_FILE"]
    C --> C2["force off WooCommerce Core's<br/>fraud protection feature"]
    C --> C3["hook woocommerce_loaded"]
    C -.->|MU copy only| L["back in the MU-plugin loader:<br/>plugins_url filter, WC_FRAUD_PROTECTION_MANAGED_INSTALL,<br/>hook init (0) to load translations"]
    C3 --> D["handle_woocommerce_loaded()"]
    D --> D1{"WooCommerce >= 9.8<br/>and vendor/autoload.php?"}
    D1 -- no --> Bail["error_log (once a day per reason)<br/>and stop"]
    D1 -- yes --> E["require autoloader"]
    E --> F["managed install:<br/>ManagedTranslationUpdater"]
    E --> G["WP-CLI: FraudProtectionCommands"]
    E --> H["FraudProtectionController::register()"]
    H --> H1["register_compat_layers():<br/>GatewayPaymentData, GatewayRequestVerifier,<br/>compatibility layers"]
    H --> H2["hook init → handle_init()"]
    H2 --> I["schema, pruner, SessionVerifier,<br/>protectors, trackers, telemetry,<br/>identity manager, notes"]
    I --> J{"merchant-facing<br/>features enabled?"}
    J -- yes --> K["settings page, settings assets,<br/>REST controllers"]
```

Notes:

- `PluginInitializer` disables WooCommerce Core's own `fraud_protection` feature at priority 999. Core has its own implementation of the same idea, and running both would cause session and script conflicts.
- The WooCommerce version check is enforced at runtime because an MU-plugin bypasses WordPress's [`Requires Plugins`](https://developer.wordpress.org/plugins/plugin-basics/header-requirements/) header.
- `FraudProtectionController::feature_is_enabled()` always returns `true`. It's kept as the single feature gate at the start of `register()`; components must not repeat it.

## Kill switches and copies

`woocommerce-fraud-protection.php` must stay parseable on PHP 7.4 and 8.0, because it runs before the version check. It returns early when:

- PHP is older than 8.1;
- the constant `WC_FRAUD_PROTECTION_DISABLED` is `true`;
- `WC_FRAUD_PROTECTION_VERSION` is already defined (another copy is running);
- it's the MU-plugin copy and another active copy exists. The MU copy always yields to a distinct copy; an active regular plugin entry that resolves to the MU copy's own file isn't another copy, so the MU copy starts.

`woocommerce-fraud-protection-loader.php` is the MU-plugin loader for managed installations. It requires the main file from `mu-plugins/woocommerce-fraud-protection/`, and only when the MU copy actually started, it fixes asset URLs for the symlinked location and defines `WC_FRAUD_PROTECTION_MANAGED_INSTALL`. A managed install loads translations from `WP_LANG_DIR/woocommerce-fraud-protection/` and keeps them current with `ManagedTranslationUpdater`.

CI lints the two entry files and runs the PHP version kill-switch scenario on PHP 7.4 and 8.0 (`php-lint-test.yml`). The other smoke scenarios under `tests/php/smoke/` run on PHP 8.1.

## Components and dependency injection

Every component is resolved from the WooCommerce container, [`wc_get_container()`](https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_container). The container is WooCommerce's own: it autowires classes in the `Automattic\WooCommerce\` namespace, and the plugin's classes live there.

The pattern every component follows:

```php
class MyComponent {
	private SessionVerifier $session_verifier;

	/**
	 * @internal
	 */
	final public function init( SessionVerifier $session_verifier ): void {
		$this->session_verifier = $session_verifier;
	}

	public function register(): void {
		add_action( 'some_hook', array( $this, 'handle_some_hook' ) );
	}

	/**
	 * @internal
	 */
	public function handle_some_hook(): void {
		// ...
	}
}
```

- The container calls `init()` with the resolved dependencies. Constructors take no required parameters.
- Resolved instances are shared: `wc_get_container()->get( X::class )` returns the same instance every time. This is how, for example, `GatewayRequestVerifier` keeps the reference readers that gateways registered.
- `FraudProtectionController` owns registration. A new component is added to `register_compat_layers()` or `handle_init()`, not registered by itself.
- WP-CLI commands register from `PluginInitializer`, outside the controller, and only when WP-CLI runs. `FraudProtectionCommands` adds them on WP-CLI's `after_wp_load` hook. The data commands, `payment-attempts list`, `get` and `delete` and the `custom-rules` commands, are implemented in `PaymentAttemptsCommands` and `CustomRulesCommands` with the shared `CommandOutput`, and are added only when the merchant-facing features are enabled. `payment-attempts prune` is always added.
- `FraudProtectionController::log()` is a static facade over `FraudProtectionLogger`. It works once the controller has been resolved, which happens at `woocommerce_loaded`.

## Registration timing

| When | What registers | Why |
|------|----------------|-----|
| Plugin file load | Kill switches, Core feature filter, `woocommerce_loaded` hook; on a managed install, the loader's `plugins_url` filter and managed translation loading | Before anything else, and without autoloading |
| `woocommerce_loaded` | Compatibility layers, `GatewayPaymentData` and `GatewayRequestVerifier`, managed translation updates, and the WP-CLI `after_wp_load` callback that adds the commands | Gateways fire some hooks before [`init`](https://developer.wordpress.org/reference/hooks/init/); WooCommerce's container is ready. The two gateway services hook the released filters for the layers that register through them, so they keep the position on those filters that the layers' own callbacks had. |
| `init` (default priority) | Everything else | Matches when WooCommerce initializes the session, cart and gateways |

Managed translations load on `init` at priority 0, so they're ready before any string is used.

Two consequences:

- **Gateway instances don't exist at registration time.** [`WC()->payment_gateways()`](https://woocommerce.github.io/code-reference/classes/WooCommerce.html#method_payment_gateways) initializes them later. Anything that asks a gateway about itself, such as `GatewayNativeSupport::declared()`, must run inside a hook callback.
- **Hook priorities are intentional.** For example, `ShortcodeCheckoutProtector` registers its verifier from `woocommerce_before_checkout_process`, which only `WC_Checkout::process_checkout()` fires, so it attaches only during a real checkout and not when other code fires the validation hooks to check the form. The verifier runs at `PHP_INT_MAX` so it sees every other validator's errors. Follow the nearest existing component when adding a hook.

## Hook map

Every hook the plugin attaches to, grouped by purpose, then the hooks it fires. Priority is 10 unless stated.

### Bootstrap

| Hook | Type | Component | Purpose |
|------|------|-----------|---------|
| `woocommerce_feature_fraud_protection_enabled` (999) | filter | `PluginInitializer` | Turn off WooCommerce Core's built-in feature |
| `woocommerce_loaded` | action | `PluginInitializer` | Start the plugin |
| [`init`](https://developer.wordpress.org/reference/hooks/init/) | action | `FraudProtectionController` | Register first-party components |
| `init` (0) | action | `PluginInitializer`, from the MU-plugin loader | Load managed translations |
| `init` | action | `KustomCompat` | Add the session ID that a Kustom attempt sent to the Store API cart data, when Kustom is active |
| [`plugins_url`](https://developer.wordpress.org/reference/hooks/plugins_url/) (0) | filter | MU-plugin loader | Fix asset URLs on managed installations |
| `after_wp_load` | WP-CLI hook | `FraudProtectionCommands` | Add the WP-CLI commands, when WP-CLI runs |

### Verification and enforcement

| Hook | Type | Component | Purpose |
|------|------|-----------|---------|
| `woocommerce_store_api_checkout_update_order_from_request` (5) | action | `KustomCompat` | Replace a session ID that an earlier Kustom attempt sent with `not_ready` |
| `woocommerce_store_api_checkout_update_order_from_request` | action | `BlocksCheckoutProtector` | Keep the Store API request data for this request |
| `woocommerce_store_api_checkout_order_processed` (5) | action | `KustomCompat` | Record the session ID of a Kustom order as sent |
| `woocommerce_store_api_checkout_order_processed` | action | `BlocksCheckoutProtector` | Verify an order or cart that needs payment; throw `RouteException` on a block |
| `woocommerce_before_checkout_process` | action | `ShortcodeCheckoutProtector` | Attach the validator for this checkout |
| `woocommerce_checkout_process` | action | `ShortcodeCheckoutProtector` | Log validation that runs outside `WC_Checkout::process_checkout()`, which isn't verified |
| `woocommerce_after_checkout_validation` (`PHP_INT_MAX`) | action | `ShortcodeCheckoutProtector` | Verify a cart that needs payment; add a [`WP_Error`](https://developer.wordpress.org/reference/classes/wp_error/) on a block |
| `woocommerce_before_pay_action` | action | `PayForOrderProtector` | Verify; add an error notice on a block |
| `woocommerce_add_payment_method_form_is_valid` | filter | `AddPaymentMethodProtector` | Verify; return `false` on a block |
| `woocommerce_checkout_order_created` | action | `SessionVerifier` | Copy the session ID to the new classic-checkout order |
| `woocommerce_fraud_protection_skip_session_verify` | filter | `GatewayRequestVerifier`, `WcposCompat` | Supply a decision kept from an earlier request, for gateways and the compatibility layers, or the POS decision |
| `woocommerce_fraud_protection_skip_session_verify` (20) | filter | `DuplicateCheckoutSubmissions` | Give a block or classic checkout submission that arrives twice the decision of its first verification |
| `woocommerce_fraud_protection_resolved_payment_data` | filter | `GatewayPaymentData` | Resolve the payment instrument with the gateways' resolvers, or the compatibility layers' |

### Script loading

| Hook | Type | Component | Purpose |
|------|------|-----------|---------|
| `woocommerce_blocks_enqueue_checkout_block_scripts_before` | action | `BlocksCheckoutProtector` | Load `blocks-checkout.js` |
| `woocommerce_checkout_before_order_review`, `woocommerce_checkout_order_review` | action | `ShortcodeCheckoutProtector` | Load `shortcode-checkout.js`; the second covers templates that fire only it |
| `before_woocommerce_pay_form` | action | `PayForOrderProtector` | Load `pay-for-order.js` |
| `woocommerce_add_payment_method_form_bottom` | action | `AddPaymentMethodProtector` | Load `add-payment-method.js` |
| `woocommerce_add_payment_method_form_bottom` (20) | action | `StripeSetupIntentCompat`, `WooPaymentsSetupIntentCompat` | Load `stripe-add-payment-method.js` or `woopayments-add-payment-method.js` |
| [`wp_enqueue_scripts`](https://developer.wordpress.org/reference/hooks/wp_enqueue_scripts/) (`PHP_INT_MAX`) | action | `ExpressCheckoutScriptCompat` | Load `express-checkout.js` where express buttons are enqueued |
| `kco_wc_before_snippet` | action | `KustomCompat` | Load `shortcode-checkout.js` on Kustom's embedded classic checkout |
| `woocommerce_blocks_enqueue_checkout_block_scripts_before` | action | `KustomCompat` | Load `kustom-blocks-checkout.js` when Kustom is available |
| [`print_scripts_array`](https://developer.wordpress.org/reference/hooks/print_scripts_array/) | filter | `BlackboxScriptHandler` | Leave out the shared scripts that `register_scripts_for()` registered, on pages that must not load them; added by the first `register_scripts_for()` call that succeeds |
| [`wp_script_attributes`](https://developer.wordpress.org/reference/hooks/wp_script_attributes/), [`wp_inline_script_attributes`](https://developer.wordpress.org/reference/hooks/wp_inline_script_attributes/) | filter | `BlackboxScriptHandler` | Add the optimization opt-out attributes for WP Rocket and NitroPack, or the ones filtered through `woocommerce_fraud_protection_script_attributes`, to the shared script tags; added only in requests that register the shared scripts (see [Browser scripts](browser-scripts.md#caching-and-optimization-plugins)) |
| `woocommerce_paypal_payments_{single_product,cart,checkout,payorder,minicart}_button_render` | action | `PayPalScriptCompat` | Load `paypal-express.js` where PayPal Payments renders its buttons |
| `woocommerce_before_mini_cart`; `woocommerce_widget_cart_is_hidden` (20, filter) | action, filter | `PayPalScriptCompat` | Load `paypal-express.js` for a mini-cart that can show PayPal's button |
| `woocommerce_blocks_enqueue_checkout_block_scripts_before` (20), `woocommerce_blocks_enqueue_cart_block_scripts_before` (20) | action | `PayPalScriptCompat` | Load `paypal-express.js` on the Checkout and Cart blocks, and `blocks-checkout.js` on the Cart block |
| `woocommerce_checkout_before_order_review`, `before_woocommerce_pay_form`, `woocommerce_add_payment_method_form_bottom`, `woocommerce_subscriptions_change_payment_after_submit` (all 20) | action | `PayPalScriptCompat` | Load `paypal-express.js` when PayPal's script for that form is enqueued; a check that runs before `wp_enqueue_scripts` is repeated on it at `PHP_INT_MAX` |
| `wp_enqueue_scripts` (`PHP_INT_MAX`) | action | `PayPalScriptCompat` | Load `paypal-express.js` where PayPal's SDK v6 scripts are enqueued |
| `woocommerce_subscriptions_change_payment_after_submit` | action | `SubscriptionsChangePaymentCompat` | Load `pay-for-order.js` on the change-payment-method form |

### Third-party flows

| Hook | Type | Component | Purpose |
|------|------|-----------|---------|
| `woocommerce_paypal_payments_create_order_request_started` | action | `PayPalCompat` | Verify the create-order request |
| `woocommerce_paypal_payments_paypal_order_created` | action | `PayPalCompat` | Keep the request's decision with the PayPal order ID |
| `woocommerce_paypal_payments_woocommerce_order_created_from_cart` | action | `PayPalCompat` | Store the session ID on the Pay Now order, through `GatewayRequestVerifier::store_session_id_on_order()` |
| `ppcp_request_args` | filter | `PayPalCompat` | Verify setup-token and vault-order requests to PayPal |
| [`http_response`](https://developer.wordpress.org/reference/hooks/http_response/) | filter | `PayPalCompat` | Keep a free trial's setup-token decision with the setup token, and move it to the payment token that PayPal returns for it |
| `wc_stripe_is_valid_create_and_confirm_setup_intent_captcha` | filter | `StripeSetupIntentCompat` | Verify the setup-intent request |
| `wcpay_create_and_confirm_setup_intention_request` | filter | `WooPaymentsSetupIntentCompat` | Verify the setup-intent request |
| `woocommerce_subscription_change_payment_method_via_pay_shortcode` | action | `SubscriptionsChangePaymentCompat` | Verify the change-payment-method form |

### Data collection

| Hook | Type | Component | Purpose |
|------|------|-----------|---------|
| `internal_woocommerce_cart_item_{added,updated,removed}_from_user_request` | action | `CartEventTracker` | Record cart changes made by the shopper |
| `woocommerce_cart_item_restored` | action | `CartEventTracker` | Record a restored item |
| [`template_redirect`](https://developer.wordpress.org/reference/hooks/template_redirect/) | action | `CartEventTracker`, `CheckoutEventTracker` | Record cart and checkout page loads |
| `woocommerce_checkout_update_order_review` | action | `CheckoutEventTracker` | Record classic checkout field updates |
| `woocommerce_store_api_checkout_update_customer_from_request` | action | `CheckoutEventTracker` | Record block checkout updates |
| `woocommerce_checkout_order_processed`, `woocommerce_store_api_checkout_order_processed` | action | `CheckoutEventTracker` | Record an order placed |
| `woocommerce_order_status_changed` | action | `CheckoutEventTracker` | Clear the events once the order is paid |
| `before_woocommerce_add_payment_method` | action | `PaymentMethodEventTracker` | Record an add-payment-method page load |
| `woocommerce_new_payment_token` | action | `PaymentMethodEventTracker` | Record a saved payment method |
| `woocommerce_set_cookie_options` | filter | `SessionIdentityManager` | Set `SameSite` on the identity cookie |

### Admin and maintenance

`FraudProtectionController` adds the settings-page, user-data and REST hooks only when the merchant-facing features are enabled.

| Hook | Type | Component | Purpose |
|------|------|-----------|---------|
| `woocommerce_get_settings_pages` | filter | `FraudProtectionController` | Add the Fraud prevention settings tab |
| [`admin_enqueue_scripts`](https://developer.wordpress.org/reference/hooks/admin_enqueue_scripts/) | action | `FraudProtectionController` | Load the settings app |
| `woocommerce_admin_get_user_data_fields` | filter | `FraudProtectionController` | Allow the plugin's per-user preferences |
| [`admin_init`](https://developer.wordpress.org/reference/hooks/admin_init/) | action | Notes | Add, update or retire Inbox notes |
| [`add_option_`](https://developer.wordpress.org/reference/hooks/add_option_option/), [`update_option_`](https://developer.wordpress.org/reference/hooks/update_option_option/), [`delete_option_`](https://developer.wordpress.org/reference/hooks/delete_option_option/) for the automatic-protection and merchant-facing options | action | `AutomaticProtectionEnabledNote` | Keep the Inbox note in step with the settings |
| `woocommerce_rest_api_get_rest_namespaces` | filter | REST controllers (through WooCommerce's `RestApiControllerBase`) | Register the plugin's REST routes |
| `woocommerce_tracker_data`, `woocommerce_tracks_event_properties` | filter | `SettingsTelemetry` | Add settings state, outcome counts and rule counts to WooCommerce usage tracking, and a view source to Tracks events |
| `wc_fraud_protection_prune_sessions` | Action Scheduler | `SessionEventPruner` | Delete old attempts log rows daily; an admin request schedules the recurring action when it's missing |
| `woocommerce_fraud_protection_managed_translation_update` | cron | `ManagedTranslationUpdater` | Update managed translations twice a day, on managed installations |

### Hooks the plugin fires

The plugin's own hooks are public API, documented in the [API reference](../api-reference.md#hooks):

| Hook | Type | Fired by |
|------|------|----------|
| [`woocommerce_fraud_protection_skip_session_verify`](../api-reference.md#woocommerce_fraud_protection_skip_session_verify) | filter | `SessionVerifier::verify_session()`, before it calls the service |
| [`woocommerce_fraud_protection_resolved_payment_data`](../api-reference.md#woocommerce_fraud_protection_resolved_payment_data) | filter | `PaymentDataResolver` |
| [`woocommerce_fraud_protection_automated_decision`](../api-reference.md#woocommerce_fraud_protection_automated_decision) | filter | `DecisionHandler` |
| [`woocommerce_fraud_protection_block_test_mode_payments`](../api-reference.md#woocommerce_fraud_protection_block_test_mode_payments) | filter | `DecisionHandler`, for a test mode payment that automatic blocking would block |
| [`woocommerce_fraud_protection_rule_applied`](../api-reference.md#woocommerce_fraud_protection_rule_applied) | action | `DecisionHandler` |
| [`woocommerce_fraud_protection_register_native_integrations`](../api-reference.md#woocommerce_fraud_protection_register_native_integrations) | action | `ExtensionNativeSupport`, once per request, the first time a declaration is looked up after `init` |
| [`woocommerce_fraud_protection_script_attributes`](../api-reference.md#woocommerce_fraud_protection_script_attributes) | filter | `BlackboxScriptHandler`, for each shared script tag |

It also applies two filters of other plugins, to read their answer: `ShortcodeCheckoutProtector` runs each validation error through WooCommerce's `woocommerce_add_error`, as `wc_add_notice()` does, to know whether the checkout will stop; and `WooPaymentsPaymentDataCompat` applies WooPayments' `wcpay_is_woopay_store_api_request` to tell a WooPay request.

## Public and internal code

- **Public API**: `src/FraudProtection/`, namespace `Automattic\WooCommerce\FraudProtection\`. Covered by the [API reference](../api-reference.md). Released public hooks, classes and browser methods must stay compatible, deprecated ones included: `LearningModeContext` stays, although nothing uses it.
- **Internal code**: `src/Internal/FraudProtectionPlugin/`, namespace `Automattic\WooCommerce\Internal\FraudProtectionPlugin\`. No compatibility promise. New classes go here by default.

Some public classes depend on internal ones (for example, `SessionVerifier` uses `ApiClient`). The public contract is the public class's methods and documented behavior, not its collaborators.
