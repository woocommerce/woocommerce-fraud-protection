# Fraud Protection public API reference

This is the reference for every public part of WooCommerce Fraud Protection: the PHP classes, the hooks, the browser API and script handles, and the request fields the plugin reads. To find out which of these your extension needs, start with the [integration guide](integration-guide.md); it also holds the examples for the common integration tasks, which this reference links to instead of repeating. Its [glossary](integration-guide.md#glossary) defines the terms both documents use, such as session ID, payment attempt and verification.

## Contents

- [Scope and compatibility](#scope-and-compatibility)
- [PHP services](#php-services)
    - [Obtaining the services](#obtaining-the-services)
    - [SessionVerifier](#sessionverifier)
    - [GatewayRequestVerifier](#gatewayrequestverifier)
    - [GatewayPaymentData](#gatewaypaymentdata)
    - [Gateway ID patterns](#gateway-id-patterns)
    - [BlackboxScriptHandler](#blackboxscripthandler)
    - [FraudProtectionReporter](#fraudprotectionreporter)
- [PHP helpers](#php-helpers)
    - [ClassicFormRequestData](#classicformrequestdata)
    - [BlockedSessionMessage](#blockedsessionmessage)
    - [SessionIdNormalizer](#sessionidnormalizer)
- [Declarations](#declarations)
    - [FraudProtectionFeature](#fraudprotectionfeature)
    - [FraudProtectionIntegration](#fraudprotectionintegration)
    - [NativeIntegrationRegistry](#nativeintegrationregistry)
- [Value objects](#value-objects)
    - [SuppliedDecision](#supplieddecision)
    - [VerifiedRequest](#verifiedrequest)
    - [PaymentMethodData](#paymentmethoddata)
    - [PaymentInstrumentData](#paymentinstrumentdata)
    - [ReportContextData](#reportcontextdata)
- [Enums](#enums)
- [Hooks](#hooks)
    - [woocommerce_fraud_protection_resolved_payment_data](#woocommerce_fraud_protection_resolved_payment_data)
    - [woocommerce_fraud_protection_skip_session_verify](#woocommerce_fraud_protection_skip_session_verify)
    - [woocommerce_fraud_protection_register_native_integrations](#woocommerce_fraud_protection_register_native_integrations)
    - [woocommerce_fraud_protection_automated_decision](#woocommerce_fraud_protection_automated_decision)
    - [woocommerce_fraud_protection_block_test_mode_payments](#woocommerce_fraud_protection_block_test_mode_payments)
    - [woocommerce_fraud_protection_rule_applied](#woocommerce_fraud_protection_rule_applied)
    - [woocommerce_fraud_protection_script_attributes](#woocommerce_fraud_protection_script_attributes)
    - [woocommerce_payment_gateway_supports](#woocommerce_payment_gateway_supports)
- [Browser API](#browser-api)
    - [window.wcFraudProtection](#windowwcfraudprotection)
    - [Script handles](#script-handles)
    - [Where the server reads the session ID](#where-the-server-reads-the-session-id)
- [WP-CLI](#wp-cli)

## Scope and compatibility

The public API consists of:

- the classes in `src/FraudProtection/`, under the `Automattic\WooCommerce\FraudProtection` namespace;
- the hooks listed under [Hooks](#hooks);
- the `window.wcFraudProtection` methods and `config.sessionIdField`, the script handles, and the request fields listed under [Browser API](#browser-api).

Released public API stays compatible across plugin versions. Deprecated parts stay available too: the `LearningModeContext` class, deprecated since 0.2.2 when the learning-mode filter stopped running, is kept only so that code that still references it keeps working. Everything in `src/Internal/` (`Automattic\WooCommerce\Internal`) is for the plugin's exclusive use and can change in any release, as can the entries of `window.wcFraudProtection.config` other than `sessionIdField`.

Fraud Protection is optional for the extensions that integrate with it. Guard each use with `class_exists()`, and use the literal feature and integration strings rather than the plugin's constants in code that must run without it.

## PHP services

### Obtaining the services

`SessionVerifier`, `GatewayRequestVerifier`, `BlackboxScriptHandler` and `FraudProtectionReporter` receive their dependencies through an `init()` method that WooCommerce's dependency-injection container calls. Always resolve them from the container; an instance created with `new` is not initialized. Resolve `GatewayPaymentData` from the container too, so your resolver reaches the instance the plugin registered:

```php
use Automattic\WooCommerce\FraudProtection\SessionVerifier;

$verifier = wc_get_container()->get( SessionVerifier::class );
```

The container returns the same instance on every call. The other public classes are used directly: see each one below.

### SessionVerifier

Verifies a payment attempt and returns the decision to enforce. Fraud Protection's own checkout, Pay for order and "Add payment method" verifications use it, and so do extensions that verify their own requests.

#### Constants

| Constant | Value | Meaning |
|----------|-------|---------|
| `SESSION_ID_FIELD` | `wc_fraud_protection_session_id` | The request field that carries the session ID in a classic form or AJAX request. It matches `window.wcFraudProtection.config.sessionIdField`. |
| `ORDER_BLACKBOX_SESSION_ID_KEY` | `_wc_fraud_protection_session_id` | The order meta key where the plugin stores the session ID of the verification associated with an order. `FraudProtectionReporter` reads it. |

#### verify_session()

```php
public function verify_session( mixed $session_id, string $source, int $order_id = 0, array $request_data = array() ): FraudDecision
```

| Parameter | Description |
|-----------|-------------|
| `$session_id` | The session ID as submitted. Pass it as received: the verifier normalizes it, and a missing or invalid value is still verified. |
| `$source` | A stable ASCII identifier of your flow, 32 characters or fewer; longer values are shortened to 32 characters. It reaches `woocommerce_fraud_protection_skip_session_verify` callbacks and the plugin's logs. |
| `$order_id` | The order the attempt belongs to, or `0` when no order exists yet. With an order, the plugin stores the verification's session ID on it. |
| `$request_data` | `payment_method`: the gateway ID. `payment_data`: a flat map of the gateway-specific fields, passed to `woocommerce_fraud_protection_resolved_payment_data` callbacks. The whole array is also passed to `woocommerce_fraud_protection_skip_session_verify` callbacks; `ClassicFormRequestData::build_request_data()` adds `billing_address` and `shipping_address` for classic forms. |

The method returns `FraudDecision::Allow` or `FraudDecision::Block` and never throws. A failure to resolve the payment data or to store the session ID doesn't end verification. An error that does end it returns `FraudDecision::Allow`, unless a merchant rule matched the request before the error, in which case the rule's action is returned. A decision supplied through `woocommerce_fraud_protection_skip_session_verify` is returned without verifying, unless a merchant rule matches the current request; the rule's action is then returned instead. An error before the rules can be checked keeps the supplied decision. Merchant rules, the `woocommerce_fraud_protection_automated_decision` filter, the automatic-protection setting and the test mode exemption are already applied to the returned decision. An automatic Block, from the service or from the filter, comes back as `FraudDecision::Allow` for a payment that its gateway reports in test mode, unless the [`woocommerce_fraud_protection_block_test_mode_payments`](#woocommerce_fraud_protection_block_test_mode_payments) filter returns `true`. The exemption doesn't change the action of a matching merchant rule, which still blocks, or a supplied decision, which is returned as supplied.

The plugin's own verifications pass these sources, which `woocommerce_fraud_protection_skip_session_verify` callbacks can match:

| Source | Flow |
|--------|------|
| `blocks_checkout` | Block checkout (Store API) |
| `shortcode_checkout` | Shortcode checkout, inside `WC_Checkout::process_checkout()`. Firing the checkout validation hooks elsewhere doesn't verify. |
| `pay_for_order` | Pay for order page |
| `add_payment_method` | My Account "Add payment method" form |

A gateway verifying its own requests uses [`GatewayRequestVerifier`](#gatewayrequestverifier), which calls this method. The [integration guide](integration-guide.md#change-payment-method-forms) shows a direct call for a classic form.

#### last_verified_session_id()

```php
public function last_verified_session_id(): string
```

The session ID that the last `verify_session()` call's completed verification resolved, or an empty string when that call supplied a decision, failed open, or got no usable session ID. It's returned also when storing the session ID in the WooCommerce session or on the order failed. Key any record of the decision by this ID, not by the one the browser sent.

### GatewayRequestVerifier

Verifies a request that a payment gateway handles itself, such as a create-order or setup-intent call, and reuses its decision for the WooCommerce submission that completes the same attempt, so the attempt is verified once. It wraps `SessionVerifier` and the `woocommerce_fraud_protection_skip_session_verify` filter, and keeps the decision record for you. Since 0.4.0.

#### verify_request()

```php
public function verify_request( string $source, string $gateway_id, array $payment_data = array(), int $order_id = 0, mixed $session_id = null ): VerifiedRequest
```

| Parameter | Description |
|-----------|-------------|
| `$source` | A stable ASCII identifier of the request, 32 characters or fewer, as for `verify_session()`. |
| `$gateway_id` | The ID of the gateway the request pays with. |
| `$payment_data` | A flat map of the gateway fields that hold the details of the payment method, such as the card brand and last four digits, passed to `woocommerce_fraud_protection_resolved_payment_data` callbacks. |
| `$order_id` | The order the request pays for, or `0` before the order exists. |
| `$session_id` | The session ID the browser sent. `null` reads it, together with the reason the browser reports for a missing ID, from the request body under `SessionVerifier::SESSION_ID_FIELD`: a form field, or a top-level property of a body sent as `application/json`. Form fields, even a reason sent without a session ID, win over a JSON body. Pass it explicitly when the request carries it anywhere else, such as in a nested JSON object or a REST route parameter; otherwise the request is verified without it. |

Returns a [`VerifiedRequest`](#verifiedrequest). Like `verify_session()`, it never throws, and errors produce `FraudDecision::Allow`. Check your nonce and permissions before calling it.

#### register_reference_reader()

```php
public function register_reference_reader( string $gateway_id, callable $reference_reader ): void
```

Call it once while your plugin loads. Before the plugin verifies a later submission paid with a gateway that `$gateway_id` matches, such as a checkout, Pay for order or payment-method submission, it calls `$reference_reader( array $payment_data, array $request_data, string $source, string $kept_source )`. `$source` is the submission's source, and `$kept_source` is the source of the request whose decision is kept. Return the reference the submission carries, or an empty string, for example when the kept request is not one that this kind of submission completes. The submission reuses the decision kept with `VerifiedRequest::reuse_decision_for()` instead of being verified when:

- the reference matches the one passed to `reuse_decision_for()` for a gateway that `$gateway_id` matches;
- the cart items and quantities have not changed since the request was verified (a changed total alone does not count);
- the submission's source differs from the source of the request that produced the decision.

A decision is reused at most once. Merchant rules are still checked against the submission that reuses it: a rule that matches the submission replaces the reused decision, as for any [supplied decision](#woocommerce_fraud_protection_skip_session_verify). A reader that throws, or returns anything but a matching string, leads to a normal verification. A later call with the same `$gateway_id` replaces the reader.

`$gateway_id` is a gateway ID or a [gateway ID pattern](#gateway-id-patterns). The gateways that one pattern matches share one reusable decision, so a request verified for one of them can be completed by a submission with another.

```php
use Automattic\WooCommerce\FraudProtection\GatewayRequestVerifier;

wc_get_container()->get( GatewayRequestVerifier::class )->register_reference_reader(
	'my_gateway',
	fn( array $payment_data ) => $payment_data['my_gateway_order_id'] ?? ''
);
```

The [integration guide](integration-guide.md#3-verify-the-request-and-reuse-its-decision) shows the full flow.

#### store_session_id_on_order()

```php
public function store_session_id_on_order( string $gateway_id, string $reference, \WC_Order $order ): bool
```

For an order that your plugin creates from the cart and pays itself, without a checkout, Pay for order or payment-method submission, such as an order placed directly from a payment button. When `$reference` matches the one passed to the last `reuse_decision_for()` call for a gateway that `$gateway_id` matches, the session ID of that verification is stored on `$order`, as it is for an order whose submission reuses the decision. Returns `true` when the reference matched the kept decision and its session ID was written to the order's metadata.

It doesn't apply the decision: stop the request on a Block when you verify it. Merchant rules are not checked again against the order. The decision stays kept, so a submission that completes the same attempt later, such as the Pay for order submission of that order, can still reuse it. It never throws.

#### move_kept_decision()

```php
public function move_kept_decision( string $gateway_id, string $reference, string $new_reference ): bool
```

For a request whose reference your server exchanges for another one before the submission that completes the attempt, such as a setup token that your provider exchanges for a payment token. When `$reference` matches the one passed to the last `reuse_decision_for()` call for a gateway that `$gateway_id` matches, the decision is kept with `$new_reference` instead, and only a submission whose reader returns `$new_reference` reuses it. The decision keeps the source and the cart items of the request that was verified. Returns `true` when the decision is now kept with `$new_reference`. It never throws.

### GatewayPaymentData

Provides the details of the payment method that a gateway's attempts use, which WooCommerce doesn't hold: the payment method type, such as card or bank debit; the card brand, last four digits and expiry date; the wallet; the results of the CVC and address checks; the transaction mode; and the merchant account. It wraps the `woocommerce_fraud_protection_resolved_payment_data` filter, so the gateway's code runs only for its own attempts and cannot break other gateways' data. Since 0.4.0.

#### register_resolver()

```php
public function register_resolver( string $gateway_id, callable $resolver ): void
```

Call it once while your plugin loads. `$gateway_id` is a gateway ID or a [gateway ID pattern](#gateway-id-patterns). Before each verification of an attempt paid with a gateway that it matches, the plugin calls `$resolver( array $payment_fields, PaymentMethodData $resolved )`:

| Argument | Description |
|----------|-------------|
| `$payment_fields` | The flat map of gateway fields submitted with the attempt, or the `payment_data` passed to the verification. Always an array. |
| `$resolved` | The data resolved so far: from the WooCommerce payment token of a saved payment method, or a `PaymentMethodData` that only holds the gateway ID. |

Return a [`PaymentMethodData`](#paymentmethoddata) for the attempt's gateway, or `null` to keep `$resolved`. A resolver that throws, or returns another value or the data of another gateway, keeps `$resolved`, and the plugin logs a warning. A later call with the same `$gateway_id` replaces the resolver. The [integration guide](integration-guide.md#payment-data) shows a resolver that builds the data from the payment fields.

### Gateway ID patterns

`GatewayRequestVerifier::register_reference_reader()` and `GatewayPaymentData::register_resolver()` take a gateway ID or a pattern. A pattern ends with `*` and matches every gateway ID that starts with the text before it, so a plugin that registers one gateway per payment method can register once for all of them:

| `$gateway_id` | Matches |
|---------------|---------|
| `my_gateway` | `my_gateway` only |
| `my_gateway_*` | `my_gateway_card`, `my_gateway_sepa`, and any other ID that starts with `my_gateway_` |
| `my_gateway*` | `my_gateway` and every ID that starts with it |

When several registrations match a gateway, the one for its exact ID wins, and otherwise the longest pattern. A `*` anywhere but at the end is an ordinary character, and `*` alone matches no gateway.

### BlackboxScriptHandler

Loads the shared browser scripts on a payment surface.

#### request_scripts()

```php
public function request_scripts(): bool
```

Enqueues the [Blackbox SDK](integration-guide.md#blackbox-sdk) and the `wc-fraud-protection-blackbox-init` script, which sets up `window.wcFraudProtection`. Call it from the hook that renders your payment surface, and enqueue your own script with `wc-fraud-protection-blackbox-init` as a dependency only when it returns `true`. For a script you register anyway, [`register_scripts_for()`](#register_scripts_for) is simpler. Calling it again in the same request returns `true` without enqueuing anything twice.

It returns `false` when the store has no Jetpack blog ID, and in requests that do not render a payment surface: admin pages, REST requests, post previews by an editor, the Customizer preview and the order-received page.

#### register_scripts_for()

```php
public function register_scripts_for( string $handle ): bool
```

Registers the Blackbox SDK and the `wc-fraud-protection-blackbox-init` script without enqueuing them, and adds `wc-fraud-protection-blackbox-init` to the dependencies of your script `$handle`. WordPress then prints the [shared scripts](integration-guide.md#shared-scripts) only on the pages where `$handle` is enqueued, before it, so `window.wcFraudProtection` is set up before your script runs. Call it right after you register your script, wherever you register it; it also works for a script that is already enqueued and not yet printed. Pass only a script that you enqueue on your payment surfaces, since the shared scripts load on every page where it is enqueued.

It returns `false` and changes nothing when the store has no Jetpack blog ID, and on admin pages. It also returns `false`, logging a warning, when `$handle` is not registered or was already printed. On the other pages that do not render a payment surface, listed under `request_scripts()`, the shared scripts are left out when the scripts are printed, and your script prints without them. Calling it again adds no second dependency. The [integration guide](integration-guide.md#1-load-the-browser-scripts) shows the call. Since 0.4.0.

#### request_pay_for_order_script()

```php
public function request_pay_for_order_script(): bool
```

Calls `request_scripts()` and also enqueues `wc-fraud-protection-pay-for-order`. That script holds the submission of the page's `#order_review` form until it has added the session ID as a hidden `SESSION_ID_FIELD` field. Read it on the server with `ClassicFormRequestData`. Returns `false`, enqueuing nothing, when `request_scripts()` does. Since 0.4.0.

### FraudProtectionReporter

Reports what happened to a payment after its verification, such as a capture, a decline, a dispute, a refund or a review outcome, so the event is correlated with the original verification.

```php
public function report( \WC_Order $order, ReportSource $source, string $report_id, ?ReportContextData $context, ?\DateTimeInterface $occurred_at = null, string $notes = '' ): void
```

| Parameter | Description |
|-----------|-------------|
| `$order` | The order the event belongs to. It must carry a session ID from an earlier verification (`SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY`); otherwise the report is skipped. |
| `$source` | Where the event comes from: a `ReportSource` case. |
| `$report_id` | Your idempotency key for the event: a non-empty string of 255 characters or fewer, reused when you send the same event again. An invalid value skips the report. |
| `$context` | The event, built with `ReportContextData::from_array()`. `null`, which `from_array()` returns for an event it cannot map, skips the report. |
| `$occurred_at` | When the event happened; now when `null`. |
| `$notes` | Free-form notes. Do not include raw gateway or customer data. |

The method never throws, and does nothing while the plugin is disabled. Report from your gateway's webhook or order-status handlers:

```php
use Automattic\WooCommerce\FraudProtection\FraudProtectionReporter;
use Automattic\WooCommerce\FraudProtection\Schemas\ReportContextData;
use Automattic\WooCommerce\FraudProtection\Schemas\ReportSource;

$context = ReportContextData::from_array(
	array(
		'type'                       => 'dispute',
		'result'                     => 'open',
		'reason'                     => 'fraud',
		'amount_minor_units'         => 4999,
		'amount_currency'            => 'USD',
		'correlation_dispute_id'     => $dispute_id,
		'correlation_transaction_id' => $charge_id,
	)
);

wc_get_container()->get( FraudProtectionReporter::class )->report(
	$order,
	ReportSource::Chargeback,
	'my_gateway:' . $dispute_id . ':open',
	$context,
	new \DateTimeImmutable( '@' . $dispute_created_at )
);
```

## PHP helpers

### ClassicFormRequestData

Reads a classic (non-Store API) form submission for `SessionVerifier::verify_session()`. It is stateless: create it with `new`. Check the nonce before calling it. Since 0.4.0.

| Method | Description |
|--------|-------------|
| `get_submitted_session_id(): mixed` | The `SESSION_ID_FIELD` value from the POST body, unslashed, or an empty string when the field is absent. Pass it to `verify_session()` as is. |
| `build_request_data( array $form_data ): array` | The request data for `verify_session()`. `payment_method` and the `billing_` and `shipping_` addresses come from `$form_data`; `payment_data` holds the POST fields that are not WooCommerce checkout or account fields. The result can carry internal diagnostic keys; pass it on unchanged. |

The [integration guide](integration-guide.md#change-payment-method-forms) shows both methods in a change-payment-method form.

### BlockedSessionMessage

The message to show when a decision is Block. It does not mention fraud detection, and it gives the store's email address for support when the store has one. Create it with `new`.

| Method | Use it for |
|--------|------------|
| `get_html( MessageContext $context = MessageContext::Generic ): string` | Notices rendered in a page, such as `wc_add_notice()`. |
| `get_plaintext( MessageContext $context = MessageContext::Generic ): string` | JSON and API responses, `WP_Error` messages and Store API exceptions. |

Pass `MessageContext::Purchase` in checkout, cart and other purchase flows, and `MessageContext::Generic` when adding or changing a payment method. In a Store API extension, throw a `RouteException` with the plaintext message:

```php
use Automattic\WooCommerce\FraudProtection\BlockedSessionMessage;
use Automattic\WooCommerce\FraudProtection\MessageContext;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

throw new RouteException(
	'my_extension_blocked',
	( new BlockedSessionMessage() )->get_plaintext( MessageContext::Purchase ),
	403
);
```

### SessionIdNormalizer

Converts a session ID value from an untrusted source into the form `verify_session()` sends. `verify_session()` and the plugin's own code use it; an integration that passes the submitted value to `verify_session()` does not need it.

| Method | Description |
|--------|-------------|
| `normalize( mixed $value ): string` | A string of letters, digits, `_` and `-` (shortened to 255 characters), or a marker that records why the value is invalid. Since 0.1.8. |
| `normalize_stored( mixed $value ): string` | Like `normalize()`, but returns an empty string for an invalid value. Since 0.1.8. |
| `is_invalid_marker( string $value ): bool` | Whether `$value` is one of the invalid markers. Since 0.1.8. |

## Declarations

### FraudProtectionFeature

The feature strings a payment gateway adds to its `$supports` array to declare a native integration. Declare a feature only when your gateway implements all of it. Use the literal strings in your gateway; the constants are for code that runs with the plugin. Since 0.4.0.

| Constant | String | The gateway commits to |
|----------|--------|------------------------|
| `PAYMENT_DATA` | `fraud_protection_payment_data` | Returning the details of the payment method that its own attempts use, such as the payment method type, the card brand and last four digits, the transaction mode and the merchant account, through `woocommerce_fraud_protection_resolved_payment_data`. |
| `CHECKOUT` | `fraud_protection_checkout` | Loading the browser scripts on its product, cart, checkout and Pay for order surfaces; sending the session ID with the requests that place or authorize a purchase outside the WooCommerce checkout submission; verifying them; blocking on a Block decision; and supplying the decision to the final checkout through `woocommerce_fraud_protection_skip_session_verify`. |
| `ADD_PAYMENT_METHOD` | `fraud_protection_add_payment_method` | The same, for the requests that check or save a payment method on the My Account "Add payment method" form and the WooCommerce Subscriptions change-payment-method form, with the `MessageContext::Generic` message, and supplying the decision to the "Add payment method" form submission. |
| `EXPRESS_CHECKOUT` | `fraud_protection_express_checkout` | Adding the session ID to the order request of its express payment buttons or embedded checkout, when that request runs WooCommerce's checkout: in the extension data of a Store API checkout request, or as a field of a request that runs the classic checkout process. |
| `ALL` | — | Every feature above. |

A plugin that registers one gateway instance per payment method declares the features on every instance that implements them. The plugin reads declarations inside its hook callbacks, after WordPress `init`, and does not check that a declaring gateway implements the feature.

### FraudProtectionIntegration

The integration strings an extension that is not a payment gateway declares under its own plugin slug, with [`NativeIntegrationRegistry::register()`](#nativeintegrationregistry). Since 0.4.0.

| Constant | String | The extension commits to |
|----------|--------|--------------------------|
| `CHANGE_PAYMENT_METHOD` | `change_payment_method` | Loading the browser scripts on its change-payment-method form, verifying each submission before the payment method changes, and stopping the change on a Block decision. |
| `ALL` | — | Every integration above. |

### NativeIntegrationRegistry

Collects the integrations that extensions other than payment gateways declare. The plugin passes an instance to the [`woocommerce_fraud_protection_register_native_integrations`](#woocommerce_fraud_protection_register_native_integrations) action; don't create one yourself. Since 0.4.0.

```php
public function register( string $extension, string $integration ): void
```

Declares that the extension with the plugin slug `$extension` implements `$integration`, one of the [`FraudProtectionIntegration`](#fraudprotectionintegration) strings. Call it once per integration, under your own slug. Registering the same pair again has no effect. A registration with an empty slug or integration, or made after the action finished, is ignored and logged. Unknown integration strings are kept, so that a misspelling shows up in the [WP-CLI](#wp-cli) list. The [integration guide](integration-guide.md#other-extensions) shows the call.

## Value objects

### SuppliedDecision

An earlier decision that a [`woocommerce_fraud_protection_skip_session_verify`](#woocommerce_fraud_protection_skip_session_verify) callback returns. Since 0.1.9.

```php
new SuppliedDecision( FraudDecision $decision, ?string $session_id_for_order = null, bool $apply_merchant_rules = true )
```

`$decision` is the decision the earlier verification returned; only `FraudDecision::Allow` and `FraudDecision::Block` are applied. `$session_id_for_order` is the session ID that verification resolved (`SessionVerifier::last_verified_session_id()`), which the plugin stores on the order being verified, or `null` when it has none. Never use a session ID submitted by the browser. `$apply_merchant_rules` (since 0.4.0) lets a merchant rule that matches the current request replace the decision; pass `false` only when no shopper is involved, such as a payment that authenticated staff record at a point-of-sale till. All properties are public and read-only.

### VerifiedRequest

The result of `GatewayRequestVerifier::verify_request()`. Since 0.4.0.

| Method | Description |
|--------|-------------|
| `get_decision(): FraudDecision` | `FraudDecision::Allow` or `FraudDecision::Block`. |
| `is_blocked(): bool` | `true` for a Block decision: stop the request with the [`BlockedSessionMessage`](#blockedsessionmessage). |
| `reuse_decision_for( string $reference ): bool` | Keeps the decision for reuse by the submission that completes the attempt, matched by `$reference`: a value only your server created while handling this request, such as the ID of the order or setup intent at your payment provider. Each gateway keeps one reusable decision per customer session, shared with the other gateways its reference reader's [pattern](#gateway-id-patterns) matches; a new one replaces the previous one. Returns `false`, keeping nothing, when the reference is empty or the verification resolved no session ID, for example because it failed open; the submission is then verified normally. |

Obtain it from `verify_request()`; its constructor is internal.

### PaymentMethodData

The payment data of an attempt, as passed to and returned from [`woocommerce_fraud_protection_resolved_payment_data`](#woocommerce_fraud_protection_resolved_payment_data). Immutable.

```php
new PaymentMethodData(
	string $gateway,
	?string $payment_type = null,
	bool $is_saved_payment_method = false,
	?PaymentInstrumentData $instrument = null,
	PaymentMode $transaction_mode = PaymentMode::Unknown,
	?string $merchant_identifier = null,
	?string $merchant_identifier_type = null
)
```

| Parameter | Description |
|-----------|-------------|
| `$gateway` | The WooCommerce gateway ID. |
| `$payment_type` | The payment method type at the provider, such as `card`, `sepa_debit`, `ideal` or `link`. |
| `$is_saved_payment_method` | Whether the shopper pays with a saved payment method. |
| `$instrument` | The instrument details; an empty instrument when `null`. |
| `$transaction_mode` | Whether the gateway runs in test or live mode. Set it from the gateway's own configuration, never from request data. A flagged attempt with `PaymentMode::Test` isn't blocked automatically (see [`woocommerce_fraud_protection_block_test_mode_payments`](#woocommerce_fraud_protection_block_test_mode_payments)); leave `PaymentMode::Unknown` when the mode can't be determined, which keeps the attempt protected. |
| `$merchant_identifier`, `$merchant_identifier_type` | The merchant's account or location at the provider, and its type. PayPal, Stripe and WooPayments use `account`, and Square uses `location`; other gateways can use other strings. When only the type is known, pass `null` as the identifier: the type is still sent. |

| Method | Description |
|--------|-------------|
| `get_gateway(): string` | The gateway ID. |
| `get_instrument_wallet(): ?string` | The instrument's wallet, or `null` when it has none. Since 0.2.7. |
| `with_transaction_mode( PaymentMode $mode ): self` | A copy with another transaction mode. |
| `with_merchant_identifier( ?string $identifier, ?string $type ): self` | A copy with another merchant identifier and type. |
| `with_instrument_wallet( string $wallet ): self` | A copy with another wallet. Since 0.2.7. |
| `with_instrument_wallet_if_empty( ?string $wallet ): self` | A copy with the wallet, only when the instrument has none. Since 0.2.7. |
| `to_array(): array` | The data as an array. |

The wallet is an open string. Known wallets use `woopay`, `apple_pay`, `google_pay`, `amazon_pay`, `paypal`, `venmo`, `link`, `cash_app_pay`, `alipay`, `grabpay` and `wechat_pay`; use the same values where they apply.

Use the `with_*()` methods to add to data that the payment token already resolved, without losing it:

```php
wc_get_container()->get( GatewayPaymentData::class )->register_resolver(
	'my_gateway',
	fn( array $payment_fields, PaymentMethodData $resolved ) => $resolved
		->with_transaction_mode( my_gateway_is_test_mode() ? PaymentMode::Test : PaymentMode::Live )
		->with_merchant_identifier( my_gateway_account_id(), 'account' )
);
```

### PaymentInstrumentData

The `$instrument` part of `PaymentMethodData`: the details of the card, wallet or bank account that the shopper pays with. Immutable. Build it with a factory; the constructor is private:

- `PaymentInstrumentData::from_array( array $data = array() ): self` reads these optional keys and ignores any other:
    - strings: `brand`, `funding`, `last4`, `fingerprint`, `country`, `billing_postcode`, `wallet`, `payer_email`, `bank_code`, `bin`;
    - integers: `exp_month`, `exp_year`;
    - `CheckResult` cases or their string values: `cvc_check`, `avs_address_check`, `avs_postcode_check`.
- `PaymentInstrumentData::empty(): self` returns an instrument with no data.

A value of the wrong type is converted when possible and dropped otherwise, and the problem is logged, so untrusted gateway data can be passed in directly. `to_array()` returns every key, with `null` for missing values.

### ReportContextData

The event that [`FraudProtectionReporter::report()`](#fraudprotectionreporter) sends. Immutable. Build it with `ReportContextData::from_array( array $data ): ?self`; the constructor is private.

| Key | Required | Value |
|-----|----------|-------|
| `type` | Yes | An `EventPhase` value: `payment`, `dispute` or `refund`. |
| `result` | Yes | A `ReportResult` value valid for the `type` (see [ReportResult](#reportresult)). |
| `reason` | No | For a declined or blocked payment, a `PaymentRefusalReason` value; for a dispute, a `DisputeReason` value. Ignored for other results and for refunds. |
| `liability_shift` | No | A `LiabilityShift` value. |
| `amount_minor_units`, `amount_currency` | No | The amount in minor units, such as cents, and its ISO 4217 currency code. |
| `gateway` | No | The gateway ID; the order's payment method when omitted. |
| `correlation_order_id` | No | The WooCommerce order ID; the reported order's ID when omitted. |
| `correlation_transaction_id`, `correlation_payment_attempt_id`, `correlation_dispute_id`, `correlation_refund_id`, `correlation_network_transaction_id` | No | The IDs of the charge, payment attempt, dispute or refund at the provider, and the card network's transaction reference. |
| `instrument` | No | An array with the `PaymentInstrumentData::from_array()` keys. |

`from_array()` returns `null`, and logs why, when `type` or `result` is missing or invalid. An invalid optional value is dropped. `SCHEMA_VERSION` holds the version of the context format.

## Enums

All the enums are string-backed, and their cases are part of the public API. In the table, `Schemas` is the `Automattic\WooCommerce\FraudProtection\Schemas` namespace and root is `Automattic\WooCommerce\FraudProtection`.

| Enum | Namespace | Cases |
|------|-----------|-------|
| `FraudDecision` | `Schemas` | `Allow` (`allow`), `Block` (`block`), `Challenge` (`challenge`) |
| `MessageContext` | root | `Purchase` (`purchase`), `Generic` (`generic`) |
| `PaymentMode` | `Schemas` | `Test` (`test`), `Live` (`live`), `Unknown` (`unknown`) |
| `CheckResult` | `Schemas` | `Pass` (`pass`), `Fail` (`fail`), `Unavailable` (`unavailable`), `Unchecked` (`unchecked`) |
| `ReportSource` | `Schemas` | `Chargeback` (`chargeback`), `ManualReview` (`manual_review`), `Api` (`api`) |
| `EventPhase` | `Schemas` | `Payment` (`payment`), `Dispute` (`dispute`), `Refund` (`refund`) |
| `LiabilityShift` | `Schemas` | `Shifted` (`shifted`), `Attempted` (`attempted`), `NotShifted` (`not_shifted`) |

`FraudDecision::ACTIONABLE` holds `Allow` and `Block`, the decisions the plugin enforces. `Challenge` is defined but not enforced: a value outside `ACTIONABLE` is treated as `Allow`. Before calling `FraudDecision::tryFrom()` on stored or submitted data, check that the value is a string.

### ReportResult

`ReportResult::for_phase( EventPhase $phase ): array` returns the cases valid for a phase:

| Phase | Results |
|-------|---------|
| `payment` | `captured`, `authorized`, `pending`, `declined`, `blocked`, `review_pending`, `review_approved`, `review_rejected`, `review_expired`, `voided`, `canceled` |
| `dispute` | `inquiry`, `open`, `won`, `lost`, `accepted`, `withdrawn`, `prevented` |
| `refund` | `refunded`, `partially_refunded` |

The payment cases are named `PaymentCaptured`, `PaymentAuthorized` and so on; the dispute cases `DisputeInquiry`, `DisputeOpen` and so on; and the refund cases `Refunded` and `PartiallyRefunded`.

### DisputeReason and PaymentRefusalReason

The `reason` of a report context.

- `DisputeReason`: `fraud`, `unrecognized`, `subscription_canceled`, `canceled_or_returned`, `product_not_received`, `product_not_as_described`, `credit_not_processed`, `duplicate`, `bank`, `other`.
- `PaymentRefusalReason`: `lost_or_stolen`, `suspected_fraud`, `restricted_card`, `security_violation`, `incorrect_cvc`, `incorrect_avs`, `incorrect_number`, `incorrect_expiry`, `do_not_honor`, `generic_decline`, `compliance`, `card_not_supported`, `unsupported_currency`, `expired_card`, `invalid_account`, `not_permitted`, `insufficient_funds`, `limit_exceeded`, `velocity_exceeded`, `authentication_required`, `issuer_unavailable`, `processing_error`, `test_mode`, `duplicate`, `request_error`, `operational`.

The case names are the values in PascalCase, such as `DisputeReason::ProductNotReceived` and `PaymentRefusalReason::DoNotHonor`.

## Hooks

A callback that throws in one of the plugin's hooks does not break the flow: the plugin logs the error and continues with the safe default that each hook describes. Treat every value a hook passes you as untrusted, because other callbacks may have changed it, and return the value you received when you have nothing to change.

### woocommerce_fraud_protection_resolved_payment_data

Filter. Provides the details of the payment method that an attempt uses.

```php
apply_filters( 'woocommerce_fraud_protection_resolved_payment_data', PaymentMethodData $resolved, array $payment_fields );
```

`$resolved` starts as the data resolved from the WooCommerce payment token of a saved payment method, or as a `PaymentMethodData` that only holds the gateway ID. `$payment_fields` is the flat map of gateway fields of the attempt: the `payment_data` passed to `SessionVerifier::verify_session()`. Return a `PaymentMethodData`. Any other value, or a callback that throws, falls back to the initial value. Since 0.1.0.

A gateway that resolves its own data declares `fraud_protection_payment_data` and registers a resolver with [`GatewayPaymentData`](#gatewaypaymentdata), which hooks this filter for it. Hook the filter directly only to change the data of attempts paid with other gateways.

### woocommerce_fraud_protection_skip_session_verify

Filter. Supplies the decision of an earlier verification in the same payment attempt, so the attempt is not verified twice. A point-of-sale plugin can also use it for payments that its authenticated staff record, where no shopper browser is involved.

```php
apply_filters( 'woocommerce_fraud_protection_skip_session_verify', SuppliedDecision|false $supplied_decision, string $source, array $request_data, string $session_id );
```

| Parameter | Description |
|-----------|-------------|
| `$supplied_decision` | `false`, or the decision an earlier callback supplied. |
| `$source` | The `$source` of the `verify_session()` call (see [SessionVerifier](#verify_session)). |
| `$request_data` | The `$request_data` of the `verify_session()` call. |
| `$session_id` | The normalized session ID submitted with the request being verified. |

Return a [`SuppliedDecision`](#supplieddecision) to skip verification; the decision is enforced as if the verification had returned it. Merchant rules still apply: the earlier verification may have run before the attempt's final details, such as the billing email, existed, so a rule that matches the current request replaces the supplied decision (since 0.4.0), unless the `SuppliedDecision` was created with `$apply_merchant_rules` set to `false`. Return the incoming value when you have nothing to supply. A later callback can replace your result. Any other value, a `SuppliedDecision` whose decision is not in `FraudDecision::ACTIONABLE`, or a callback that throws, verifies normally.

Supply a decision only to the attempt that received it: key your record by evidence your server produced in the earlier request, and use it once. [`GatewayRequestVerifier`](#gatewayrequestverifier) does this for a gateway's own requests; use the filter directly only for flows it does not cover. Since 0.1.0; returns a `SuppliedDecision` since 0.1.9.

### woocommerce_fraud_protection_register_native_integrations

Action. Lets extensions that are not payment gateways declare native integrations. Since 0.4.0.

```php
do_action( 'woocommerce_fraud_protection_register_native_integrations', NativeIntegrationRegistry $registry );
```

Call [`$registry->register()`](#nativeintegrationregistry) from your callback, under your own plugin slug. Hook the action while your plugin loads. It fires only while Fraud Protection is active, at most once per request, the first time the plugin needs the declarations, inside a hook callback after WordPress `init`. A callback that throws stops the action: the registrations made before it count, and the later ones are skipped. See the [integration guide](integration-guide.md#other-extensions) for the declaration.

### woocommerce_fraud_protection_automated_decision

Filter. Changes the decision received for a verification before it is enforced, for example to always allow trusted customers. Since 0.1.0; named `woocommerce_fraud_protection_decision` before 0.1.6.

```php
apply_filters( 'woocommerce_fraud_protection_automated_decision', FraudDecision $decision, array $session_data );
```

`$decision` is `FraudDecision::Allow` or `FraudDecision::Block`; return one of the two. Any other value keeps the received decision, and so does a callback that throws. `$session_data` is the data the verification collected, including `verify_result`: an array with `risk_score` (`float|null`, informational only and subject to change, so do not build thresholds on it) and `payment_method` (the gateway ID).

The filter does not run when a merchant rule decided the verification; see `woocommerce_fraud_protection_rule_applied`. When automatic protection is turned off in the settings, a Block returned by the filter is not enforced either. Neither is a Block returned for a payment that its gateway reports in test mode, unless [`woocommerce_fraud_protection_block_test_mode_payments`](#woocommerce_fraud_protection_block_test_mode_payments) returns `true`.

```php
use Automattic\WooCommerce\FraudProtection\Schemas\FraudDecision;

add_filter(
	'woocommerce_fraud_protection_automated_decision',
	function ( $decision ) {
		if ( FraudDecision::Block === $decision && current_user_can( 'manage_woocommerce' ) ) {
			return FraudDecision::Allow;
		}
		return $decision;
	}
);
```

### woocommerce_fraud_protection_block_test_mode_payments

Filter. Decides whether automatic blocking applies to a payment that its gateway reports in test mode. Since 0.4.1.

```php
apply_filters( 'woocommerce_fraud_protection_block_test_mode_payments', bool $block, array $session_data );
```

By default, automatic blocking doesn't apply to test mode payments, so automated checkout tests can run while the gateway is in test mode. A flagged test mode payment is allowed, and the Payment activity list shows it as **Allowed, test mode**. A payment counts as a test mode payment when its resolved payment data has `PaymentMode::Test` as its transaction mode (see [`PaymentMethodData`](#paymentmethoddata)). Return `true` to block flagged test mode payments as if they were live, for example to test automatic blocking itself.

The filter runs only for a test mode payment that automatic blocking would otherwise block: after `woocommerce_fraud_protection_automated_decision`, and only while automatic protection is on. `$block` is `false`, and `$session_data` is the same array that `woocommerce_fraud_protection_automated_decision` receives. A value that isn't a boolean, or a callback that throws, leaves the payment unblocked. Merchant block rules apply in test mode either way.

```php
add_filter( 'woocommerce_fraud_protection_block_test_mode_payments', '__return_true' );
```

### woocommerce_fraud_protection_rule_applied

Action. Fires when a merchant rule decided a verification, superseding the automated decision or a decision supplied through `woocommerce_fraud_protection_skip_session_verify`. Since 0.1.6; fires for supplied decisions since 0.4.0.

```php
do_action( 'woocommerce_fraud_protection_rule_applied', int $rule_id, FraudDecision $applied_decision, FraudDecision $received_decision, array $session_data );
```

`$applied_decision` is the rule's action, which is enforced; `$received_decision` is the automated or supplied decision it replaced; `$session_data` has the same shape as in `woocommerce_fraud_protection_automated_decision`. A callback that throws is logged and does not change the decision.

The action doesn't fire when verification fails with an unexpected error after a rule matched, including a rule that replaces a supplied decision: `SessionVerifier::verify_session()` still returns the rule's action, but the attempt isn't recorded. Don't treat the action as a complete record of rule outcomes.

```php
add_action(
	'woocommerce_fraud_protection_rule_applied',
	function ( $rule_id, $applied_decision ) {
		if ( FraudDecision::Block === $applied_decision ) {
			my_extension_count_rule_block( (int) $rule_id );
		}
	},
	10,
	2
);
```

### woocommerce_fraud_protection_script_attributes

Filter. Sets the attributes on the tags of the [shared scripts](integration-guide.md#shared-scripts), for example to exclude them from the script optimization of a caching or performance plugin. Since 0.4.0.

```php
apply_filters( 'woocommerce_fraud_protection_script_attributes', array $added_attributes, string $tag_id );
```

| Parameter | Description |
|-----------|-------------|
| `$added_attributes` | The attributes to add, keyed by name. By default, `nowprocket` and `data-no-minify="1"` exclude the scripts from WP Rocket's delayed execution and minification, and `nitro-exclude` excludes them from NitroPack's optimization. |
| `$tag_id` | The `id` of the script tag: `wc-fraud-protection-blackbox-js` for the Blackbox SDK, `wc-fraud-protection-blackbox-init-js` for the init script, or `wc-fraud-protection-blackbox-init-js-extra` for the inline configuration that the init script reads. |

Return an array of attribute names and scalar values. The returned attributes replace the ones the tag already has, such as a `type` that WordPress or another plugin set, whatever the letter case of the existing name. Names are case-insensitive in the returned array too: when it spells a name in more than one way, the last entry wins. A `true` value sets the attribute without a value, and `false` removes it. Remove a default attribute from the array to stop adding it. `id` and `src` cannot be set, and entries whose name is not a valid attribute name or whose value is not scalar are skipped. Any other value, or a callback that throws, adds the default attributes.

Do not let an optimization plugin combine, minify, defer or delay the shared scripts, and do not set a `type` that stops them from running: a copy can serve an outdated Blackbox SDK, and a delayed or disabled script can leave a payment request without a session ID. Such a request is still verified, with less data.

```php
add_filter(
	'woocommerce_fraud_protection_script_attributes',
	function ( $added_attributes ) {
		$added_attributes['data-cfasync'] = 'false';
		return $added_attributes;
	}
);
```

### woocommerce_payment_gateway_supports

WooCommerce's own filter, applied by `WC_Payment_Gateway::supports()`. The plugin reads gateway feature declarations through `supports()`, so a callback at a late priority can force the answer. For example, a site can withdraw a declaration for a gateway release whose native integration is broken:

```php
add_filter(
	'woocommerce_payment_gateway_supports',
	function ( $supports, $feature, $gateway ) {
		if ( 'fraud_protection_checkout' === $feature && 'my_gateway' === $gateway->id ) {
			return false;
		}
		return $supports;
	},
	100,
	3
);
```

## Browser API

### window.wcFraudProtection

On pages where the shared scripts loaded, through `BlackboxScriptHandler::request_scripts()` or `register_scripts_for()`, `window.wcFraudProtection` holds `config`, `takeSessionId()`, `prepareSessionId()`, `takePreparedSessionId()` and `addSessionIdToExtensions()` by the time a script that depends on `wc-fraud-protection-blackbox-init` runs; without the Blackbox SDK they hand out no session ID. `acquireSessionId()` and `reset()` are added only when the SDK loaded, which it may not do, for example when a content blocker stops it. Check for each method when you call it, and send the request without a session ID when it is missing.

| Member | Description |
|--------|-------------|
| `takeSessionId(): Promise<string>` | Sends the shopper's latest session data, then resolves to a session ID for one payment attempt, or to an empty string when no session ID is available, including without the SDK; it never rejects. Call it when the payment attempt starts, not ahead of time, so the session includes the shopper's activity up to that point. This is a network request: it resolves when the send completes, or after at most 3 seconds. Where that delay matters, use `prepareSessionId()` and `takePreparedSessionId()`, which don't wait. After handing out an ID, it starts a fresh session for the next attempt, so no `reset()` call is needed. Use it for code that can wait for a promise. Since 0.4.0. |
| `acquireSessionId(): Promise<string>` | Sends the shopper's latest session data, then resolves to a session ID, or to an empty string when no session ID is available. A slow or failed send still resolves to the session ID when one exists. Each session ID is returned at most once: when the only one available was already returned, a fresh session is started, and the result is an empty string if it does not arrive in time. Call it when the payment attempt starts, not ahead of time, so the session includes the shopper's activity up to that point. It resolves within a few seconds. Call `reset()` after the attempt that used it. |
| `reset(): void` | Starts a fresh session for the next payment attempt. Call it after each attempt that used `acquireSessionId()`. |
| `prepareSessionId(): void` | For code that must add the session ID synchronously: call it once when the payment surface is set up, and a session ID is kept ready for `takePreparedSessionId()`. A prepared ID that gets too old is replaced on the shopper's next activity. Calling it again does nothing. |
| `takePreparedSessionId(): string` | Hands out the prepared session ID for one payment attempt, or an empty string when none is ready. It returns immediately: it hands out the ID that `prepareSessionId()` fetched in the background, and starts the next session without blocking. The same ID is never returned twice, and a fresh session starts for the next attempt, so no `reset()` call is needed. Call it for each payment attempt; never keep an ID for a later one. |
| `addSessionIdToExtensions( extensions: object ): object` | For a Store API request whose extension data is built synchronously, such as an express button's. Returns a copy of `extensions` with the ID from `takePreparedSessionId()` under the `woocommerce/fraud-protection` namespace, as `blackbox_session_id`. It always replaces a session ID already in the data, so an earlier attempt's ID is never sent again; when no session ID is ready, the copy reports why instead. A value that is not an object is returned unchanged. Since 0.4.0. |
| `config.sessionIdField` | The name of the request field for the session ID: `SessionVerifier::SESSION_ID_FIELD`. The other `config` entries are internal. |

A session ID belongs to one payment attempt: verify each ID only once. The [integration guide](integration-guide.md#2-send-the-session-id) shows `takeSessionId()`, and its [express checkout section](integration-guide.md#express-checkout) shows `prepareSessionId()` and `addSessionIdToExtensions()`.

### Script handles

| Handle | Description |
|--------|-------------|
| `wc-fraud-protection-blackbox-init` | Sets up `window.wcFraudProtection`. Use it as a dependency of your integration script; `BlackboxScriptHandler::register_scripts_for()` adds it for you. |
| `wc-fraud-protection-pay-for-order` | Adds the session ID to the `#order_review` form on submission. Enqueue it with `BlackboxScriptHandler::request_pay_for_order_script()`. |

Your own integration script is yours to register, from your plugin's URL and with your plugin's version.

### Where the server reads the session ID

| Request | Where the session ID goes |
|---------|---------------------------|
| A classic form or AJAX request | The field named by `config.sessionIdField` (`wc_fraud_protection_session_id`). Your server code reads it and passes it to `verify_session()`. |
| A Store API checkout (`/wc/store/v1/checkout` and `/wc/store/v1/checkout/{order_id}`) | The request's extension data, under the `woocommerce/fraud-protection` namespace, as `blackbox_session_id`. The plugin reads and verifies it. |

On the shortcode checkout, the plugin adds the `config.sessionIdField` field to the form when the shopper places the order, and removes it when the checkout request completes. A request of yours that serializes the form in that time sends the field too. Sending it doesn't use the session ID up; verifying it does.

A Store API checkout sent without the plugin's checkout scripts, such as an order placed by your own block-based payment button, carries the session ID like this. Code that builds the extension data synchronously can use `addSessionIdToExtensions()` instead:

```js
fetch( '/wp-json/wc/store/v1/checkout', {
	method: 'POST',
	headers: { 'Content-Type': 'application/json', Nonce: storeApiNonce },
	body: JSON.stringify( {
		payment_method: 'my_gateway',
		billing_address: billingAddress,
		extensions: {
			'woocommerce/fraud-protection': { blackbox_session_id: sessionId },
		},
	} ),
} );
```

## WP-CLI

`wp wc fraud-protection status` shows the plugin's local status.

`wp --user=<admin> wc fraud-protection connection create` connects the site to WordPress.com, which the plugin needs to analyze payment attempts. It creates a site connection, without connecting a user account. Connecting accepts the [WordPress.com Terms of Service](https://wordpress.com/tos/) on behalf of the site owner, so the command asks for confirmation first; pass `--yes` to accept without the prompt. WordPress.com must be able to reach the site. The command fails when WordPress.com doesn't confirm that the new or existing connection works.

`wp wc fraud-protection connection status` checks the connection with WordPress.com and shows its `status`, `type` and `site_id`. The status is `connected`, `unconfirmed` (the site has connection data, but WordPress.com rejected it or couldn't be reached) or `not_connected`. Use `--field=status` in scripts:

```bash
$ wp wc fraud-protection connection status --field=status
connected
```

`wp --user=<admin> wc fraud-protection connection delete` disconnects the site. The connection is shared, so this also stops the other plugins that use it, such as Jetpack or WooPayments, and disconnects every user account. The command lists the affected plugins and users and asks for confirmation; pass `--yes` to skip the prompt. To replace a connection that stays `unconfirmed`, run `connection delete` and then `connection create`; users have to connect their accounts again. Don't run it on a copy of another site, because it can disconnect the original. It stops without changing anything when the hosting environment or the `JETPACK_BLOG_TOKEN` constant supplies the connection data, because it can't remove that data.

Put `--user` before the command name, because some environments run WP-CLI in a strict mode that rejects global arguments after it.

`wp wc fraud-protection native-integrations list` lists the feature declarations of the registered gateways, then the integration declarations registered through `woocommerce_fraud_protection_register_native_integrations`, with one row per declared feature or integration:

| Field | Value |
|-------|-------|
| `type` | `gateway` or `extension` |
| `id` | The gateway ID, or the plugin slug the extension declares under |
| `integration` | The `FraudProtectionFeature` or `FraudProtectionIntegration` string. Gateway rows list only known `FraudProtectionFeature` strings. Extension rows list unknown strings too, so a misspelled extension declaration shows up. |

It accepts the standard `--format` (`table`, `csv`, `json`, `yaml`, `count`) and `--fields` options:

```bash
$ wp wc fraud-protection native-integrations list
+-----------+---------------------------+-----------------------------------+
| type      | id                        | integration                       |
+-----------+---------------------------+-----------------------------------+
| gateway   | fp_example                | fraud_protection_payment_data     |
| gateway   | fp_example                | fraud_protection_checkout         |
| gateway   | fp_example                | fraud_protection_express_checkout |
| extension | woocommerce-subscriptions | change_payment_method             |
+-----------+---------------------------+-----------------------------------+
```

Pass `--id` with a gateway ID or plugin slug to print only the features or integrations declared under it, one per line. The output is empty when nothing is declared under it, and `--format` and `--fields` are ignored:

```bash
$ wp wc fraud-protection native-integrations list --id=woocommerce-subscriptions
change_payment_method
```
