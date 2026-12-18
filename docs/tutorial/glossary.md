# Glossary

Terms used across the documentation, grouped by area. Each entry links to where the term is explained in depth when there is such a place.

## Contents

- [WordPress and WooCommerce](#wordpress-and-woocommerce)
- [Payments](#payments)
- [Fraud Protection](#fraud-protection)

## WordPress and WooCommerce

| Term | Meaning |
|------|---------|
| **Action** | A hook that announces a moment: [`do_action()`](https://developer.wordpress.org/reference/functions/do_action/) fires it, [`add_action()`](https://developer.wordpress.org/reference/functions/add_action/) attaches to it. |
| **Filter** | A hook that lets callbacks change a value: [`apply_filters()`](https://developer.wordpress.org/reference/functions/apply_filters/) fires it, [`add_filter()`](https://developer.wordpress.org/reference/functions/add_filter/) attaches to it. |
| **Priority** | The order in which callbacks attached to the same hook run. Lower runs first; the default is 10. |
| **Must-use plugin (MU-plugin)** | A plugin in `wp-content/mu-plugins/` that always loads and skips WordPress's plugin header checks. |
| **Nonce** | A short-lived WordPress token that protects a form or request against cross-site request forgery. Not authentication. Not the same as a payment nonce. |
| **Classic checkout** | The checkout rendered by the [`[woocommerce_checkout]`](https://woocommerce.com/document/woocommerce-shortcodes/) shortcode, posted to `?wc-ajax=checkout`. See [chapter 1](01-woocommerce-checkout.md#the-classic-checkout-step-by-step). |
| **Block checkout** | The checkout rendered by the `woocommerce/checkout` block, posted to the Store API. See [chapter 1](01-woocommerce-checkout.md#the-block-checkout-step-by-step). |
| **Shortcode checkout** | Same as classic checkout. The plugin's code uses this name. |
| **Store API** | WooCommerce's public REST API for the storefront, under [`/wp-json/wc/store/v1/`](https://developer.woocommerce.com/docs/apis/store-api/). The block checkout and cart use it. |
| **Extension data (`extensions`)** | Extra data that extensions attach to a Store API request, under their own namespace. |
| **Cart-Token** | A signed token that identifies a Store API session without a cookie. |
| **WooCommerce session** | Server-side storage for one shopper ([`WC()->session`](https://woocommerce.github.io/code-reference/classes/WC-Session-Handler.html)), tied to a cookie or Cart-Token. Not the fraud-detection session. |
| **Pay for order** | The page that pays an existing unpaid order: `/checkout/order-pay/{id}/`. See [chapter 1](01-woocommerce-checkout.md#pay-for-order). |
| **Add payment method** | The My Account page where a customer saves a payment method without buying. See [chapter 1](01-woocommerce-checkout.md#add-payment-method-and-saved-cards). |
| **Draft order** | An order with status `checkout-draft`, created by the block checkout before payment. |
| **HPOS** | High-Performance Order Storage: orders in custom tables instead of posts. Use the order CRUD API. |
| **Payment token** | A saved payment method in WooCommerce ([`WC_Payment_Token_CC`](https://woocommerce.github.io/code-reference/classes/WC-Payment-Token-CC.html) and others), owned by a customer and a gateway. |
| **WooCommerce container** | WooCommerce's dependency-injection container, [`wc_get_container()`](https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_container). The plugin resolves its classes from it. |
| **Action Scheduler** | WooCommerce's job queue for background tasks. |

## Payments

| Term | Meaning |
|------|---------|
| **Payment gateway** | A WooCommerce class ([`WC_Payment_Gateway`](https://woocommerce.github.io/code-reference/classes/WC-Payment-Gateway.html)) that takes payment through a payment provider. See [chapter 2](02-payment-gateways.md). |
| **Payment provider (processor)** | The company that moves the money: Stripe, PayPal, Square, WooPayments (built on Stripe). |
| **Acquirer** | The merchant's bank, which accepts card payments on the merchant's behalf. |
| **Issuer** | The cardholder's bank, which approves or declines a payment. |
| **Card network** | Visa, Mastercard, American Express and others, which route payments between acquirers and issuers. |
| **Authorization** | The issuer's approval to take an amount. It reserves the funds. |
| **Capture** | Taking the authorized funds. Can happen with the authorization, or later. |
| **Void** | Cancelling an authorization before capture. |
| **Refund** | Returning captured funds. |
| **Decline** | The issuer refusing a payment. |
| **Chargeback (dispute)** | The cardholder asking the issuer to reverse a payment. The merchant can contest it. |
| **Card testing** | Fraudsters trying many stolen card numbers with small payments, or by saving cards, to find the ones that work. |
| **Tokenization** | Replacing card details with a token from the provider, so the store never handles card numbers. |
| **Hosted fields** | Card inputs served from the provider's domain inside an iframe. They keep the store's pages out of most PCI DSS scope. |
| **PCI DSS** | The card industry's security standard for handling card data. |
| **Payment method (Stripe)** | A Stripe object (`pm_...`) describing a card or other instrument. |
| **Payment intent** | A Stripe object (`pi_...`) that tracks one payment through authentication, authorization and capture. See [chapter 2](02-payment-gateways.md#intents). |
| **Setup intent** | A Stripe object (`seti_...`) that saves a payment method for later without charging it. Confirming it can contact the issuer. |
| **Client secret** | A value that lets the browser confirm a specific intent with the provider's script. |
| **Confirmation** | The step that sends an intent to the network. It can run in the browser or on the server. |
| **3-D Secure (3DS)** | A cardholder authentication step run by the issuer, often a bank app or code challenge. |
| **SCA** | Strong Customer Authentication: the European rule that requires 3-D Secure for many online payments. |
| **Liability shift** | When 3-D Secure succeeds, fraud chargeback liability moves from the merchant to the issuer. |
| **Payment nonce** | A single-use token from a provider's browser SDK (Square, Braintree) that stands for the card. Not a WordPress nonce. |
| **BIN** | Bank Identification Number: the first six or eight digits of a card, identifying the issuer. |
| **Last4** | The last four digits of a card number, safe to display. |
| **Fingerprint** | A provider-generated value that is the same for the same card number, across tokens. |
| **Express checkout** | Wallet buttons (Apple Pay, Google Pay, PayPal, Link) that skip the checkout form. See [chapter 2](02-payment-gateways.md#express-checkouts). |
| **Embedded checkout** | A checkout that a gateway renders in an iframe in place of the checkout form, such as Kustom's. The order is placed from the iframe, or by the gateway's servers. See [chapter 2](02-payment-gateways.md#kustom). |
| **Wallet** | An app that stores payment methods and shares them with a store at checkout: Apple Pay, Google Pay, PayPal. |
| **Redirect gateway** | A gateway that sends the shopper to the provider's site to pay, then back to the store. |
| **Webhook** | A server-to-server notification from the provider, such as "payment succeeded". It runs without the shopper's session. |
| **Merchant identifier** | The merchant's account ID at the provider, such as a Stripe account ID. |
| **Live and test mode** | Whether the gateway uses real money or the provider's sandbox. |
| **Renewal** | A scheduled subscription payment, charged without the shopper present. |

## Fraud Protection

| Term | Meaning |
|------|---------|
| **Blackbox** | The fraud-detection service the plugin uses. Its browser SDK collects telemetry; its API returns decisions. |
| **SDK** | The service's browser script, `v.js`, loaded with the handle `wc-fraud-protection-blackbox`. |
| **Shared scripts** | The SDK and `blackbox-init.js` (handles `wc-fraud-protection-blackbox` and `wc-fraud-protection-blackbox-init`), which every payment surface loads before its own script. A gateway's own script can depend on them through `BlackboxScriptHandler::register_scripts_for()`. See [Browser scripts](../internals/browser-scripts.md#script-handles-and-dependencies). |
| **Browser API (`window.wcFraudProtection`)** | The object that `blackbox-init.js` sets up. A payment surface calls `takeSessionId()` for the session ID of one attempt, or `prepareSessionId()`, then `takePreparedSessionId()` or `addSessionIdToExtensions()`, when it must add the ID synchronously. See the [API reference](../api-reference.md#windowwcfraudprotection). |
| **Session (fraud-detection)** | The service's description of one browser, identified by a session ID. Different from the WooCommerce session. |
| **Session ID** | The identifier of a fraud-detection session. Used for one payment attempt. See [chapter 3](03-fraud-protection.md#one-session-id-per-attempt). |
| **Missing session ID reason** | What a request carries instead of a session ID when it has none, sent with the verification: `timeout`, `sdk_error`, `sdk_unavailable`, `not_ready` or `reused` from the browser, or `not_submitted` or `unknown` set by the server. See [Browser scripts](../internals/browser-scripts.md#missing-session-id-reasons). |
| **Prepared session ID** | A session ID that the browser keeps ready, after `prepareSessionId()`, for code that must add it synchronously, such as an express button's request builder. `takePreparedSessionId()` and `addSessionIdToExtensions()` hand it out. See [Browser scripts](../internals/browser-scripts.md#the-prepared-slot). |
| **Hand-over** | A former browser mechanism that let the next request of the same attempt send a session ID that an earlier PayPal request already sent, so the checkout could reuse that request's decision. Removed in [#217](https://github.com/woocommerce/woocommerce-fraud-protection/pull/217): PayPal decisions are now reused through a reference. [Chapter 5](05-reviewing-changes.md#a-hand-over-taken-by-the-wrong-payment-195) tells its story. |
| **Identity (`wfp_id`)** | A first-party cookie with a random identity value, lasting for the browser session. The SDK receives it when it's configured. |
| **Payment attempt** | One try at paying or saving a payment method. It can span several requests. |
| **Payment surface** | A page where an attempt can start: checkout, cart, product page, Pay for order, Add payment method, and WooCommerce Subscriptions' change payment method form. |
| **Submission** | The WooCommerce request that completes an attempt on a standard flow: the checkout or Pay for order submission, or the post of the Add payment method or change payment method form. |
| **Verification** | The server-side call that sends a session ID and context to the service and gets a decision. |
| **Source** | The string naming the flow that asked for a verification, such as `blocks_checkout`. |
| **Decision** | A `FraudDecision`. `Allow` and `Block` are actionable; anything else is treated as `Allow`. |
| **Fail open** | Allowing the attempt when something goes wrong, so a failure of the check doesn't stop the payment by itself. Merchant rules still apply. The one exception is a verification that the service rejects with HTTP 413, which becomes a `Block`. Like any `Block` from the service, it's enforced only when automatic blocking is on, and a matching merchant rule or the `woocommerce_fraud_protection_automated_decision` filter can override it. The sessions log records it with the `request_rejected` trigger when no merchant rule matched, and with `allow_rule` or `block_rule` when one did. A rejected payment that the test mode exemption allows is recorded with the `test_mode` trigger instead of `request_rejected`. |
| **Protector** | A plugin class that verifies one WooCommerce flow and enforces the decision. |
| **Compatibility layer** | A plugin class that does the same for one gateway's or extension's own flow. It stands aside when the gateway or extension declares the matching native integration. See [chapter 4](04-gateway-specific-flows.md#the-compatibility-layers). |
| **Native integration** | A gateway or extension that protects its own flows with the public API and declares it, so the matching compatibility layer stands aside. `wp wc fraud-protection native-integrations list` lists the declarations. See [chapter 4](04-gateway-specific-flows.md#native-integrations) and the [integration guide](../integration-guide.md). |
| **Feature (`FraudProtectionFeature`)** | A string a gateway declares in [`$supports`](https://woocommerce.github.io/code-reference/classes/WC-Payment-Gateway.html#property_supports), such as `fraud_protection_checkout`. See the [API reference](../api-reference.md#fraudprotectionfeature). |
| **Integration (`FraudProtectionIntegration`)** | A string another extension registers under its plugin slug with `NativeIntegrationRegistry`, from the `woocommerce_fraud_protection_register_native_integrations` action, such as `change_payment_method`. |
| **`GatewayPaymentData`** | The public service that runs a gateway's payment data resolver for that gateway's attempts only. The plugin's payment-data layers for Stripe, WooPayments, PayPal Payments and Square register their resolvers with it too. See the [API reference](../api-reference.md#gatewaypaymentdata). |
| **Payment data resolver** | A callback that describes the payment instrument of an attempt as a `PaymentMethodData`, such as the card's brand and last four digits. See [chapter 4](04-gateway-specific-flows.md#payment-data-resolvers). |
| **`GatewayRequestVerifier`** | The public service that verifies a gateway's own requests, such as creating an order at the provider, and keeps their decisions for reuse. The plugin's PayPal Payments, Stripe and WooPayments layers use it too. See the [API reference](../api-reference.md#gatewayrequestverifier). |
| **Gateway ID pattern** | A gateway ID that ends with `*`, such as `ppcp-*`, which matches every gateway whose ID starts with the text before it. Resolvers and reference readers can be registered for one. See the [API reference](../api-reference.md#gateway-id-patterns). |
| **Supplied decision** | A decision returned through `woocommerce_fraud_protection_skip_session_verify`, which skips the service call. Decision reuse supplies its decisions this way. A merchant rule that matches the request still replaces it, unless it was created with `$apply_merchant_rules` set to `false`. |
| **Decision reuse** | Applying the decision of a gateway's earlier request to the submission that completes the same attempt, once, through `GatewayRequestVerifier`. The cart items must not have changed since the request was verified. |
| **Reference** | A value the gateway's server created in a verified request, such as the ID of the PayPal order, used to recognize the submission that completes it. |
| **Kept decision** | A decision that `GatewayRequestVerifier` keeps in the WooCommerce session with a reference, for the submission that completes the attempt. Each gateway, or gateway ID pattern, has one at a time: a new one replaces it. |
| **Reference reader** | A callback registered with `GatewayRequestVerifier::register_reference_reader()` that reads the reference a submission carries. |
| **Automatic blocking (automatic protection)** | The merchant setting that enforces the service's block decisions. It's on by default. The admin calls it *Automatic blocking*; the code, its option and its WP-CLI command call it automatic protection. |
| **Merchant rule** | A merchant's allow or block rule for an email or IP address. Takes priority over the service's decision and over supplied decisions, except a supplied decision created with `$apply_merchant_rules` set to `false`. The admin and WP-CLI call them *custom rules*. |
| **Attempts log** | The sessions table and the list built from it, which the admin calls *Payment activity* and the `wp wc fraud-protection payment-attempts` commands read. |
| **Trigger** | What decided a recorded attempt: `blackbox`, `verify_error`, `request_rejected`, `allow_rule`, `block_rule` or `test_mode`. |
| **Platform log forwarding** | Sending a sanitized copy of a log entry to the PHP error log for central monitoring. See [Admin and operations](../internals/admin-and-operations.md#forwarding-to-the-platform-log). |
