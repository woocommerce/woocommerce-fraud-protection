# 3. How Fraud Protection works

The first two chapters described WooCommerce's checkout and its payment gateways. This chapter puts the Fraud Protection plugin on top of them: what it does, where it hooks in, and how one payment attempt travels through it.

WordPress hooks link to the WordPress developer reference. WooCommerce hooks link to WooCommerce's documentation where it describes them; the others have no stable page, so look them up by name in the [WooCommerce codebase](https://github.com/woocommerce/woocommerce/tree/trunk/plugins/woocommerce).

## Contents

- [What the plugin does](#what-the-plugin-does)
- [Key concepts](#key-concepts)
- [The big picture](#the-big-picture)
- [How the plugin starts](#how-the-plugin-starts)
- [The browser side: getting a session ID into the request](#the-browser-side-getting-a-session-id-into-the-request)
- [The server side: the protectors](#the-server-side-the-protectors)
- [The verification pipeline](#the-verification-pipeline)
- [From verdict to decision](#from-verdict-to-decision)
- [What happens after the decision](#what-happens-after-the-decision)
- [Attempts that span several requests](#attempts-that-span-several-requests)
- [Collecting context: the trackers](#collecting-context-the-trackers)
- [Reporting payment outcomes](#reporting-payment-outcomes)
- [The merchant side](#the-merchant-side)
- [Two attempts, end to end](#two-attempts-end-to-end)
- [The safety rules, and why they exist](#the-safety-rules-and-why-they-exist)
- [Appendix: Data sent to the service](#appendix-data-sent-to-the-service)

## What the plugin does

Fraud Protection checks each payment attempt with an external fraud-detection service, Blackbox, **before the payment reaches the gateway**. In short:

1. A browser script from the service runs on every page where the shopper can pay. It builds a *session* that describes the shopper's browser.
2. When the shopper submits a payment, the plugin's scripts add that session's ID to the request.
3. On the server, the plugin hooks into the request just before WooCommerce hands it to the gateway. It sends the session ID, along with the cart, customer and payment details, to the service.
4. The answer is a decision: allow or block. On a block, the plugin stops the request with a generic message. On an allow, WooCommerce continues as if the plugin weren't there.

Around that core, the plugin also:

- records each verified attempt in a local log that merchants can browse;
- lets merchants define their own allow and block rules;
- lets merchants turn automatic blocking off;
- reports payment outcomes, such as disputes, back to the service when an extension asks it to.

The plugin never touches card numbers, never changes how a gateway charges a card, and never holds a payment for review. It only decides whether an attempt may continue.

## Key concepts

| Term | Meaning |
|------|---------|
| **Payment attempt** | One try at paying: placing an order, paying an existing order, or saving a payment method. A shopper who fixes a typo and clicks **Place order** again makes a second attempt. |
| **Payment surface** | A page where an attempt can start: the checkout, the cart (express buttons), a product page (express buttons), the "Pay for order" page, My Account > Add payment method, and WooCommerce Subscriptions' change payment method form. |
| **Session** and **session ID** | The service's description of one browser, built by its script (the *SDK*). The session ID identifies it in the verification request. One session ID is used for **one** attempt. |
| **Verification** | The server-side call that sends an attempt's session ID and context to the service and gets a verdict back. |
| **Source** | A short string naming the flow that asked for a verification, such as `blocks_checkout` or `pay_for_order`. It shows up in logs and in the attempts log. |
| **Decision** | A `FraudDecision`: `Allow` or `Block` are *actionable*. The service may return other values, which the plugin treats as `Allow`. |
| **Protector** | A plugin class that hooks one WooCommerce flow, verifies it, and enforces the decision. |
| **Compatibility layer** | A plugin class that does the same for one gateway's or extension's own flow. See [chapter 4](04-gateway-specific-flows.md). |
| **Fail open** | When something goes wrong, the attempt is allowed. A broken fraud check must never stop a legitimate payment. |

## The big picture

```mermaid
flowchart LR
    subgraph Browser
        SDK["Service SDK<br/>(v.js)"]
        Init["blackbox-init.js<br/>window.wcFraudProtection"]
        Surface["Surface script<br/>(blocks-checkout.js,<br/>shortcode-checkout.js, ...)"]
        SDK --> Init --> Surface
    end

    subgraph Store["Store server (WordPress + WooCommerce)"]
        Protector["Protector or<br/>compatibility layer"]
        Verifier["SessionVerifier"]
        Decision["DecisionHandler<br/>(rules, filter, setting)"]
        Log[("Attempts log<br/>and rules tables")]
        Protector --> Verifier --> Decision
        Decision --> Log
    end

    Service["Fraud-detection<br/>service"]

    Surface -- "payment request<br/>+ session ID" --> Protector
    Verifier -- "verify(session ID, context)" --> Service
    Service -- "verdict" --> Verifier
    SDK -. "browser telemetry" .-> Service
    Decision -- "Allow: continue<br/>Block: stop with message" --> Protector
```

The SDK sends what it collects straight to the service; the store doesn't see it. The store's verification request carries the session ID, which ties the attempt to that session, along with the store's own context: the cart, customer and payment details, the visitor's IP address and request headers (see [the verification pipeline](#the-verification-pipeline)).

## How the plugin starts

The plugin can run as a regular plugin or as a must-use plugin on managed hosting. Either way, it starts in three steps:

```mermaid
sequenceDiagram
    participant WP as WordPress
    participant Main as woocommerce-fraud-protection.php
    participant Init as PluginInitializer
    participant Ctrl as FraudProtectionController

    WP->>Main: load plugin file
    Main->>Main: kill switches: PHP < 8.1,<br/>WC_FRAUD_PROTECTION_DISABLED,<br/>another copy already running
    Main->>Init: run()
    Init->>Init: define constants, disable WooCommerce Core's<br/>own fraud protection feature
    WP->>Init: woocommerce_loaded
    Init->>Init: check WooCommerce >= 9.8 and vendor/autoload.php
    Init->>Ctrl: get from container, register()
    Ctrl->>Ctrl: register the gateway services<br/>and compatibility layers
    WP->>Ctrl: init
    Ctrl->>Ctrl: handle_init(): schema, SessionVerifier, protectors,<br/>trackers, notes, settings page and REST routes
```

Things to notice:

- **Nothing happens before WooCommerce loads.** The plugin needs WooCommerce's dependency-injection container, so it waits for `woocommerce_loaded`.
- **Two registration moments.** Compatibility layers register at `woocommerce_loaded`, because some of the gateway hooks they need fire early. So do `GatewayPaymentData` and `GatewayRequestVerifier`, which run the layers' resolvers and reference readers. Everything else registers on WordPress [`init`](https://developer.wordpress.org/reference/hooks/init/).
- **Components get their dependencies from the container.** Each class has a `final public init()` method that the WooCommerce container calls with the dependencies, and a `register()` method that adds its hooks. [Architecture](../internals/architecture.md) has the details.

## The browser side: getting a session ID into the request

### Loading the scripts

On each payment surface, a protector asks `BlackboxScriptHandler::request_scripts()` for the shared scripts. It enqueues:

1. the service's SDK, `https://blackbox-api.wp.com/v1/dist/v.js` (handle `wc-fraud-protection-blackbox`);
2. `assets/js/blackbox-init.js` (handle `wc-fraud-protection-blackbox-init`), which configures the SDK and sets up `window.wcFraudProtection`.

It returns `false`, and the surface script is not loaded, when:

- the store isn't connected to WordPress.com through Jetpack (the service identifies the store by its Jetpack blog ID);
- the request can't render a payment surface: the admin, a REST request, an editor preview, the Customizer, or the order confirmation page.

The SDK starts working as soon as it loads, so the scripts load with the page where the shopper pays, not when the shopper submits.

A gateway's own script takes another route: `BlackboxScriptHandler::register_scripts_for()` registers the shared scripts, without enqueuing them, as dependencies of the gateway's script, so they load wherever that script loads. On pages that must not load them, they're left out when the scripts are printed.

The shared script tags carry `nowprocket`, `data-no-minify="1"` and `nitro-exclude`, so WP Rocket and NitroPack don't delay, minify or copy them: a copy of the SDK would never be updated, and a delayed SDK wouldn't be ready when the shopper pays. A site can change these attributes with the `woocommerce_fraud_protection_script_attributes` filter.

### Adding the session ID to the request

Each surface has its own script, because each surface submits payments differently:

| Surface | Script | How it adds the session ID |
|---------|--------|----------------------------|
| Checkout block | `blocks-checkout.js` | Registers an [`onCheckoutValidation`](https://developer.woocommerce.com/docs/block-development/extensible-blocks/cart-and-checkout-blocks/checkout-payment-methods/checkout-flow-and-events/#oncheckoutvalidation) callback that waits for the session ID and stores it as Store API *extension data* under `woocommerce/fraud-protection` → `blackbox_session_id`. |
| Classic checkout | `shortcode-checkout.js` | Handles `checkout_place_order`: returns `false` to hold the submission, waits for the session ID, adds a hidden field, and submits the form again. |
| Pay for order | `pay-for-order.js` | Catches the form's `submit` event in the capture phase, before gateway scripts, waits for the session ID, adds a hidden field, and submits again. A submit started with jQuery's `trigger()` gets a prepared session ID instead. After a payment that stayed on the page, the shopper's next submit gets a new session ID, and a page restored from the back-forward cache drops the old one. |
| Add payment method | `add-payment-method.js` | Same as pay for order, without the jQuery case. |
| Express buttons (WooPayments, Stripe, Square) | `express-checkout.js` | Adds a prepared session ID with `addSessionIdToExtensions()` through each gateway's synchronous extension-data filter, or, for Square, to its AJAX request. |
| PayPal buttons | `paypal-express.js` | Adds the session ID to PayPal Payments' own `fetch` requests. |
| Stripe and WooPayments on Add payment method | `stripe-add-payment-method.js`, `woopayments-add-payment-method.js` | Copy the form's session ID into the gateway's setup-intent AJAX request. |
| Kustom on the Checkout block | `kustom-blocks-checkout.js` | Keeps the prepared session ID in the block's extension data, which Kustom sends with the order it places. Starts a new session once a Kustom attempt has sent that ID. |

All of them go through `window.wcFraudProtection`:

- `acquireSessionIdResult()` asks the SDK to send its latest data (`flush()`), or, with an SDK that has no `flush()`, reads the ID with `getSessionId()`, and resolves to `{ sessionId, error }` within a few seconds. It **never rejects**. A timeout or error doesn't by itself mean there's no ID: when the SDK still has a valid session ID, `sessionId` holds it and `error` is empty. Only when there's no usable ID is `sessionId` empty, with `error` saying why. It's internal to the plugin's own scripts.
- `reset()` starts a fresh session after an attempt has used the current one. The checkout scripts call it because the shopper can try again on the same page. The classic checkout script calls it after each checkout request that carried the form's ID. The block checkout script calls it after a failed attempt, and when an attempt stops in the browser before its request is sent, but not after a successful one, which navigates to the order confirmation. The Add payment method script doesn't: its form post navigates away, and when a gateway stops the post in the browser, the fields stay in the form and the next submit sends that ID. The Stripe and WooPayments scripts send the ID in a setup request before the post, so they reset when that request fails and the shopper stays on the page. The Pay for order script doesn't either: a new submit by the shopper acquires a new ID, and `acquireSessionIdResult()` never hands out the same ID twice (see [Handing out each ID once](../internals/browser-scripts.md#handing-out-each-id-once)).
- `prepareSessionId()` and `takePreparedSessionId()` keep a session ID ready for code that must add it synchronously, such as an express button's request builder. `takePreparedSessionId()` hands each ID out once and starts a fresh session itself. `addSessionIdToExtensions()` adds the prepared ID to the extension data of a Store API request.

A gateway's own script uses the public methods instead: `takeSessionId()`, which resolves to the session ID for one attempt and starts a fresh session itself, so no `reset()` call is needed, or the prepared ID methods. The [API reference](../api-reference.md#windowwcfraudprotection) documents them.

### One session ID per attempt

The plugin's contract with the service is that each session ID belongs to one payment attempt. So the scripts work hard to:

- take the ID **when the shopper submits**, not when the page loads;
- use each ID for **exactly one** attempt: when an attempt takes several requests, such as a gateway's own request followed by the final form post, they all carry the same ID, and no later attempt reuses it;
- start a fresh session after every attempt that used an ID, especially a failed one, where the shopper stays on the page and tries again.

Getting this wrong is a common source of bugs. A script that resets too early sends an ID that no longer matches the shopper's data; one that forgets to reset would send the same ID with two attempts. As a safety net, `acquireSessionIdResult()` never hands out the same ID twice: when the SDK only has an ID that was already handed out, it starts a new session within the same deadline, or reports `reused`. A script whose next request must send the same ID again, to complete the same attempt, copies it over explicitly, as the Stripe and WooPayments scripts on Add payment method copy the form's ID into the setup-intent request. The server doesn't rely on that ID to reuse the gateway request's decision: it ties the two requests through a reference that the gateway's server created (see [Attempts that span several requests](#attempts-that-span-several-requests)). It does reuse a decision for a checkout submission that sends an already verified ID again, which the checkout scripts do only when the same submission arrives twice (see [A checkout submission that arrives twice](#a-checkout-submission-that-arrives-twice)). [Browser scripts](../internals/browser-scripts.md#handing-out-each-id-once) walks through each script's lifecycle.

### When there's no session ID

Sometimes there's no session ID: a content blocker stopped the SDK, the SDK timed out, or a gateway script sent the request without waiting. The request still goes out. The plugin's scripts add the *reason* instead (`timeout`, `sdk_error`, `sdk_unavailable`, `not_ready` or `reused`), in the `wc_fraud_protection_session_id_error` field or the `blackbox_session_id_error` extension key. A request that carries neither field didn't go through the plugin's scripts at all, and the server records `not_submitted`. Any other value becomes `unknown`. The server can also replace an ID that it knows an earlier attempt used with a reason: `PayForOrderProtector` sends `reused`, and `KustomCompat` sends `not_ready`.

> **The server still verifies requests without a session ID.** A missing session ID is not proof of anything, and skipping verification would let anyone bypass the check by blocking one script.

## The server side: the protectors

Four protectors cover WooCommerce's own flows. Each one hooks the **last point before the gateway gets the payment**:

| Protector | Flow | Hook | Order exists? | How a block stops the flow |
|-----------|------|------|---------------|-----------------------------|
| `BlocksCheckoutProtector` | Checkout block, express buttons (Store API [`POST /wc/store/v1/checkout`](https://developer.woocommerce.com/docs/apis/store-api/resources-endpoints/checkout/#process-order-and-payment), and [`POST /wc/store/v1/checkout/{id}`](https://developer.woocommerce.com/docs/apis/store-api/resources-endpoints/checkout-order/) for existing orders) | `woocommerce_store_api_checkout_order_processed` | Yes, just set to `pending` | Throws a `RouteException` with HTTP 403 |
| `ShortcodeCheckoutProtector` | Classic checkout (`?wc-ajax=checkout`, and gateway endpoints that run the same checkout process) | `woocommerce_after_checkout_validation`, at `PHP_INT_MAX`, inside `WC_Checkout::process_checkout()` | No | Adds an error to the [`WP_Error`](https://developer.wordpress.org/reference/classes/wp_error/) |
| `PayForOrderProtector` | "Pay for order" form | `woocommerce_before_pay_action` | Yes | [`wc_add_notice()`](https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_add_notice) with an error, which stops [`process_payment()`](https://woocommerce.github.io/code-reference/classes/WC-Payment-Gateway.html#method_process_payment) |
| `AddPaymentMethodProtector` | My Account > Add payment method | `woocommerce_add_payment_method_form_is_valid` filter | No order involved | Returns `false` and adds an error notice |

Why these hooks:

- **Blocks checkout.** The Store API creates or reuses the order, sets it to `pending`, fires `woocommerce_store_api_checkout_order_processed`, and *then* processes the payment. Throwing there stops the request before the gateway runs. The order stays `pending`, and WooCommerce reuses it if the shopper tries again with the same cart. The protector reads the request data one hook earlier, in `woocommerce_store_api_checkout_update_order_from_request`, because only that hook receives the [`WP_REST_Request`](https://developer.wordpress.org/reference/classes/wp_rest_request/).
- **Classic checkout.** [`WC_Checkout::process_checkout()`](https://woocommerce.github.io/code-reference/classes/WC-Checkout.html#method_process_checkout) validates the posted data, fires `woocommerce_after_checkout_validation` with a `WP_Error`, and creates the order only if there are no errors. Adding an error there means a blocked attempt never creates an order. The protector runs last (`PHP_INT_MAX`) and skips verification when another validator has already failed the checkout, because that attempt won't reach the gateway anyway.
- **Pay for order and add payment method.** [`WC_Form_Handler`](https://woocommerce.github.io/code-reference/classes/WC-Form-Handler.html) runs these hooks after its nonce check and before it calls the gateway, and it calls the gateway only when no error notice exists.

On the classic checkout, the protector attaches its validator from `woocommerce_before_checkout_process`, which only `process_checkout()` fires. Other code fires the validation hooks to check the form before the real submission, such as PayPal's early validation or Mercado Pago's `?wc-ajax=mp_validate_checkout`. Verifying there would use up the session ID, and the checkout request that follows, with the same ID, would be verified with a used ID. So those requests aren't verified. When one fires `woocommerce_checkout_process`, the protector logs it locally, to show which request ran the hooks. It also skips a submission with `woocommerce_checkout_update_totals`, for which WooCommerce creates no order.

Both checkout protectors skip a checkout that needs no payment, such as a free order. WooCommerce completes that order without running a gateway, so there is no payment attempt to verify. The classic protector asks the cart's [`needs_payment()`](https://woocommerce.github.io/code-reference/classes/WC-Cart.html#method_needs_payment), which WooCommerce checks just before the hook. When WooCommerce later processes the order, it asks the order's `needs_payment()` through the `woocommerce_cart_needs_payment` filter instead, so an extension that makes a free order need payment through `woocommerce_order_needs_payment` alone isn't verified on the classic checkout. WooCommerce's own checkout validation also skips the payment method check for that cart. Extensions change the answer through the `woocommerce_cart_needs_payment` and `woocommerce_order_needs_payment` filters. WooCommerce Subscriptions, for example, makes a free trial that keeps a payment method for renewals need payment, so that checkout is still verified. The block checkout protector skips only when neither the order's [`needs_payment()`](https://woocommerce.github.io/code-reference/classes/WC-Order.html#method_needs_payment) nor the cart's needs payment. WooCommerce asks the order right after the hook, but later callbacks on the same hook can still change that answer: Subscriptions creates the subscriptions that make a free trial's order need payment at priority 100. Its cart filter answers before that. The "Pay for order" form needs no check: WooCommerce runs `woocommerce_before_pay_action` only for an order that needs payment.

Each protector:

1. builds *request data*: the payment method (gateway ID), the gateway's own posted fields (`payment_data`), and the addresses;
2. reads the submitted session ID;
3. calls `SessionVerifier::verify_session()` with its source;
4. enforces a `Block` with the error mechanism of its flow, and the generic message from `BlockedSessionMessage`.

`PayForOrderProtector` also checks the submitted ID against the IDs that the order's earlier Pay for order submissions got verified, the latest ten of which it keeps in the order meta. A gateway that submits the form with jQuery's `trigger()` after a payment that stayed on the page still posts the earlier ID, which the browser can't tell from a gateway completing the attempt. The protector verifies such a submission without a session ID, with the `reused` reason.

The message is always generic: "We are unable to process this request online", followed by a support email address when the store has one. It never mentions fraud.

## The verification pipeline

`SessionVerifier::verify_session( $session_id, $source, $order_id, $request_data )` is the one place where verification happens. Every protector and compatibility layer calls it, and it **never throws**.

```mermaid
flowchart TD
    A["verify_session()"] --> B["Normalize the session ID<br/>(SessionIdNormalizer)"]
    B --> C{"woocommerce_fraud_protection_<br/>skip_session_verify filter<br/>returns a SuppliedDecision?"}
    C -- yes --> R0{"Merchant rule matches<br/>this request?"}
    R0 -- yes --> R1a["Use the rule's action, record it<br/>(no service call)"]
    R0 -- no --> R1["Return the supplied decision<br/>(no service call)"]
    C -- "no, or the filter threw" --> D["Resolve payment data<br/>(PaymentDataResolver + gateway resolvers)"]
    D --> E["Collect context<br/>(SessionDataCollector)"]
    E --> F["Find a matching merchant rule<br/>(DecisionHandler::prepare_verification)"]
    F --> G["Call the service<br/>(ApiClient::verify)"]
    G -- "verdict, or a synthetic Allow<br/>when the call fails" --> H["Store the session ID<br/>(WooCommerce session, order meta)"]
    H --> I["Apply the decision<br/>(DecisionHandler::apply_decision)"]
    H -. "throws (logged)" .-> I
    I --> R2["Return Allow or Block"]
    D -. "throws" .-> E
    E -. "throws" .-> X["Return Allow<br/>(fail open, logged)"]
    G -. "throws" .-> Y{"A merchant rule<br/>matched?"}
    I -. "throws" .-> Y
    Y -- yes --> X2["Return the rule's action<br/>(logged)"]
    Y -- no --> X
```

Step by step:

1. **Normalize the session ID.** The submitted value is untrusted mixed input. A valid string passes through; anything else becomes an invalid marker such as `wcfp-invalid-array`, so the service can tell a malformed value from a missing one.
2. **Ask whether the decision is already known.** The `woocommerce_fraud_protection_skip_session_verify` filter lets a callback return a `SuppliedDecision`. This is how an attempt that was verified in an earlier request reuses that decision (see [Attempts that span several requests](#attempts-that-span-several-requests)). Only an actionable decision skips the call. Since 0.4.0, a merchant rule that matches this request still replaces it, because the earlier request may have run before the attempt's final details, such as the billing email, existed. Only a supplier whose payments involve no shopper turns that off, by creating the `SuppliedDecision` with `$apply_merchant_rules` set to `false`: the plugin's own `WcposCompat` does so for payments that a cashier records at a WooCommerce POS till.
3. **Resolve the payment data.** `PaymentDataResolver` turns the gateway's posted fields into a `PaymentMethodData`: gateway, payment type, card brand, last four digits, and so on. It starts from the saved WooCommerce payment token when there is one, then runs the `woocommerce_fraud_protection_resolved_payment_data` filter to fill in the rest. `GatewayPaymentData` hooks that filter and runs the one resolver registered for the attempt's gateway: the gateway's own, or else a compatibility layer's (Stripe, WooPayments, Square or PayPal Payments) while the gateway doesn't declare `fraud_protection_payment_data`. Other code can still hook the filter directly. A failure here leaves the payment data empty but doesn't stop the verification.
4. **Collect the context.** `SessionDataCollector` gathers the store and plugin versions, the shopper's session, the customer and their addresses, the order or cart, and the events the trackers recorded. When there's no session ID, the verifier adds the reason.
5. **Match merchant rules.** Before calling the service, the plugin finds the first active merchant rule that matches the attempt. The service is still called, so the attempt is recorded with the service's verdict too.
6. **Call the service.** `ApiClient::verify()` sends the context to the service through a signed Jetpack Connection request, with a 3-second timeout. Transport errors, timeouts, error statuses, unreadable responses and missing or unknown decisions all become a synthetic `Allow`, which still goes through step 8. The one exception is HTTP 413, which means the service rejected the request itself: it becomes a synthetic `Block`, and it too goes through step 8. So a matching merchant block rule is enforced even when the service can't be reached. When a rule matches, the attempt is recorded with the rule's trigger (`allow_rule` or `block_rule`); the `verify_error` and `request_rejected` triggers are used only when no rule matched. A rejected test mode payment that the test mode exemption allows is recorded with the `test_mode` trigger instead.
7. **Store the session ID.** The session ID the service returns is saved in the WooCommerce session and, when the order exists, in the order meta `_wc_fraud_protection_session_id`. Later reports use it to tie the order to the attempt. A failure here is logged and doesn't stop the verification.
8. **Apply the decision.** See the next section.

Any other unexpected error after step 5 ends the verification with the action of the merchant rule that matched, when there is one, and with `Allow` otherwise. A merchant block rule is never dropped because a later step failed.

## From verdict to decision

`DecisionHandler::apply_decision()` turns the service's verdict into the decision that is enforced:

```mermaid
flowchart TD
    A["Verdict from the service"] --> B{"Merchant rule<br/>matched?"}
    B -- yes --> C["Use the rule's action<br/>record it, then fire<br/>woocommerce_fraud_protection_rule_applied"]
    C --> Y["Return"]
    B -- no --> D{"Actionable?<br/>(Allow or Block)"}
    D -- no --> E["Use Allow"]
    D -- yes --> F["woocommerce_fraud_protection_<br/>automated_decision filter"]
    E --> F
    F --> G{"Filter returned an<br/>actionable FraudDecision?"}
    G -- "no, or threw" --> H["Keep the decision<br/>that entered the filter"]
    G -- yes --> I["Use the filtered decision"]
    H --> J{"Block and automatic<br/>protection disabled?"}
    I --> J
    J -- yes --> K["Use Allow"]
    J -- no --> L{"Block and test mode<br/>payment?"}
    L -- yes --> M["Use Allow<br/>(test_mode trigger)"]
    L -- no --> Z["Record and return"]
    K --> Z
    M --> Z
```

The order matters:

- **Merchant rules win.** A rule is the merchant's explicit choice, so it overrides the service, the `automated_decision` filter and the automatic-protection setting. Since 0.4.0, it also overrides a decision supplied through the skip filter, unless the supplier turned that off. A block rule blocks even when automatic protection is off.
- **The filter can override automated decisions only.** Extensions use `woocommerce_fraud_protection_automated_decision` to allowlist trusted customers, for example. If a callback throws or returns garbage, the decision that entered the filter stands. An error must not turn a block into an allow, nor create a new block.
- **Automatic protection comes after the filter.** When a merchant turns automatic blocking off, automated blocks become allows, but they're still recorded as blocks, so the merchant can see what would have happened.
- **Test mode payments aren't blocked automatically.** Automated tests of the checkout keep working while the gateway is in test mode. An attempt counts as a test mode payment only when its resolved payment data has `transaction_mode` `test`, which the gateway's compatibility layer or its own payment data resolver reads from the gateway's configuration on the server. An `unknown` mode keeps the attempt protected. The block that isn't enforced is recorded with the `test_mode` trigger, and block rules still apply. A site that wants test mode payments blocked like live ones, for example to test automatic blocking, returns `true` from the `woocommerce_fraud_protection_block_test_mode_payments` filter.

## What happens after the decision

- **The protector enforces it.** A `Block` stops the request; an `Allow` lets WooCommerce continue to the gateway.
- **The attempt is recorded.** `SessionEventRecorder` writes a row to the `wc_fraud_protection_sessions` table: the decision received, the final status, the trigger (`blackbox`, `verify_error`, `request_rejected`, `allow_rule`, `block_rule` or `test_mode`), and a few customer fields for the merchant's Payment activity list. A supplied decision skips the call and records nothing, unless a merchant rule replaced it (which can't happen when the decision was created with `$apply_merchant_rules` set to `false`), and nothing is recorded while the database schema isn't installed.
- **The session ID follows the order.** For the classic checkout, the order doesn't exist yet at verification time, so the session ID waits in the WooCommerce session and `SessionVerifier::persist_session_id_to_order()` copies it to the order on `woocommerce_checkout_order_created`. A reused decision brings the session ID of the earlier verification to the order. A checkout that needs no payment doesn't take the session ID of an earlier attempt: the classic protector clears the ID stored in the WooCommerce session, and the block checkout protector removes it from the order, which can be the reused draft of an earlier attempt. For an order that a gateway creates from the cart and pays itself, without a WooCommerce submission, the gateway links it with `GatewayRequestVerifier::store_session_id_on_order()`; the PayPal Payments compatibility layer does this for the orders that PayPal Payments places straight from its buttons.
- **Nothing else persists.** A block doesn't follow the shopper. The next attempt is verified from scratch. The plugin doesn't empty the cart, hold the order, or keep a list of blocked shoppers.

## Attempts that span several requests

Some payment flows don't fit in one request. The shopper's browser first talks to the gateway through the gateway's own endpoint, and only later submits the WooCommerce form:

- **PayPal Payments** creates a PayPal order through an AJAX request when the shopper clicks a PayPal button. The checkout or Pay for order submission that completes the purchase comes later.
- **PayPal Payments with a WooCommerce Subscriptions free trial** has nothing to charge yet, so it saves the PayPal account or card instead: it creates a *setup token*, which its server then exchanges for a *payment token*. The checkout that completes the trial comes later and uses the payment token.
- **Stripe and WooPayments on Add payment method** create and confirm a *setup intent* in their own AJAX request, before the form post. Confirming it already sends the card to the issuer, so verifying only the final form post would be too late.

The plugin verifies the first request, because that's the last point before the card reaches the network. The final submission still runs through its protector. Verifying it again would score the same attempt twice, and it would also need a second session ID that the browser no longer has. So the first request *keeps* its decision, and the final submission *reuses* it:

```mermaid
sequenceDiagram
    participant B as Browser
    participant G as Gateway endpoint<br/>(e.g. create order)
    participant V as GatewayRequestVerifier
    participant S as WooCommerce session
    participant P as Protector (checkout)

    B->>G: gateway request + session ID
    G->>V: verify_request()
    V-->>G: Allow (VerifiedRequest)
    G->>G: create provider order (reference)
    G->>V: reuse_decision_for(reference)
    V->>S: keep {decision, session ID, reference,<br/>cart items hash, source}
    G-->>B: reference
    B->>P: checkout submission carrying the reference
    P->>V: skip_session_verify filter (through SessionVerifier)
    V->>V: read the reference (reference reader)
    V->>S: read the record, delete it if the reference matches
    V-->>P: SuppliedDecision (if the cart items match too)
    Note over P: SessionVerifier applies a matching merchant rule instead
```

The rules that keep this safe:

- **The record belongs to one attempt.** One decision at a time is kept in the shopper's WooCommerce session for each reference reader, and a newer one replaces it. Gateways that the same reader's pattern matches, such as `stripe` and its `stripe_*` methods, share that record, so a newer decision for any of them replaces it; a gateway that no reader matches has its own. A matching submission uses it once and deletes it, and a submission whose cart items changed since the request was verified is verified instead. A submission with the same source as the request that kept the decision never reuses it.
- **The evidence comes from the server.** The reference must be a value the gateway's server created while handling the verified request, such as a PayPal order ID. A query parameter or form field that only *claims* the attempt was verified proves nothing.
- **Merchant rules still apply.** Since 0.4.0, they're checked against the submission that reuses the decision, because the first request can run before the shopper enters the billing email, as when a PayPal order is created from the cart.
- **A failure to reuse means verifying again,** never allowing by default.

A gateway whose server exchanges the reference for another one before the final submission, such as a setup token for a payment token, moves the kept decision to the new reference with `move_kept_decision()`.

`GatewayRequestVerifier` is the public version of this mechanism for gateways: the [integration guide](../integration-guide.md#3-verify-the-request-and-reuse-its-decision) shows the flow. The compatibility layers for PayPal Payments, Stripe and WooPayments use it too, through internal registration methods, so a gateway's own reference reader, or its declaration of the matching feature, replaces theirs. Their references are the PayPal order, the payment token of a PayPal free trial, and the payment method of a Stripe or WooPayments setup intent, accepted only after reading the posted setup intent from the provider. [Compatibility layers](../internals/compatibility-layers.md) has the details.

### A checkout submission that arrives twice

Sometimes the same checkout submission reaches the server twice, for example when a gateway's script posts the checkout form a second time or a double click gets past the form. Both requests carry the same session ID. The service accepts each session ID for one verification only, so without help it would block the second request while the first one goes on to pay, and the shopper would see an error for an order that succeeded.

The plugin's checkout scripts start a new session after every checkout request, so they never send the same ID with the next attempt. A block or classic checkout submission that sends an ID already verified is treated as the same attempt again. `DuplicateCheckoutSubmissions` keeps the decision of each verified checkout submission and gives it to that repeat:

- **It keeps only what the service scored.** The record is written after a completed verification, and only when the service returned the session ID that the browser sent. A fail-open or supplied decision isn't kept.
- **It's bound to the attempt.** The repeat must come from the same checkout (block or classic), the same WooCommerce session, with the same gateway, cart items, and billing and shipping details (including the email), within 10 minutes.
- **It's used once.** The first later submission that sends the ID deletes the record, whether or not it matches, so an ID can skip the service this way once at most. A submission that doesn't match is verified. Of two repeats that arrive together, only the one whose delete removes the record reuses it. A submission that a gateway's kept decision already answered leaves the record in place.
- **It's visible to a request already running.** The record is a transient, written as soon as the first verification ends. WooCommerce saves its session only when a request ends, which is too late for a repeat that started while the first request was still processing the payment. Two requests that verify at the same moment still both reach the service.

Merchant rules still apply to the reused decision, as to any supplied decision. A Store API request that pays an existing order (`POST /wc/store/v1/checkout/{id}`) also reaches `BlocksCheckoutProtector`, but it's a new attempt for that order: it deletes any decision kept for its session ID, is verified without reusing one, even one kept meanwhile by a concurrent checkout, and keeps no decision. Pay for order handles a resent ID differently, because there a resent ID comes from a new attempt after a failed payment: `PayForOrderProtector` verifies it without a session, with the reason `reused`.

## Collecting context: the trackers

Between page loads, three trackers record shopper activity into the WooCommerce session, so the next verification can include it:

| Tracker | Records |
|---------|---------|
| `CartEventTracker` | Items added, updated, removed and restored; cart page loads. |
| `CheckoutEventTracker` | Checkout page loads; field updates from both checkouts; orders placed. Clears the events once an order is paid. |
| `PaymentMethodEventTracker` | Add-payment-method page loads; payment tokens saved. |

`SessionDataCollector::collect()` stores the events, keeping the most recent ones. `SessionIdentityManager` keeps a first-party identity cookie, `wfp_id`, that lasts for the browser session and is passed to the SDK when it's configured.

## Reporting payment outcomes

Some outcomes only become known after the attempt: a payment is captured, a card is declined, a dispute is opened or won. `FraudProtectionReporter::report()` lets a gateway send such an outcome to the service for an order that went through a verification. It reads the session ID from the order meta, sends a normalized `ReportContextData`, and logs and ignores any failure. Reporting never affects order processing. The [API reference](../api-reference.md#fraudprotectionreporter) documents it.

## The merchant side

When the merchant-facing features are enabled, the plugin adds:

- a **Fraud prevention** tab under WooCommerce > Settings, a React app in `client/` compiled into `build/`;
- the **Automatic blocking** setting, which the code calls automatic protection, stored in `woocommerce_fraud_protection_automatic_protection`;
- the **Payment activity** list of recorded attempts, read from the sessions table through `GET /wc-admin/fraud-protection/sessions`, and also available through the `wp wc fraud-protection payment-attempts` commands;
- **Custom rules**, which this chapter calls merchant rules: allow or block by email or IP address, stored in the rules table and managed through `/wc-admin/fraud-protection/rules` and the `wp wc fraud-protection custom-rules` commands;
- admin notes in the WooCommerce Inbox.

[Admin and operations](../internals/admin-and-operations.md) covers these pieces.

## Two attempts, end to end

### Checkout block

```mermaid
sequenceDiagram
    actor Shopper
    participant JS as blocks-checkout.js
    participant SDK as Service SDK
    participant API as Store API checkout route
    participant BCP as BlocksCheckoutProtector
    participant SV as SessionVerifier
    participant Svc as Service
    participant GW as Gateway

    Shopper->>JS: Place order
    JS->>SDK: flush() (via acquireSessionIdResult)
    SDK-->>JS: session ID
    JS->>JS: setExtensionData('woocommerce/fraud-protection', ...)
    JS->>API: POST /wc/store/v1/checkout (extensions)
    API->>BCP: ..._update_order_from_request (keep request data)
    API->>BCP: ..._checkout_order_processed
    BCP->>SV: verify_session(id, 'blocks_checkout', order ID, data)
    SV->>Svc: verify
    Svc-->>SV: verdict
    SV-->>BCP: decision
    alt Block
        BCP-->>API: throw RouteException (403)
        API-->>JS: error
        JS->>SDK: reset() (onCheckoutFail)
    else Allow
        API->>GW: process payment
        GW-->>API: result
        API-->>JS: redirect to order received
    end
```

### Classic checkout

```mermaid
sequenceDiagram
    actor Shopper
    participant JS as shortcode-checkout.js
    participant WCJS as WooCommerce checkout.js
    participant Ajax as ?wc-ajax=checkout
    participant SCP as ShortcodeCheckoutProtector
    participant SV as SessionVerifier
    participant GW as Gateway

    Shopper->>WCJS: Place order
    WCJS->>JS: checkout_place_order
    JS-->>WCJS: false (hold the submission)
    JS->>JS: acquireSessionIdResult()
    JS->>WCJS: add hidden field, trigger submit
    WCJS->>JS: checkout_place_order (field present)
    JS-->>WCJS: true
    WCJS->>Ajax: POST form
    Ajax->>SCP: woocommerce_before_checkout_process (attach the validator)
    Ajax->>SCP: woocommerce_after_checkout_validation
    SCP->>SV: verify_session(id, 'shortcode_checkout', 0, data)
    SV-->>SCP: decision
    alt Block
        SCP->>Ajax: $errors->add(...)
        Ajax-->>WCJS: failure + message (no order created)
        WCJS->>JS: request completes: remove field, reset()
    else Allow
        Ajax->>Ajax: create order
        Ajax->>GW: process_payment()
        Ajax-->>WCJS: success + redirect
    end
```

## The safety rules, and why they exist

[AGENTS.md](../../AGENTS.md#safety-rules) lists the rules every change must follow. Here is the reasoning behind them.

### Fail open

A fraud check that fails closed turns every outage, timeout or bug into lost sales for every store that runs the plugin. So:

- any error before an actionable decision exists produces `Allow`;
- an independent step that fails (for example, payment-data resolution) doesn't stop the steps that can still produce a decision;
- missing data, including a missing session ID, never skips verification by itself.

The reverse also holds: an error **after** a block exists must not turn it into an allow. That's why a throwing `automated_decision` filter keeps the decision that entered it.

### Treat everything as mixed input

Hook arguments come from other plugins, and request fields come from the browser. Even when a hook documents a type, a third-party callback can return anything. The plugin checks types before using values, and on bad input it keeps the original safe value or skips only the bad field.

### One decision per attempt

A decision applies to the attempt that produced it. The plugin never stores state that blocks a shopper's *next* attempt, never adds store-wide gates, and never empties the cart. When a flow spans several requests, a bounded, single-use record carries the decision across them, keyed to evidence the plugin or the gateway's server produced.

A protector that verified earlier in the same attempt must return the decision it got. Skipping a later verification must not turn a previous block into an allow.

### Trust only the plugin's own evidence

To skip a verification, the plugin needs evidence it produced itself: a value it stored in the server-side session, or a reference the gateway's server created. A request field that says "already verified" is attacker-controlled.

### Don't reveal the fraud check

Shoppers see a generic message. Logs that leave the store go through `LogContextSanitizer`. Source comments, commit messages and pull requests don't describe how the service decides.

## Next

[Chapter 4](04-gateway-specific-flows.md) covers the flows where a gateway or another extension takes the payment outside WooCommerce's own forms, and how the plugin protects them.

## Appendix: Data sent to the service

Data about a payment attempt reaches the service by two paths:

- **From the browser:** the service's SDK collects data on the payment surfaces and sends it to the service directly. The plugin only configures it.
- **From the store's server:** the plugin sends verification and report requests.

### What the plugin gives the SDK

`BlackboxScriptHandler` loads the SDK from `https://blackbox-api.wp.com/v1/dist/v.js`, and `blackbox-init.js` configures it with two values:

| Value | Contents |
|-------|----------|
| `apiKey` | `woo:` followed by the site's Jetpack blog ID. It identifies the store. |
| `identityKey` | The value of the `wfp_id` identity cookie: 32 hexadecimal characters, created in the browser when the cookie doesn't exist yet. |

The plugin's other scripts never send anything to the service. They only add the session ID, or the reason why there's none, to the request the browser sends to the store.

### What the SDK collects

The SDK is the service's code, not the plugin's, and the service decides what it collects. In broad terms, it collects:

- identifiers that it keeps in browser storage and a cookie, both on the store's domain and on the service's domain;
- the full address of the page it runs on, and the store's origin;
- characteristics of the device and the browser, such as the browser and operating system and their versions, language, timezone, screen and window sizes, graphics hardware, installed fonts and plugins, and the network connection type;
- signals that tell a browser driven by a person from an automated one;
- the timing of the shopper's interactions with the page: key presses, clicks, pointer movements and touches, and counts of scrolls, pastes and other input events;
- how long the SDK takes to load and to complete its own requests;
- the solution when the service asks the shopper to complete a challenge.

The SDK doesn't record which keys are pressed, the text typed or pasted, or the names and values of form fields.

Like any web server, the service also receives the IP address and the HTTP headers of the SDK's requests.

### Requests from the store's server

`ApiClient` sends two kinds of request to `https://blackbox-api.wp.com/v1`. Both are signed with the site's Jetpack connection, and nothing is sent when the site has no Jetpack blog ID. The session ID goes in the path, unchanged, and is repeated in the body as `session_id`. No value in the body is hashed.

#### Verification: `POST /verify/{session_id}`

`SessionVerifier` sends one verification for each attempt that a protector or compatibility layer checks, unless the `woocommerce_fraud_protection_skip_session_verify` filter supplies the decision. The body has three top-level fields besides `session_id`:

| Field | Contents |
|-------|----------|
| `visitor_ip` | `$_SERVER['REMOTE_ADDR']` when it's a valid IP address, otherwise `null`. |
| `full_headers` | All the headers of the request that the store received, except `cookie`, `authorization`, `proxy-authorization`, `authentication`, `x-api-key`, `www-authenticate`, `x-wp-nonce`, `x-woo-session` and `nonce`. Headers with malformed names are skipped. When the host provides them, the location values `GEOIP_COUNTRY_CODE`, `GEOIP_ASN`, `GEOIP_REGISTERED_COUNTRY_CODE`, `GEOIP_CITY`, `GEOIP_LATITUDE`, `GEOIP_LONGITUDE` and `GEOIP_TIME_ZONE` and the `HTTP_X_IS_CRAWLER` flag are added. |
| `context` | The attempt's data, described below. Empty strings and `null` values are removed from it. |

`context` contains:

| Key | Contents |
|-----|----------|
| `wc_version`, `fraud_protection_version` | The WooCommerce and plugin versions. |
| `source` | The flow that asked for the verification, such as `blocks_checkout` or `pay_for_order`. |
| `session` | `wc_identity_id`, the `wfp_id` value; `email`, the account email of a logged-in user; and `session_id_error` when the session ID is empty: `not_submitted`, `timeout`, `sdk_error`, `sdk_unavailable`, `not_ready`, `reused` or `unknown`. |
| `customer` | `billing_email`; `billing_address` with first and last name, address lines, city, state, postcode, country and phone; `shipping_address` with the same fields except the phone; and `lifetime_order_count` for registered customers. |
| `order` | `order_id` (`0` before the order exists), `customer_id` (the user ID or `guest`), `total`, `items_total`, `shipping_total`, `tax_total`, `shipping_tax_rate`, `discount_total`, `currency`, `cart_hash`, and `items`. Each item has `product_id`, `name`, `category`, `sku`, `quantity`, `unit_price`, `unit_tax_amount`, `unit_discount_amount`, `product_type`, `is_virtual`, `is_downloadable` and `attributes`. |
| `collected_events` | The events that the [trackers](#collecting-context-the-trackers) recorded in the WooCommerce session, each with its type and time, and `collected_events_truncated` when older events were dropped. The cart events carry product IDs and quantities. On the classic checkout, a change of the billing or shipping country records the billing and shipping details entered so far, and the gateway chosen. A saved payment token records its ID, type, gateway, user ID, card type, last four digits and expiry. |
| `payment` | `gateway`, `payment_type`, `is_saved_payment_method`, `transaction_mode` (`test`, `live` or `unknown`), `merchant_identifier` and `merchant_identifier_type` (the gateway account or location), and `instrument`: `brand`, `funding`, `last4`, `bin`, `fingerprint`, `country`, `exp_month`, `exp_year`, `billing_postcode`, `wallet`, `payer_email`, `bank_code`, `cvc_check`, `avs_address_check` and `avs_postcode_check`. Which of these are present depends on the gateway; [Compatibility layers](../internals/compatibility-layers.md) describes what each one resolves. |
| `payment_gateway_plugin_version` | The version of the gateway's plugin. |
| `automatic_protection_status`, `automatic_protection_source` | The merchant's automatic protection setting and where it came from. |
| `matched_rule_action`, `matched_rule_type` | Whether a merchant rule matched (`allow`, `block` or `none`) and its field (`email`, `ip` or `none`). The email or IP address in the rule isn't sent. |

The order-based flows (the checkout block, "Pay for order" and subscription payment changes) take the customer and order data from the order. The others take them from the customer session and the cart.

The raw request data, such as the posted form or the Store API `payment_data` and `extensions`, isn't sent. The plugin only reads the payment details and the session ID error from it.

#### Reports: `POST /report/{session_id}`

Reports have no `visitor_ip` or `full_headers`. There are two kinds:

- **Payment outcomes,** sent when an extension calls `FraudProtectionReporter::report()` for an order with a session ID. The body has `report_id`, `source` (`chargeback`, `manual_review` or `api`), `notes`, `occurred_at`, `correlation_dispute_id`, and a `context` with the outcome's type, result, reason, liability shift, amount and currency, the gateway, the order ID, the gateway's transaction, payment attempt, dispute, refund and network transaction IDs, and the same `instrument` fields as a verification. The extension supplies these values. The [API reference](../api-reference.md#fraudprotectionreporter) documents them.
- **Rule feedback,** sent when the merchant creates an allow or block rule from a recorded attempt. The body has `report_id`, `source` (`manual_review`), `asserted_label` (`good` or `bad`), `notes`, and a `context` with the rule event (`created`) and the rule's action, field (`email` or `ip`) and operator. The rule's email or IP address isn't sent.

#### Changing what's sent

Extensions can change two parts of the verification:

- `woocommerce_fraud_protection_resolved_payment_data`, directly or through a `GatewayPaymentData` resolver, changes the `payment` data.
- `woocommerce_fraud_protection_skip_session_verify` replaces the whole verification with a decision, so nothing is sent.

No filter changes the rest of the body or the forwarded headers.

### What stays in the store

The plugin also keeps some of this data locally: session IDs in the order meta, the tracked events in the WooCommerce session, the attempts log, and the merchant rules. [Data and storage](../internals/data-and-storage.md) lists them. `ApiClient` also writes the body of each request to the WooCommerce log, at the `info` level, with the headers replaced by their count.
