# Compatibility layers

This reference lists each class under `src/Internal/FraudProtectionPlugin/Compat/`: the extension it supports, the hooks it uses, the gateways it matches, and when it stands aside for a native integration. [Chapter 4 of the tutorial](../tutorial/04-gateway-specific-flows.md) explains why each one exists.

WordPress hooks link to the WordPress developer reference. WooCommerce hooks link to WooCommerce's documentation where it describes them; the others have no stable page, so look them up by name in the [WooCommerce codebase](https://github.com/woocommerce/woocommerce/tree/trunk/plugins/woocommerce).

## Contents

- [Rules for every layer](#rules-for-every-layer)
- [Native support checks](#native-support-checks)
- [Gateway API services](#gateway-api-services)
- [Verification sources](#verification-sources)
- [Layer reference](#layer-reference)
- [Adding or changing a layer](#adding-or-changing-a-layer)

## Rules for every layer

- **Stand aside for native integrations.** Ask `GatewayNativeSupport` or `ExtensionNativeSupport` inside each hook callback, never at registration time, and do nothing when the matching feature is declared. For a resolver or reference reader registered with features, the service makes that check.
- **Leave other gateways alone.** A filter callback returns its input unchanged when the gateway isn't one it handles. A resolver or reference reader runs only for the gateways its pattern matches.
- **Preserve on partial failure.** A payment-data resolver keeps every incoming field and adds only what it resolved.
- **Lean on the public API.** Layers are meant to move into the extensions they support, so prefer public classes over internal ones. Today's layers still use some internal pieces (`GatewayNativeSupport`, `ExtensionNativeSupport`, `FraudProtectionController::log()`, and the checkout protectors in `KustomCompat`). Layers built on `GatewayPaymentData` or `GatewayRequestVerifier` register through their internal `register_compatibility_resolver()` and `register_compatibility_reference_reader()` methods, so that a gateway's own registration replaces them whichever registers first. See [Gateway API services](#gateway-api-services).
- **Log under the plugin's source.** Use `FraudProtectionController::log()`, so the entry lands in the `woo-fraud-protection` log.
- **Treat third-party hook arguments as mixed.** Check types before using them.

## Native support checks

`GatewayNativeSupport::declared( $feature, ...$gateway_ids )`:

- returns `true` when any listed **registered** gateway's [`supports( $feature )`](https://woocommerce.github.io/code-reference/classes/WC-Payment-Gateway.html#method_supports) is `true`;
- skips unregistered IDs, so a layer can pass the current gateway first and the family's main gateway last (for example `stripe_sepa`, then `stripe`);
- returns `false`, and logs, when called before [`init`](https://developer.wordpress.org/reference/hooks/init/);
- returns `false` on any error, which keeps the layer on.

`ExtensionNativeSupport::declared( $extension_slug, $integration )` checks for the integration under the slug among the extensions' registrations:

- the first call after [`init`](https://developer.wordpress.org/reference/hooks/init/) fires the `woocommerce_fraud_protection_register_native_integrations` action with a `NativeIntegrationRegistry`, and keeps what was registered for the rest of the request;
- before `init`, it declares nothing and doesn't fire the action, because plugins may still be adding their callbacks;
- a callback that throws stops the action: registrations made before it count, and the layers for the skipped ones stay on;
- `register()` calls made outside the action, or with an empty slug or integration, are ignored and logged.

`wp wc fraud-protection native-integrations list` prints both kinds of declarations.

## Gateway API services

The payment-data and request layers use the same services that gateways use natively, through internal methods:

- **`GatewayPaymentData::register_compatibility_resolver( $gateway_id, $resolver, ...$covering_gateway_ids )`.** `GatewayPaymentData` is the only class that hooks `woocommerce_fraud_protection_resolved_payment_data`, and it runs the resolvers of the gateways that match. It skips a layer's resolver when the gateway, or a covering gateway such as the family's main one, declares `fraud_protection_payment_data`, or when the extension registered its own resolver with `register_resolver()` for that gateway. A resolver that throws, or returns another gateway's data, is logged and forwarded, and the incoming data is kept.
- **`GatewayRequestVerifier::register_compatibility_reference_reader( $gateway_id, $features, $reader, ...$covering_gateway_ids )`.** The reader stands aside when every one of `$features` is declared by the gateway or a covering gateway, or when the extension registers its own reader for a matching pattern. A reader registered with no features never stands aside on a declaration, so it must check one itself.
- **`GatewayRequestVerifier::verify_compatibility_request()`.** Verifies a request whose body the gateway already decoded, such as PayPal Payments' JSON requests, which arrive without the JSON content type. It reads the session ID and the reason from the top level of that body.
- **`GatewayRequestVerifier::discard_kept_decision( $gateway_id )`.** Drops the kept decision of the gateways that the matching reader's pattern covers, for a layer whose other verifications replace it.
- **`GatewayRequestVerifier::register_compatibility_source_used_up_by_earlier_decisions( $source )`.** A kept decision from `$source` is used up by the submission that carries its reference even when an earlier skip-filter callback already decided that submission. The earlier callback's decision always stands.

A kept decision follows the public rules of [`GatewayRequestVerifier`](../api-reference.md#gatewayrequestverifier), whoever registered the reader: it's reused once, only while the cart items are the ones the request was verified with, and a merchant rule that matches the submission replaces it.

`GatewayPaymentData` and `GatewayRequestVerifier` register at `woocommerce_loaded`, with the layers, and hook their filters at priority 10, so their callbacks keep the position on the released filters that the layers' own callbacks had.

## Verification sources

Each verification passes a source string (32 characters at most). Sources appear in logs, in the sessions table, and in skip-filter callbacks, which use them to decide whether a kept decision applies.

| Source | Where |
|--------|-------|
| `blocks_checkout` | `BlocksCheckoutProtector` |
| `shortcode_checkout` | `ShortcodeCheckoutProtector` |
| `pay_for_order` | `PayForOrderProtector` |
| `add_payment_method` | `AddPaymentMethodProtector` |
| `stripe_setup_intent_creation` | `StripeSetupIntentCompat` |
| `wcpay_setup_intent_creation` | `WooPaymentsSetupIntentCompat` |
| `paypal_express_order_creation` | `PayPalCompat` (create-order) |
| `paypal_setup_token_creation` | `PayPalCompat` (setup token) |
| `paypal_vault_order_creation` | `PayPalCompat` (vault order) |
| `subscriptions_change_payment` | `SubscriptionsChangePaymentCompat` |
| Gateway-defined | `GatewayRequestVerifier::verify_request()` and `SessionVerifier::verify_session()` callers |

Older rows of the change-payment-method form can hold `subscriptions_change_payment_met`, the earlier `subscriptions_change_payment_method` source cut at 32 characters. Code that reads sessions by source must group it with `subscriptions_change_payment`.

## Layer reference

### StripePaymentDataCompat

| | |
|--|--|
| Extension | WooCommerce Stripe Gateway |
| Gateways | `stripe` and `stripe_*` |
| Registers | A resolver for `stripe` and `stripe_*`, covered by `stripe`, through `GatewayPaymentData` |
| Stands aside | Gateway (or `stripe`) declares `fraud_protection_payment_data`, or Stripe registers its own resolver |

Reads the posted Stripe payment method ID and fetches its details from the Stripe API through the gateway's own client. On the Add payment method form post, it resolves the payment method held by the posted setup intent, because that's the one Stripe saves. It reads the setup intent only in that request (while `woocommerce_add_payment_method_form_is_valid` is running): in the setup-intent AJAX request, a setup intent field can belong to an earlier intent.

The transaction mode is the Stripe plugin's global one (`WC_Stripe_Mode`), so the layer reports it only when the registered gateway with the attempt's ID belongs to the Stripe plugin: an instance of `WC_Stripe_Payment_Gateway` or `WC_Stripe_UPE_Payment_Method`. Another plugin's gateway can also have a `stripe_*` ID; its attempts get `unknown`, so the test mode exemption never lifts automatic blocking for them. `RegisteredGateway` looks the gateway up; the WooPayments and PayPal Payments layers use it the same way.

### WooPaymentsPaymentDataCompat

| | |
|--|--|
| Extension | WooPayments |
| Gateways | `woocommerce_payments` and `woocommerce_payments_*` |
| Registers | A resolver for `woocommerce_payments` and `woocommerce_payments_*`, covered by `woocommerce_payments`, through `GatewayPaymentData` |
| Stands aside | Gateway (or `woocommerce_payments`) declares `fraud_protection_payment_data`, or WooPayments registers its own resolver |

Resolves card and bank details through the WooPayments API. When WooPay is enabled, payment method IDs belong to the WooPay platform account and can't be read, so only the transaction mode and merchant identifier are resolved.

On the Add payment method form post, it resolves the payment method held by the posted setup intent (`wcpay-setup-intent`), because that's the one WooPayments saves, and the browser can change the posted payment method ID after the setup-intent request.

The transaction mode is WooPayments' global one (`WC_Payments::mode()`), so the layer reports it only when the registered gateway with the attempt's ID is an instance of `WC_Payment_Gateway_WCPay`, the class of the main gateway and of each payment method gateway. Another plugin's gateway with a `woocommerce_payments_*` ID gets `unknown`.

### SquarePaymentDataCompat

| | |
|--|--|
| Extension | WooCommerce Square |
| Gateways | `square_credit_card`, `square_cash_app_pay` |
| Registers | Resolvers for `square_credit_card` and `square_cash_app_pay`, covered by `square_credit_card`, through `GatewayPaymentData` |
| Stands aside | Gateway (or `square_credit_card`) declares `fraud_protection_payment_data`, or Square registers its own resolver |

Reads card details from Square's posted fields, and the location ID and transaction mode from Square's settings. No API call.

### PayPalPaymentDataCompat

| | |
|--|--|
| Extension | WooCommerce PayPal Payments |
| Gateways | `ppcp-*` |
| Registers | A resolver for `ppcp-*`, covered by `ppcp-gateway`, through `GatewayPaymentData` |
| Stands aside | Gateway (or `ppcp-gateway`) declares `fraud_protection_payment_data`, or PayPal Payments registers its own resolver |

Resolves the PayPal merchant identifier, the transaction mode, and saved wallet data, for the checkout submissions and for the create-order, vault-order and setup-token requests that `PayPalCompat` verifies.

The transaction mode is the plugin's global connection state (sandbox or production), so the layer reports it only when the class of the registered gateway with the attempt's ID is in the plugin's `WooCommerce\PayPalCommerce` namespace, as all its gateways are. Another plugin's gateway with a `ppcp-*` ID gets `unknown`.

### ExpressCheckoutScriptCompat

| | |
|--|--|
| Extension | WooPayments, Stripe, WooCommerce Square |
| Gateways | `woocommerce_payments`, `stripe`, `square_credit_card` |
| Hooks | [`wp_enqueue_scripts`](https://developer.wordpress.org/reference/hooks/wp_enqueue_scripts/) at `PHP_INT_MAX` |
| Stands aside | Per gateway, when `woocommerce_payments`, `stripe` or `square_credit_card` declares `fraud_protection_express_checkout` |

Loads `express-checkout.js` when `WCPAY_EXPRESS_CHECKOUT_ECE`, `wc_stripe_express_checkout` or `wc-square-digital-wallet` is enqueued by a gateway that hasn't declared the feature. Those handles are enqueued only where express buttons show, including the Cart and Checkout blocks. WooPayments and Stripe place the order through the Store API, where `BlocksCheckoutProtector` reads the session ID; Square posts it to its own AJAX endpoint, which runs the classic checkout process, where `ShortcodeCheckoutProtector` reads it. The gateways' general block integration handles aren't used, because they're registered even when express buttons are off. The script receives the list of gateways to handle in `wcFraudProtectionExpressCheckout.gateways`, so a gateway that declares the feature on the same page is left alone.

### PayPalScriptCompat

| | |
|--|--|
| Extension | WooCommerce PayPal Payments |
| Hooks | PayPal Payments' button render hooks (product, cart, mini-cart, checkout, Pay for order), `woocommerce_before_mini_cart`, `woocommerce_widget_cart_is_hidden` (20), `woocommerce_blocks_enqueue_checkout_block_scripts_before` (20), `woocommerce_blocks_enqueue_cart_block_scripts_before` (20), `woocommerce_checkout_before_order_review` (20), `before_woocommerce_pay_form` (20), `woocommerce_add_payment_method_form_bottom` (20), `woocommerce_subscriptions_change_payment_after_submit` (20), [`wp_enqueue_scripts`](https://developer.wordpress.org/reference/hooks/wp_enqueue_scripts/) at `PHP_INT_MAX` (for SDK v6 surfaces, and for the surfaces whose callbacks run before it) |
| Stands aside | Purchase surfaces when `ppcp-gateway` declares `fraud_protection_checkout`; Add payment method and change-payment-method forms when it declares `fraud_protection_add_payment_method`; SDK v6 surfaces that can save a PayPal account only when it declares both |

Loads `paypal-express.js` on every surface where PayPal renders buttons. It passes the script the endpoints whose requests `PayPalCompat` still verifies, in `wcFraudProtectionPayPal.endpoints`, worked out per request with `PayPalCompat::get_features_for_origin()`, so the script leaves alone the session ID that PayPal Payments' own integration sends. When the list is empty, the script isn't loaded. On the Cart block it also loads `blocks-checkout.js`. PayPal Payments has changed its script handles across versions, so the layer checks the legacy handles too.

### PayPalCompat

| | |
|--|--|
| Extension | WooCommerce PayPal Payments |
| Hooks | `woocommerce_paypal_payments_create_order_request_started`, `woocommerce_paypal_payments_paypal_order_created`, `woocommerce_paypal_payments_woocommerce_order_created_from_cart`, `ppcp_request_args`, [`http_response`](https://developer.wordpress.org/reference/hooks/http_response/) |
| Registers | A reference reader for `ppcp-*`, with no features, and `paypal_setup_token_creation` as a source used up by earlier decisions, through `GatewayRequestVerifier` |
| Stands aside | `ppcp-gateway` declares `fraud_protection_checkout`; for setup tokens, also `fraud_protection_add_payment_method` |

Verifies PayPal's requests through `GatewayRequestVerifier::verify_compatibility_request()`, as PayPal Payments would through the public API, and lets the submission that completes each one reuse its decision:

- **Requests.** The create-order request is verified when it starts. The setup-token and vault-order requests are verified through `ppcp_request_args`, which runs before PayPal Payments calls PayPal's API. The gateway is the request's `payment_method` when it starts with `ppcp-`, otherwise `ppcp-gateway`; the vault-order request always uses `ppcp-gateway`. The payment data is the request's `payment_data`, plus its top-level `funding_source` for create-order and setup-token requests, so `PayPalPaymentDataCompat` describes these requests too. When PayPal Payments' request data can't be read, a setup-token or vault-order request is verified with empty payment data and no session ID. On a block, the layer responds with [`wp_send_json_error()`](https://developer.wordpress.org/reference/functions/wp_send_json_error/) and HTTP 403: the purchase message for orders, the generic one for setup tokens.
- **One decision for all PayPal gateways.** All `ppcp-*` gateways share one kept decision. Each PayPal request is verified first, and then the earlier kept decision is discarded with `discard_kept_decision()`, so the latest PayPal request decides the attempt, whatever kind the earlier one was. A decision is kept only when the browser sent a usable session ID.
- **Create-order and vault-order decisions** are kept with the ID of the first PayPal order the request creates (`reuse_decision_for()` on `woocommerce_paypal_payments_paypal_order_created`). A blocked request ends before PayPal creates an order, so nothing is kept. The reader returns the submission's `paypal_order_id` payment field, or else the ID of the PayPal order in PayPal Payments' `ppcp` session key. Checkout and Pay for order submissions can reuse these decisions; vault-order decisions also serve the Subscriptions change-payment-method form.
- **Pay Now orders.** When PayPal Payments creates and pays the WooCommerce order itself, the layer reads the PayPal order from the session and calls `store_session_id_on_order()`, which stores the session ID without using up the decision. PayPal Payments takes the payment right after that action, so the whole callback is inside `try`/`catch`.
- **Setup-token decisions.** At checkout, PayPal Payments creates a setup token only for a WooCommerce Subscriptions free trial (a cart with a total of zero that needs payment, without a PayPal subscription plan), then exchanges it for a payment token. PayPal Payments has no hooks for either token, so the layer reads them from PayPal's API responses through `http_response`. It keeps the decision with the setup token from `/v3/vault/setup-tokens`, and moves it to the payment token from `/v3/vault/payment-tokens` with `move_kept_decision()`, in PayPal Payments' `ppc-create-payment-token` or `ppc-update-customer-id` request. Nothing is kept outside a free trial. When a free trial's exchange moves no decision, the layer logs it, and the checkout is verified.
- **Reusing a setup-token decision.** Only the checkouts can reuse it, while the cart is still a free trial, and only when the checkout's gateway completes the trial with that payment token, checked as PayPal Payments checks it. `ppcp-gateway` takes a guest's PayPal account, unless the checkout selects a saved payment method or pays by card. `ppcp-credit-card-gateway` takes a guest's card, then the logged-in customer's own card from `ppcp_card_payment_token_for_free_trial`. A logged-in customer's PayPal account is verified again. The checkout uses up the decision even when an earlier skip-filter callback decided it.
- **Native support.** The reader is registered with no features, so the service never makes it stand aside on a declaration. It checks the declarations of `ppcp-gateway` itself, the same ones that decide whether the layer verified the request. A reader that PayPal Payments registers itself for a matching pattern replaces it.

Setup tokens are created both at checkout and when saving a payment method, and the request doesn't say which. That's why both features must be declared before the layer stands aside for them.

### PayPalDecisionReuse

Deprecated since 0.4.0, and no longer registered. It only holds `ORDER_CREATION_SOURCE`, `SETUP_TOKEN_CREATION_SOURCE` and `VAULT_ORDER_CREATION_SOURCE`, as aliases of the `PayPalCompat` constants, for code that referenced them. Its decision record moved to `GatewayRequestVerifier`.

### StripeSetupIntentCompat

| | |
|--|--|
| Extension | WooCommerce Stripe Gateway |
| Hooks | `wc_stripe_is_valid_create_and_confirm_setup_intent_captcha`, `woocommerce_add_payment_method_form_bottom` (20) |
| Registers | A reference reader for `stripe*`, for `fraud_protection_add_payment_method`, covered by `stripe`, through `GatewayRequestVerifier` |
| Stands aside | Gateway (or `stripe`) declares `fraud_protection_add_payment_method` |

- Verifies Stripe's `wc_stripe_create_and_confirm_setup_intent` AJAX request after Stripe's nonce and rate-limit checks, before the setup intent is created. Builds the gateway ID from `wc-stripe-payment-type` (`stripe` for cards, `stripe_{type}` otherwise).
- On a block, responds with Stripe's error shape ([`wp_send_json_error()`](https://developer.wordpress.org/reference/functions/wp_send_json_error/)).
- Verifies through `GatewayRequestVerifier::verify_request()` and keeps the decision with the posted payment method (`wc-stripe-payment-method`) as the reference, which Stripe attaches to the setup intent it creates. Each setup-intent request replaces or clears the kept decision. All Stripe gateways share it, because the gateway of the setup-intent request comes from the payment method type, so the form post can name another one.
- On the form post (source `add_payment_method`), the reader reads the posted setup intent from Stripe and returns its payment method. So the form post reuses the decision, block or allow, once, only when Stripe will save the payment method that was verified. When the setup intent can't be read, the reader returns nothing, and the form post is verified. A mismatch leaves the kept decision in place for a later submission that matches.
- Loads `stripe-add-payment-method.js` after `add-payment-method.js`, when a Stripe gateway is available.

### WooPaymentsSetupIntentCompat

| | |
|--|--|
| Extension | WooPayments |
| Hooks | `wcpay_create_and_confirm_setup_intention_request`, `woocommerce_add_payment_method_form_bottom` (20) |
| Registers | A reference reader for `woocommerce_payments`, for `fraud_protection_add_payment_method`, through `GatewayRequestVerifier` |
| Stands aside | `woocommerce_payments` declares `fraud_protection_add_payment_method` |

Works like `StripeSetupIntentCompat`, for WooPayments' `create_setup_intent` AJAX request:

- Verifies the session in that request, after WooPayments' nonce, fraud-prevention and rate-limit checks, before the setup intent is created. WooPayments also applies the filter when it saves a card for a zero-total checkout order, where the checkout protectors verify instead, so the layer acts only while `wp_ajax_create_setup_intent` runs.
- Verifies the payment method that the request confirms. WooPayments reads it from `wcpay-confirmation-token` before `wcpay-payment-method`, so the layer reads it from the setup intent request, falling back to the posted fields in the same order.
- On a block, responds with WooPayments' error shape through [`wp_send_json_error()`](https://developer.wordpress.org/reference/functions/wp_send_json_error/).
- Keeps the decision through `GatewayRequestVerifier`, with that payment method as the reference.
- On the form post (source `add_payment_method`), the reader reads the posted setup intent (`wcpay-setup-intent`) from WooPayments and returns its payment method, so the form post reuses the decision once, only when WooPayments will save the payment method that was verified. When the setup intent can't be read, the form post is verified.
- Loads `woopayments-add-payment-method.js` after `add-payment-method.js`, when the WooPayments card gateway is available.

### KustomCompat

| | |
|--|--|
| Extension | Kustom Checkout (gateway `kco`) |
| Hooks | `kco_wc_before_snippet`, `woocommerce_blocks_enqueue_checkout_block_scripts_before`, `woocommerce_store_api_checkout_update_order_from_request` (5), `woocommerce_store_api_checkout_order_processed` (5), `init` |
| Stands aside | `kco` declares `fraud_protection_express_checkout` |

Kustom replaces the checkout form with an embedded checkout, and its orders still go through WooCommerce's checkout, where the protectors verify them as usual. The layer only gets the session ID to them:

- **Classic checkout.** Kustom's template replaces `form-checkout.php` and fires neither action that `ShortcodeCheckoutProtector` uses to enqueue its script, so the layer enqueues it on `kco_wc_before_snippet`. Kustom posts the form from its iframe callback without a submit event, so the script's `$.ajaxPrefilter` adds the prepared session ID.
- **Checkout block.** Kustom's servers have the order placed through the Store API when the shopper clicks buy in its iframe, so the block's submit events never run. Since Kustom 2.24.1, Kustom stores the block's extension data in the WooCommerce session and sends it with that request. The layer loads `kustom-blocks-checkout.js`, which keeps the prepared session ID in that data while Kustom is selected.
- **One attempt per ID.** The browser isn't told when Kustom's servers use the ID, so it keeps it after a refused order. The layer records the ID of each Kustom order in the WooCommerce session (`_wc_fraud_protection_kustom_sent_session_id`) when the order reaches verification, on `woocommerce_store_api_checkout_order_processed`. A later Checkout block request with any payment method that carries the same ID is sent on with `not_ready` instead. An order that WooCommerce rejects before verification leaves the ID for the retry.
- **A new session for the next attempt.** On `init`, when Kustom is active, the layer registers Store API cart data under `woocommerce/fraud-protection`. Its `kustom_sent_session_id` field holds the recorded ID, or an empty string. `kustom-blocks-checkout.js` starts a new session when that ID is its prepared one (see [Browser scripts](browser-scripts.md#kustom-blocks-checkoutjs)). Stores without Kustom keep their cart data unchanged. This registration doesn't check the declaration, but once Kustom declares the feature, the layer records no new IDs.

Limitation: a retry made in Kustom's iframe, with no cart update in between, still carries the used ID and is verified without a session.

### SubscriptionsChangePaymentCompat

| | |
|--|--|
| Extension | WooCommerce Subscriptions |
| Hooks | `woocommerce_subscription_change_payment_method_via_pay_shortcode`, `woocommerce_subscriptions_change_payment_after_submit` |
| Stands aside | `woocommerce-subscriptions` declares `change_payment_method` |

Loads `pay-for-order.js` on the change-payment-method form, verifies the submission after Subscriptions' nonce check, and on a block adds the notice, redirects to the subscription and exits. It reads the submission through the public `ClassicFormRequestData`, and its class docblock shows how Subscriptions can take over the integration. The script gives a shopper's new submit a new session ID, as on Pay for order, but the layer doesn't keep `PayForOrderProtector`'s list of used IDs.

### WcposCompat

| | |
|--|--|
| Extension | WooCommerce POS (WCPOS) |
| Hooks | `woocommerce_fraud_protection_skip_session_verify` |
| Stands aside | Not applicable: WCPOS can supply the same decision through the public filter |

Supplies `Allow` for a `pay_for_order` verification that no earlier callback decided, when the request is a WCPOS request with a valid cashier token for a user with `access_woocommerce_pos`, and the gateway extends WCPOS's POS gateway base class. It creates the `SuppliedDecision` with `$apply_merchant_rules` set to `false`, so merchant rules don't replace it: no shopper is involved. It uses only the public API, so it can move into WCPOS unchanged.

## Adding or changing a layer

1. **Prefer a native integration.** If the extension's maintainers can use the public API, help them do that instead.
2. **Map the flow first.** List every request in the attempt, where the card reaches the network, and every surface. [Chapter 4](../tutorial/04-gateway-specific-flows.md#questions-to-ask-about-any-gateway-flow) has the questions.
3. **Pick the declaration** that the layer implements, and add the native support check to every hook callback. A resolver or reference reader gets the check from the service instead: pass the family's main gateway as a covering gateway, and, for a reference reader, the features it implements. A reader whose flows stand aside on different declarations registers with no features and checks them itself, as `PayPalCompat`'s does.
4. **Register it** in `FraudProtectionController::register_compat_layers()`.
5. **Test both sides**: the layer working, and the layer standing aside when its feature is declared while staying on for the others. `tests/php/Support/FakeNativeGateway.php` helps with the second.
6. **Reproduce with the real extension** in test mode before you open the pull request.
7. **Document the layer here** and, if it changes what an extension can declare, in the [integration guide](../integration-guide.md).
