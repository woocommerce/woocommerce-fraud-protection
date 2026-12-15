# 5. Reviewing changes

The first four chapters explained how checkouts, gateways and the plugin work. This chapter turns that knowledge into a review practice. It's built from the findings of past code reviews on this repository: what was caught, what would have gone wrong, and the knowledge needed to catch it.

Use it in two ways:

- **Before you open a pull request**, walk through the questions for the areas your change touches.
- **When you review one**, use the case studies to recognize the patterns.

## Contents

- [Two mental models](#two-mental-models)
- [Reproduce, don't just read](#reproduce-dont-just-read)
- [Case studies](#case-studies)
- [Reviewer questions by area](#reviewer-questions-by-area)

## Two mental models

Almost every serious finding comes back to one of two ideas.

### A decision belongs to one attempt, and an attempt can span several requests

A payment attempt isn't one HTTP request. It can be a create-order AJAX call, a 3-D Secure challenge in the browser, and a final form post, with the shopper able to change things in between. So:

- every place where a decision is **reused** must be tied to evidence that proves it's the same attempt: a server-created reference, the exact card, the exact intent, the same cart;
- that evidence must be **invalidated** when the instrument, intent, order or session changes;
- a reuse record must store the **decision**, not just "this was verified", or a block can come back as an allow;
- the browser's **session ID** follows the same rule: one per attempt, reset after any step that ends the attempt.

### The plugin runs inside other people's code

The plugin is a guest in every request it touches:

- other plugins add checkout templates, AJAX senders, session handlers and payment flows;
- stores run old MySQL versions, persistent object caches, and custom WooCommerce setups;
- as a must-use plugin, the plugin loads even when WordPress's version checks would have stopped it;
- shoppers enter non-ASCII names, and requests carry whatever a script decided to send.

Code that's correct for the default WooCommerce store, with the default theme and a test gateway, is often wrong somewhere else.

## Reproduce, don't just read

The most serious findings in past reviews came from **running the flow against the real thing**, not from reading the diff:

- a PayPal replay that turned a block into an allow ([#73](https://github.com/woocommerce/woocommerce-fraud-protection/pull/73)), found in PayPal's sandbox;
- a card swapped on a Stripe setup intent after the verified step ([#187](https://github.com/woocommerce/woocommerce-fraud-protection/pull/187)), found with Stripe test mode and its client API;
- a stale setup intent carried in a later request ([#189](https://github.com/woocommerce/woocommerce-fraud-protection/pull/189));
- a diagnostic reason lost when the SDK was blocked ([#180](https://github.com/woocommerce/woocommerce-fraud-protection/pull/180));
- an extra submission when a checkout request used `global: false` or a `FormData` body ([#183](https://github.com/woocommerce/woocommerce-fraud-protection/pull/183));
- a migration recorded as successful after a forced `ALTER` failure ([#77](https://github.com/woocommerce/woocommerce-fraud-protection/pull/77));
- a PayPal free trial with card fields on the Checkout block that verified the same attempt twice ([#195](https://github.com/woocommerce/woocommerce-fraud-protection/pull/195)), found by testing a free trial rather than a one-off payment;
- a Kustom retry that lost its session ID after WooCommerce rejected the first attempt, and a switch to Cash on delivery that reused Kustom's ID ([#198](https://github.com/woocommerce/woocommerce-fraud-protection/pull/198)), found on a test site with Kustom's playground environment.

Techniques that pay off:

- **Use real gateways in test mode.** Stripe test mode, WooPayments dev mode and the PayPal sandbox exercise intents, 3-D Secure and redirects that a dummy gateway skips.
- **Change things mid-attempt.** Swap the card after the first request, change the cart, switch from PayPal to an express button, click twice.
- **Break the dependencies.** Block `blackbox-api.wp.com` in the browser, disconnect Jetpack, return errors from [`pre_http_request`](https://developer.wordpress.org/reference/hooks/pre_http_request/), make [`dbDelta`](https://developer.wordpress.org/reference/functions/dbdelta/) fail, rename a table so its queries fail.
- **Delay the gateway.** Many gateways intercept the submission, do async work, and submit again seconds later. Code that assumes the form posts right away breaks there.
- **Keep the shopper on the page.** Simulate a gateway that shows the result inline: add a jQuery `submit` handler that calls `preventDefault()` and `unblock()`, then pay again. Also go back and forward to restore the page from the back-forward cache.
- **Use another checkout.** Try the classic checkout, the block checkout, a custom template, Pay for order, Add payment method, and express buttons on product and cart pages.

## Case studies

Each case shows a real finding, what would have gone wrong, and the knowledge that catches it.

### A stored "verified" flag replayed a block as an allow ([#73](https://github.com/woocommerce/woocommerce-fraud-protection/pull/73))

- **The change:** The PayPal compatibility layer remembered that an attempt's session had been verified at PayPal's create-order request, so the final checkout could skip verification.
- **The problem:** It stored "verified" whatever the verdict was. A shopper blocked at create-order could complete the purchase through PayPal's other flow, which creates the PayPal order on the server without the create-order request, and skip the final verification.
- **What catches it:** Knowing that PayPal Payments has several completion paths, and the rule that a reuse record stores the *decision* and is bound to the PayPal order that was scored.

### An earlier block answered by a kept allow ([#188](https://github.com/woocommerce/woocommerce-fraud-protection/pull/188))

- **The change:** PayPal's decision reuse answered the skip filter from its record.
- **The problem:** It answered over whatever an earlier `woocommerce_fraud_protection_skip_session_verify` callback had returned. When that callback had supplied a block for the same attempt and the record held an allow, the submission went through.
- **What catches it:** The skip filter is a chain, and a later callback must not turn an earlier block into an allow. The fix kept an earlier `Block` and still used up the record. Since the PayPal decisions moved to `GatewayRequestVerifier`, an earlier callback's value always stands.

### A card swapped after the verified step ([#187](https://github.com/woocommerce/woocommerce-fraud-protection/pull/187))

- **The change:** Stripe's setup-intent request was verified, and the final Add payment method form post reused the decision.
- **The problem:** Stripe's client API can attach a different card to the same setup intent before the form posts. A 3-D Secure card got an allow, the intent was switched to another card before authentication, and the second card was saved on the first card's allow.
- **What catches it:** Knowing that the setup intent is created and confirmed in an AJAX request before the form post, that the browser receives its client secret and can attach another card with it, and that a reused decision must be bound to the exact card.

### The same session ID scored two cards ([#187](https://github.com/woocommerce/woocommerce-fraud-protection/pull/187))

- **The change:** After a blocked setup-intent request, Stripe left the form open with the session ID field still in it.
- **The problem:** The next submission skipped acquiring a new ID, and the request sent the already-verified one. Two cards were scored against one session, which is exactly what card testers do.
- **What catches it:** After any step that ends an attempt without completing it, remove the attempt's fields and reset. After a successful intermediate step, keep them for the same attempt's final post.

### The right resolver in the wrong request ([#189](https://github.com/woocommerce/woocommerce-fraud-protection/pull/189))

- **The change:** The Stripe payment-data resolver read the setup intent posted with the request to find the card.
- **The problem:** The resolver runs in two requests: the setup-intent AJAX call and the final form post. In the AJAX call, a `wc-stripe-setup-intent` field from an *earlier* intent could be present, while Stripe processed the new card in `wc-stripe-payment-method`. The older card was scored, and the new one was saved on its allow.
- **What catches it:** Asking, for each field, which request makes it authoritative. The fix reads the setup intent only on the final form.

### Reused because no difference was found ([#190](https://github.com/woocommerce/woocommerce-fraud-protection/pull/190))

- **The change:** The Stripe and WooPayments setup-intent layers supplied a kept allow to the Add payment method form post unless the posted setup intent held another payment method.
- **The problem:** "Not proven different" isn't "proven the same". When the form posted no setup intent, or reading it from the provider failed, the check found no mismatch and reused the allow, although nothing confirmed that the card being saved was the one verified.
- **What catches it:** Reuse needs positive evidence. The layers now keep the decision through `GatewayRequestVerifier` with the verified payment method as the reference, and their reference readers return it only after reading the posted setup intent from the provider. Any failure returns no reference, and the form post is verified.

### A cleanup ran before the gateway submitted ([#180](https://github.com/woocommerce/woocommerce-fraud-protection/pull/180))

- **The change:** Without a session ID, the Pay for order and Add payment method scripts removed their fields right after re-submitting the form.
- **The problem:** Stripe intercepts the submission, creates the payment method, and submits the form later. By then the reason field was gone, so the server recorded `unknown` instead of `sdk_unavailable`.
- **What catches it:** Never assume the form posts right after your handler. Test with a gateway that submits seconds later.

### A request the tracker couldn't see ([#183](https://github.com/woocommerce/woocommerce-fraud-protection/pull/183))

- **The change:** The classic checkout script tracked the checkout request through jQuery's global `ajaxSend` and `ajaxComplete` events and read its body as a string.
- **The problem:** A request sent with `global: false` fires no global events, and some checkouts send `FormData` or `URLSearchParams` bodies. The result was an extra submission.
- **What catches it:** Knowing that third-party checkouts send `?wc-ajax=checkout` in different ways, and using per-request callbacks that handle every body type.

### A shared slot left empty ([#179](https://github.com/woocommerce/woocommerce-fraud-protection/pull/179))

- **The change:** Express buttons took a prepared session ID from a single slot.
- **The problem:** If a shopper started PayPal (which took the prepared ID), cancelled, and then used Apple Pay, the slot was empty and later express attempts went out without a session.
- **What catches it:** Several payment flows on one page share one single-use slot. Switching flows must prepare a new ID.

### A form check used up the session ID ([#195](https://github.com/woocommerce/woocommerce-fraud-protection/pull/195))

- **The change:** `ShortcodeCheckoutProtector` attached its verifier from `woocommerce_checkout_process`, to verify only during a checkout.
- **The problem:** Mercado Pago's fast payment flow posts the checkout form to `?wc-ajax=mp_validate_checkout` first, which fires the checkout validation hooks without creating an order. The plugin verified the session there, so the real checkout request that followed, with the same ID, was verified with an ID that an earlier verification had already used.
- **What catches it:** The validation hooks don't mean a checkout: gateways fire them to check the form. Only `WC_Checkout::process_checkout()` fires `woocommerce_before_checkout_process`, so the verifier now starts there. Test with a gateway that checks the form before its own flow.

### A stricter single use broke decision reuse ([#195](https://github.com/woocommerce/woocommerce-fraud-protection/pull/195))

- **The change:** `acquireSessionIdResult()` stopped returning an ID it had already handed out, so a flow that missed a `reset()` couldn't send a used ID again.
- **The problem:** Some attempts *need* the same ID twice. The checkout that completes a PayPal setup-token or vault-order request reuses that request's decision only when it sends the same ID; with the change, it got a new ID and verified the same attempt again. The review found a second case: on the Checkout block, PayPal's card fields create the setup token for a free trial *after* the checkout has acquired its ID, so the setup-token request got a new one.
- **What catches it:** List every request of the attempt, in the order the browser sends them, before tightening single use. The fix hands a successful request's ID over to the next acquisition only, and lets a PayPal request sent while the block is processing reuse the checkout's ID. Test free trials and saved PayPal accounts, not only one-off payments. Later, [#217](https://github.com/woocommerce/woocommerce-fraud-protection/pull/217) removed the hand-over: PayPal decisions are now reused through the PayPal order or a free trial's payment token, so the checkout gets its own session ID.

### A hand-over taken by the wrong payment ([#195](https://github.com/woocommerce/woocommerce-fraud-protection/pull/195))

- **The change:** After a successful setup-token or vault-order request, `paypal-express.js` handed its session ID over to the next acquisition, and reset the session when the shopper moved to another gateway.
- **The problem:** On the classic checkout, `shortcode-checkout.js` binds its `checkout_place_order` handler when it loads, and `paypal-express.js` binds its gateway watcher only after a PayPal request. So a checkout placed with another gateway acquired its ID, and took the hand-over, before the reset ran. Separately, any readable response without `"success": false`, such as `{}`, counted as a success and handed its ID over.
- **What catches it:** Handler order follows binding order, and binding order follows script and request timing. Check the condition when the ID is used, not when it was handed over. Treat only an explicit success as one. (The hand-over no longer exists; see the case above.)

### Submits that fired no submit event ([#196](https://github.com/woocommerce/woocommerce-fraud-protection/pull/196))

- **The change:** `pay-for-order.js` held the Pay for order form in a capture-phase `submit` listener.
- **The problem:** Square's Apple Pay, Google Pay and Cash App Pay buttons submit the form with jQuery's `trigger( 'submit' )`, which runs the jQuery handlers and then calls the native `submit()`. That fires no `submit` event, so these payments went out without a session ID. The first version of the fix added a jQuery handler that threw when `config` was missing, which would have stopped `trigger()` before the native `submit()`, so the payment would never have been posted.
- **What catches it:** Knowing how jQuery's `trigger()` submits a form, and that an exception in a jQuery handler stops it. A handler on that path must never throw, and can't hold the submit.

### An order request built without the form ([#197](https://github.com/woocommerce/woocommerce-fraud-protection/pull/197))

- **The change:** Express buttons were covered through the extension-data filters of the gateways that place their orders through the Store API.
- **The problem:** Square's wallet buttons post the order to Square's own `?wc-ajax=square_digital_wallet_process_checkout`, which runs the classic checkout process with data from the wallet. `ShortcodeCheckoutProtector` verified those payments, but without a session ID, because no script touched the request.
- **What catches it:** For each payment button, find the request that places the order and check what adds the session ID to it. A gateway's own endpoint can still run WooCommerce's checkout.

### A template that skipped the enqueue hooks ([#198](https://github.com/woocommerce/woocommerce-fraud-protection/pull/198))

- **The change:** `ShortcodeCheckoutProtector` loads its script from `woocommerce_checkout_before_order_review` and `woocommerce_checkout_order_review`.
- **The problem:** Kustom's embedded checkout template replaces `form-checkout.php` and fires neither, so its classic checkout requests had no session ID. It also posts the form from its iframe callback without a submit event, so `checkout_place_order` never fires.
- **What catches it:** Custom checkout templates don't fire every hook. Test the gateways that render their own checkout, and know which script path covers a request that skips the submit event (here, the AJAX prefilter).

### Marked as used before it was used ([#198](https://github.com/woocommerce/woocommerce-fraud-protection/pull/198))

- **The change:** On the Checkout block, Kustom's servers place the order, so the browser never learns that its ID was used. `KustomCompat` recorded each Kustom request's session ID as sent when it read the request, and sent a later request with the same ID on with `not_ready`.
- **The problem:** WooCommerce can reject an order before verification, for example in order validation or stock reservation. The ID was already recorded, so the retry of the same attempt lost its session ID. Found by rejecting the first attempt on `woocommerce_checkout_validate_order_before_payment` on a test site.
- **What catches it:** Record single-use state where the use happens. The ID is now recorded on `woocommerce_store_api_checkout_order_processed`, right before verification, and still before a block can stop the request.

### Another payment method inherited the ID ([#198](https://github.com/woocommerce/woocommerce-fraud-protection/pull/198))

- **The change:** `KustomCompat` kept each session ID to one Kustom attempt.
- **The problem:** After a blocked Kustom payment, the shopper could switch to Cash on delivery without reloading the page. That submission sent the same session ID, because the browser had never been told to reset it.
- **What catches it:** When the browser isn't told about an attempt, the server has to enforce single use for every payment method on the page, not only the one that used the ID. The fix sends any Checkout block request that carries a Kustom attempt's ID on with `not_ready`. A later change tells the browser as well: the Store API cart data carries the used ID, and the script starts a new session when it sees it, so the next attempt is verified with a session.

### A refresh that wrote to the cart ([#200](https://github.com/woocommerce/woocommerce-fraud-protection/pull/200))

- **The change:** To learn that Kustom had used its session ID, `kustom-blocks-checkout.js` refreshed the cart through `extensionCartUpdate` each time the shopper came back from Kustom's iframe.
- **The problem:** That's a Store API write (`POST cart/extensions`), and Kustom updates or fetches its order through its API on every one. A shopper who only clicked back on the page triggered calls to Kustom. The guard added against parallel refreshes also dropped a return that came during a pending request, and that pending response could be older than the attempt, so the used ID stayed prepared.
- **What catches it:** Store API writes run other extensions' hooks. To read state, use a `GET` request and don't write the response to the store. A guard against parallel requests must queue a later one that can see newer state, not drop it.

### A payment that stayed on the page ([#205](https://github.com/woocommerce/woocommerce-fraud-protection/pull/205))

- **The change:** `pay-for-order.js` added the session ID on the first submit and let every later submit through with it, because the Pay for order form posts normally and a payment ends with a page load.
- **The problem:** Some payments end on the same page: a card declined inline, or a payment window the shopper closes. The browser can also restore the page from the back-forward cache with its fields. The shopper's next try sent the ID already used by the earlier attempt. The first version of the fix counted any trusted click in the form as the shopper's, so a gateway that clicked the Pay button from a script right after the shopper clicked a field would have started a new attempt in the middle of its own.
- **What catches it:** Don't assume a form post leaves the page. Tell the shopper's new attempt from a gateway completing the current one with evidence a script can't fake: a trusted submit in the same task as a trusted click on a submit button, or Enter in an input field. Drop the fields on `pageshow` with `persisted`. For submits the browser can't classify, such as jQuery's `trigger()`, the server keeps a bounded list of the IDs it already verified for the order.

### A used-ID check that hid the ID from the skip filter ([#205](https://github.com/woocommerce/woocommerce-fraud-protection/pull/205))

- **The change:** `PayForOrderProtector` treated a submitted session ID as used when it matched the session ID stored on the order.
- **The problem:** Other flows write that order meta. An extension can verify the attempt in its own request with the order ID, then supply that decision through `woocommerce_fraud_protection_skip_session_verify` when the form posts the same ID. The protector sent an empty ID instead, so the filter missed its decision and the attempt was verified again.
- **What catches it:** Single-use bookkeeping must read a record that only the checking code writes. A value written by several flows means "the latest verification", not "this protector already used it". The fix checks only the protector's own list of the IDs that earlier Pay for order submissions sent, in `_wc_fraud_protection_pay_for_order_used_session_ids`.

### A side write that rode on WooCommerce's save ([#205](https://github.com/woocommerce/woocommerce-fraud-protection/pull/205))

- **The change:** The list of used IDs was written through the order passed to `woocommerce_before_pay_action`.
- **The problem:** WooCommerce saves that order before it processes the payment, so a failed meta write stayed pending on it and was retried by that save. Writing through a second `wc_get_order()` wasn't enough: with the WooCommerce order tables, both instances come from the orders cache and can share their metadata entries, so an update changed the hook's order too.
- **What catches it:** Know what WooCommerce does with the object a hook passes after your callback returns. Write side records through a fresh instance that reads its metadata again (`read_meta_data( true )`), so a failure can't leak into the core save. Test with the order tables on.

### A callback that could stop the payment it watched ([#215](https://github.com/woocommerce/woocommerce-fraud-protection/pull/215))

- **The change:** For PayPal's Pay Now orders, `PayPalCompat` stores the session ID of the create-order verification on the order from `woocommerce_paypal_payments_woocommerce_order_created_from_cart`.
- **The problem:** PayPal Payments takes the payment right after that action. The callback read the WooCommerce session and the order's payment method outside any `try`, so an exception there would have stopped the payment of an order that already existed, instead of only leaving it without a stored session ID.
- **What catches it:** Know what the other plugin does right after your hook. A callback on a hook that runs just before a payment must never throw: wrap all of it, log, and let the payment go on. Failing open applies to the gateway's flow too, not only to the decision.

### A cart hash taken after the cart could change ([#215](https://github.com/woocommerce/woocommerce-fraud-protection/pull/215))

- **The change:** `GatewayRequestVerifier` keeps a hash of the cart items with each kept decision, so a submission whose items changed is verified again.
- **The problem:** The hash was taken when the gateway called `reuse_decision_for()`, not when the request was verified. For PayPal, that call comes when PayPal Payments reports the order it created, after other code could change the items. The record could then describe a cart that was never verified.
- **What catches it:** Capture the evidence at the moment of the decision, and carry it to where the record is written. Ask what can run between the verification and the write.

### Two records where one used to decide ([#215](https://github.com/woocommerce/woocommerce-fraud-protection/pull/215))

- **The change:** The PayPal order decisions moved to `GatewayRequestVerifier`, while setup-token decisions stayed in their own record for a later pull request.
- **The problem:** The old single record meant that each PayPal verification replaced the decision of the one before. After the split, a create-order verification left an earlier setup-token decision in place, so an old setup-token `Block` could still stop the checkout of a later, allowed PayPal order, and the other way round.
- **What catches it:** When a refactor splits one record into several, write down what the single record guaranteed for free (here, "the latest PayPal verification decides the attempt") and keep it across all of them. Each PayPal verification now discards the kept PayPal decision.

### A declaration that split verification from reuse ([#215](https://github.com/woocommerce/woocommerce-fraud-protection/pull/215))

- **The change:** The PayPal reference reader was registered with the `fraud_protection_checkout` feature, so it stood aside when the submission's gateway or the main PayPal gateway declared it.
- **The problem:** `PayPalCompat` verifies PayPal's requests unless the *main* gateway declares the feature. When only another PayPal gateway, such as `ppcp-credit-card-gateway`, declared it, the request was still verified, but the checkout didn't reuse the decision, so the attempt was verified twice. An earlier fix had solved this for the old record, and the move brought it back.
- **What catches it:** The code that keeps a decision and the code that reuses it must stand aside on exactly the same condition. When you replace a component, read its history: earlier fixes are requirements the new code must keep.

### A free-trial decision reused through another gateway ([#217](https://github.com/woocommerce/woocommerce-fraud-protection/pull/217))

- **The change:** The PayPal layer kept the decision of a free trial's setup-token request with the payment token that PayPal Payments exchanged the setup token for, and the checkout reused the decision when that payment token was in the WooCommerce session.
- **The problem:** PayPal Payments completes a free trial with that token only through specific gateways. A shopper could stage a card that got an `Allow`, then complete the same free trial through the main PayPal gateway with a saved PayPal account, and the checkout would reuse the card's `Allow` for a payment method that was never verified.
- **What catches it:** A reference proves the attempt only if the gateway really uses it to complete *this* submission. Read the gateway's own selection logic and follow it in the reader. Where the plugin's check is stricter than the gateway's, the result is an extra verification, never a skipped one.

### A kept decision left for a second checkout ([#217](https://github.com/woocommerce/woocommerce-fraud-protection/pull/217))

- **The change:** Free-trial setup-token decisions moved to `GatewayRequestVerifier`.
- **The problem:** When an earlier `woocommerce_fraud_protection_skip_session_verify` callback had already decided the checkout, `GatewayRequestVerifier` returned early and left the kept decision in place, so a later checkout of the same free trial could still reuse it. The old record had been used up in that case.
- **What catches it:** Single use means the decision is used up by the submission that carries its reference, whether or not that submission applies it. Check every early return between matching a record and deleting it.

### A non-actionable decision leaked out ([#69](https://github.com/woocommerce/woocommerce-fraud-protection/pull/69))

- **The change:** A refactor removed the step that turned non-actionable decisions into `Allow`.
- **The problem:** `FraudDecision::Challenge` could reach the protectors, which can't enforce it.
- **What catches it:** A valid enum value isn't necessarily actionable. Only `FraudDecision::ACTIONABLE` may leave the decision handler.

### Fail-open allows that looked real ([#74](https://github.com/woocommerce/woocommerce-fraud-protection/pull/74))

- **The change:** Recording attempts in the sessions log.
- **The problem:** Transport and parsing failures produce a synthetic `Allow`, which was recorded like a real one. During an outage, the merchant's log would fill with fake allows.
- **What catches it:** Failing open is about enforcement. Records and logs must still tell "the service said allow" from "we couldn't ask". The fix added the `verify_error` trigger.

### A rule that bypassed every override ([#77](https://github.com/woocommerce/woocommerce-fraud-protection/pull/77))

- **The change:** Merchant rules decide before the automated decision filter and the automatic-protection setting.
- **The problem:** This was intended, but the docs still described the filter as the way to recover from any block, and extensions couldn't observe rule decisions at all.
- **What catches it:** Separating per-attempt automated verdicts from persistent merchant configuration. The fix added the `woocommerce_fraud_protection_rule_applied` action and renamed the filter to `woocommerce_fraud_protection_automated_decision`.

### A reused decision skipped the merchant's rules ([#188](https://github.com/woocommerce/woocommerce-fraud-protection/pull/188))

- **The change:** A submission that completes an attempt reused the decision of the gateway's earlier request through `woocommerce_fraud_protection_skip_session_verify`, and `SessionVerifier` returned it as it was.
- **The problem:** The earlier request can run before the attempt's final details exist. A payment request sent from the cart is verified before the shopper enters a billing email, so a block rule on that email never saw it, and the checkout went through on the reused allow. The first version of the fix recorded the rule's row with the session ID the browser sent with the final request, which nothing tied to the verification that produced the decision.
- **What catches it:** Merchant rules are persistent configuration, evaluated on every attempt, not part of the per-attempt verdict. Check them against the request that completes the attempt, and record only a session ID that came from the service's response. The one exception, a tender a cashier records in WooCommerce POS, opts out explicitly with `$apply_merchant_rules = false`, because no shopper is involved.

### An exemption tied to the wrong evidence ([#185](https://github.com/woocommerce/woocommerce-fraud-protection/pull/185))

- **The change:** Skipping verification for cash payments in WooCommerce POS only when the order was created in the POS.
- **The problem:** A customer can order online and pay at the till. That payment has no shopper browser either, and a simulated block stopped the cashier.
- **What catches it:** Pay for order can complete an order created anywhere. The evidence (a validated cashier token) is about *who records the payment*, not where the order came from.

### A migration that failed but said it succeeded ([#77](https://github.com/woocommerce/woocommerce-fraud-protection/pull/77))

- **The change:** A schema upgrade with [`dbDelta()`](https://developer.wordpress.org/reference/functions/dbdelta/).
- **The problem:** A failed `ALTER TABLE` was still stamped as the new schema version, so every later insert failed with "Unknown column". The error was also lost, because the next query clears [`$wpdb->last_error`](https://developer.wordpress.org/reference/classes/wpdb/).
- **What catches it:** `dbDelta()` doesn't reliably report failures. Verify the resulting columns and indexes before stamping the version, and capture errors immediately (or from `$EZSQL_ERROR`).

### A failed read that looked like no rules ([#206](https://github.com/woocommerce/woocommerce-fraud-protection/pull/206))

- **The change:** The new `payment-attempts` WP-CLI commands ([#202](https://github.com/woocommerce/woocommerce-fraud-protection/pull/202)) showed and filtered attempts by the merchant rules that target them, through the same ruleset read that checkout uses.
- **The problem:** [`$wpdb->get_results()`](https://developer.wordpress.org/reference/classes/wpdb/get_results/) returns an empty array when its query fails. `RuleStore::get_active_rules()` took that as "no rules" and cached it for five minutes. The lists showed attempts without their rules, and checkout read the same cache: on a store with a persistent object cache, one failed query switched every allow and block rule off for up to five minutes.
- **What catches it:** An empty result doesn't prove an empty table. Check `$wpdb->last_error`, and never cache a failure. The fix went where the failure was turned into data: `get_active_rules()` now throws, checkout still fails open through `RuleEvaluator`, the next attempt reads the rules again, and the lists report an error.

### An exact match that wasn't exact ([#209](https://github.com/woocommerce/woocommerce-fraud-protection/pull/209))

- **The change:** `wp wc fraud-protection payment-attempts delete <email>` deleted every attempt recorded with an email address, after asking "Delete N payment attempts?".
- **The problem:** The first version compared emails with SQL `=`, which follows the column's collation. Common collations ignore accents, so `jose@example.com` also matched `josé@example.com`, and the command would have deleted another shopper's attempts behind a confirmation that showed only a count. The existing "with/without rules" filter compared IPv6 addresses as text, too: MySQL writes `2001:db8:1:2:3:4::5` where PHP writes `2001:db8:1:2:3:4:0:5`, so an attempt could show a rule and still be filtered as having none.
- **What catches it:** SQL comparisons follow the database's rules, not PHP's. When a query must match what the PHP normalizer matches, compare bytes against the normalized value (`CAST(email AS BINARY)`) and compare IP addresses packed (`INET6_ATON()` on both sides). One set of expressions now serves the filters and `delete`, so `list --email` previews exactly what `delete` removes.

### A store-wide fatal from a container call ([#62](https://github.com/woocommerce/woocommerce-fraud-protection/pull/62))

- **The change:** Resolving the controller from [`wc_get_container()`](https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_container).
- **The problem:** Before WooCommerce 9.5, the container only resolved registered classes. On an older WooCommerce, the whole store would fatal, and as a must-use plugin, the `WC requires at least` header wouldn't stop it from loading.
- **What catches it:** Knowing when WooCommerce APIs appeared, and that must-use plugins bypass header checks. The fix raised the minimum and added a runtime version guard.

### A cached copy of the SDK that never updated ([#214](https://github.com/woocommerce/woocommerce-fraud-protection/pull/214))

- **The change:** `BlackboxScriptHandler` enqueued the SDK from its fixed URL like any other script.
- **The problem:** WP Rocket's Minify JavaScript saves a copy of external scripts, keyed on the URL, and never refreshes it. The SDK's URL never changes, so stores kept serving the build they first downloaded, and stores on NitroPack showed the same pattern. Delay JavaScript execution held the scripts until the shopper's first interaction, so they weren't ready when the payment surface needed a session.
- **What catches it:** Optimization plugins rewrite, delay and copy script tags. A script whose URL never changes but whose content does must opt out of them. The fix adds each plugin's documented opt-out attribute to the shared tags, including the inline configuration, and the `woocommerce_fraud_protection_script_attributes` filter covers other plugins.

### A deprecated class removed as cleanup ([#188](https://github.com/woocommerce/woocommerce-fraud-protection/pull/188))

- **The change:** Removing `LearningModeContext`, which was deprecated in 0.2.2, when the learning-mode filter stopped running.
- **The problem:** It was public from 0.2.0 and had shipped in every release up to 0.3.3. Code that still referenced it would fail with a class-not-found error after an update.
- **What catches it:** Released public API stays compatible, deprecated parts included. The class stays, and the API reference says why.

## Reviewer questions by area

### Gateway flows

- List every server request in one attempt: gateway AJAX or REST calls, the Store API request, the final form post, webhooks. Which one does the plugin verify? Which one sends the card to the network? Can a later request reuse the decision?
- Can the instrument change between the verified request and the one that charges or saves it? Is the reused decision bound to the exact card, intent or order?
- Does the gateway intercept the submission and submit again later? Are your fields still there when it does?
- Does the gateway have other entry points (redirect flows, older endpoints, express buttons on product, cart and Pay for order pages) that skip your hook?
- Which script handles really mean "express buttons rendered", as opposed to "block integration registered"?
- Does the gateway submit the form with jQuery's `trigger()`, post it without a submit event, or place the order from its own servers? What adds the session ID then?
- Does an exemption depend on the right evidence?

### Session ID lifecycle

- Is each session ID used for exactly one attempt?
- After a failed or blocked step, are the fields cleared and the session reset? After a successful intermediate step, what does the final post need? Usually a new ID, with the earlier decision carried by a reference, as after a PayPal setup-token or vault-order request; sometimes the ID that is already in the form, as in the Stripe Add payment method post. Check the lifecycle each flow requires.
- Is single-use bookkeeping on the lowest-level path every caller uses (`acquireSessionIdResult()`)?
- Does a later request of the same attempt need the earlier request's decision? Is the reuse bound to a reference that the gateway's server created, rather than to a shared session ID?
- Can the payment end without leaving the page, or the page come back from the back-forward cache? Does the shopper's next submit get a new ID, while a gateway's re-submit keeps it?
- Does a "used" check read a record that only its own code writes?
- When the browser isn't told that an ID was used, what enforces single use, and is the ID recorded as used only once the use really happened?
- What happens when the shopper switches between flows that share the prepared slot?
- Does request tracking handle `global: false`, `FormData` and `URLSearchParams`, and handlers that let the submission through before yours?
- Can a background `reset()` interrupt something in flight?
- Can a second click start a parallel attempt?
- Do the reasons tell "our script didn't run" from "our script ran and had nothing"?

### Decisions and fail open

- Can anything outside `FraudDecision::ACTIONABLE` leave the decision handler?
- When a filter returns bad data or throws, does the fallback keep the decision that entered it?
- Is a synthetic allow distinguishable from a real one in records and logs?
- Does a reuse record store the decision, bound to evidence, used once?
- Does an error after a block exists keep the block?
- Do merchant rules keep precedence, also over supplied and reused decisions, and can extensions observe the outcome?
- When a record moves to a shared mechanism, do its replacement, single-use and stand-aside rules all still hold? Does every early return between matching a record and deleting it use the record up?

### Evidence

- What keys the reuse record: session ID, user, order, card, intent, cart? Is it bounded?
- Is each fact (IP, email, card) derived once and used everywhere, in the same normalized form in PHP and SQL?
- Could a value from an earlier attempt, or a value the browser sends, be used to skip verification?
- Does reuse require positive proof, or only the absence of a mismatch?
- Does the reference reader follow the gateway's own logic for which instrument completes the submission?
- Is the evidence captured when the decision is made, or later, after other code could change it?

### Checkout flow and hook timing

- Which entry points perform this action? Add to cart has three ([`WC_Form_Handler`](https://woocommerce.github.io/code-reference/classes/WC-Form-Handler.html) on [`wp_loaded`](https://developer.wordpress.org/reference/hooks/wp_loaded/), [`WC_AJAX`](https://woocommerce.github.io/code-reference/classes/WC-AJAX.html), the Store API). Checkout has two. Payment has Pay for order and Add payment method too.
- Does the hook also fire for programmatic calls by other plugins? The checkout validation hooks do: gateways fire them to check the form without placing an order.
- Does the event mean what its name says? "Order placed" is not "order paid". Does it fire in the shopper's request, or in a webhook or return request?
- Does verification run before or after the event you track?
- Do custom checkout templates fire the hook you rely on?
- Do [`is_checkout()`](https://woocommerce.github.io/code-reference/namespaces/default.html#function_is_checkout) and friends include the Pay for order and order received endpoints? (They do.)
- Does `accepted_args` match the callback?

### WooCommerce and WordPress internals

- Does the code build WooCommerce internals directly ([`new WC_Session_Handler()`](https://woocommerce.github.io/code-reference/classes/WC-Session-Handler.html)) instead of using [`WC()->initialize_session()`](https://woocommerce.github.io/code-reference/classes/WooCommerce.html#method_initialize_session) or [`wc_load_cart()`](https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_load_cart)?
- Can [`WC()`](https://woocommerce.github.io/code-reference/namespaces/default.html#function_WC), `WC()->session` or [`WC()->cart`](https://woocommerce.github.io/code-reference/classes/WC-Cart.html) be null here?
- Is every optional class (Jetpack, a gateway's classes) checked with `class_exists()`?
- Does it work on the oldest supported WooCommerce?
- Must this file stay parseable on old PHP for the kill switch?
- Can a static facade be reached before the container has called `init()`?
- Does [`WC()->session->set()`](https://woocommerce.github.io/code-reference/classes/WC-Session.html#method_set) run only when the value changes? Each call marks the session dirty and causes a database write.
- Does a write go through an object that WooCommerce saves after your hook? With the order tables, can two loads of an order share meta entries?
- Can a callback on a hook that runs just before another plugin charges the card throw?

### Database and caching

- Do indexed text columns fit 191 characters for utf8mb4?
- Does truncation use `mb_substr()`?
- Does the migration verify the schema before stamping the version, and capture the real error?
- Does a rollback to an older version cause migrations to run again?
- Can an object-cache refill race a write? Is there a TTL?
- Do concurrent duplicates raise the same exception on create and update?
- Do new tables with emails or IP addresses need privacy erasers and exporters?
- Can a failed query look like an empty result? Is the failure cached?
- Does an SQL comparison on a text column depend on a case- or accent-insensitive collation where the code needs PHP's exact match?

### Public API

- Is this something the plugin fires (a hook) or something callers invoke (a method)? Don't disguise a method as an action.
- Does a new public hook have a real consumer? Released hooks are permanent.
- Can caller-supplied arrays override trusted keys through `array_merge()` order?
- Are contract values constants or enums, typed until serialization?
- Do the [API reference](../api-reference.md), `@since` tags and examples match the code?
- Would a compatibility layer, moved into its gateway, need any internal class?
- Are unstable service values documented as informational?

### Logging and privacy

- Does every early return on an integration path leave a log entry?
- Are user and request values in structured context, sanitized, and out of the message?
- Is the `source` context key left alone? The WooCommerce logger uses it to choose the log file; use `event_source`.
- Are forwarded keys on the `LogContextSanitizer` allowlist, with a privacy review?
- Does the message reveal anything about how the service decides?

### Tests

- Does the test go through the real hook or flow, or only call the callback, leaving the hook registration untested?
- Would it fail if the invariant broke where it's actually enforced?
- Are all contract values and failure branches covered?
- Are public literals, such as `config.sessionIdField`, pinned?
- Are options and hooks restored? Use [`pre_option_*`](https://developer.wordpress.org/reference/hooks/pre_option_option/) filters to simulate a missing option.
- Do test names match their assertions?
- Would a fail-open produce the value you expect? Expect a `Block` to prove a decision was kept. Can the code under test swallow your assertion in a fail-open `catch`?

### Admin UI

- Is tooltip information also reachable by touch, keyboard and screen reader?
- Is there one source of truth for settings, with writes going through store actions?
- Is navigation state in the URL (the WooCommerce admin `path` parameter), not in `localStorage`?
- Are style overrides scoped to the plugin, RTL-safe, and free of internal class names?
- Does navigation happen only after a save succeeds? Can Escape close a dialog mid-save?

### Scope

- Is this the smallest change that does the job?
- Does it add compatibility code for a third-party extension that someone will have to keep up to date?
- Does it rely on a contract the dependency already provides, rather than adding duplicate timers or fallbacks?
- Do caching or optimization plugins rewrite, delay or copy the script?
- Does a Store API write trigger another extension's API calls?
- Does a destructive WP-CLI command confirm, honor `--yes`, let the operator preview what it deletes, and exit with an error on partial failure? Is it behind the same gate as its admin page?
