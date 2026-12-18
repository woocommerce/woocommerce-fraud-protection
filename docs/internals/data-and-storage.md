# Data and storage

Everything the plugin stores, where, for how long, and who reads it. Use it when you add state, debug a store, or answer a privacy question.

## Contents

- [Principles](#principles)
- [Database tables](#database-tables)
- [Options](#options)
- [WooCommerce session keys](#woocommerce-session-keys)
- [Order meta](#order-meta)
- [User meta](#user-meta)
- [Cookies and browser storage](#cookies-and-browser-storage)
- [Transients and cache](#transients-and-cache)
- [Scheduled actions](#scheduled-actions)
- [Request fields](#request-fields)
- [Schema management](#schema-management)

## Principles

- **No state that blocks a later attempt.** Nothing stored by the plugin makes a future attempt more likely to be blocked. The sessions table is write-only for decisions: it's read for the merchant's list and the `payment-attempts` WP-CLI commands, never for verification.
- **Merchant rules are configuration.** The rules table does affect decisions, because the merchant asked it to.
- **Per-attempt records are bounded.** Records that carry a decision between requests live in the WooCommerce session, are used once, and are tied to server-side evidence.
- **The tables hold personal data.** The sessions table and the rules table store emails, IP addresses and names. Keep that in mind for privacy exports, erasure requests, and logs. The plugin registers no privacy erasers: `wp wc fraud-protection payment-attempts delete <email|ip>` deletes a shopper's attempts (see [Admin and operations](admin-and-operations.md#wp-cli-commands)).

## Database tables

Both tables are created only while `MerchantListsFeature` is enabled. That gate is hardcoded to `true`, so turning the feature off is a code change and a release, not a per-site setting. `{prefix}` is [`$wpdb->prefix`](https://developer.wordpress.org/reference/classes/wpdb/).

### `{prefix}wc_fraud_protection_sessions`

One row per recorded verification (the attempts log). Written by `SessionEventRecorder`, read by `SessionEventStore` for the Payment activity list (checkout attempts) and the `payment-attempts` WP-CLI commands, pruned after 30 days. `SessionEventStore::delete_events()` deletes rows on request, for `payment-attempts delete`.

| Column | Content |
|--------|---------|
| `id` | Auto-increment ID |
| `session_id` | Session ID the service returned, when there is one (see below for a rule over a supplied decision) |
| `recorded_at` | When the verification happened (UTC) |
| `source` | Verification source, such as `blocks_checkout` |
| `decision` | The decision the service returned, or the supplied decision that a rule replaced |
| `final_status` | `allowed` or `blocked`: what the plugin enforced |
| `trigger_type` | What decided: `blackbox`, `verify_error`, `request_rejected`, `allow_rule`, `block_rule`, `test_mode` |
| `risk_score` | Informational score from the response, when present |
| `email`, `ip`, `ip_country` | Shopper email, IP address and its country |
| `billing_country`, `billing_state`, `billing_city`, `billing_postcode`, `billing_name` | Billing details shown in the list |
| `order_id` | Order ID, when the order existed |
| `payment_method` | Gateway ID |
| `matched_rule_id` | Merchant rule that decided, if any |
| `metadata`, `reported_at` | Reserved: nothing writes them yet |

`decision` and `final_status` differ when a rule, the decision filter, the automatic-protection setting, or the test mode exemption changed the outcome. A block that the test mode exemption didn't enforce has `test_mode` in `trigger_type`; the Payment activity list shows it as **Allowed, test mode** rather than as a flagged attempt. A supplied decision (from the skip filter) makes no service call and records no row, unless a merchant rule matches the request and replaces it, which it does unless the `SuppliedDecision` was created with `$apply_merchant_rules` set to `false`. That row has the supplied decision in `decision`, `allow_rule` or `block_rule` in `trigger_type`, and the rule in `matched_rule_id`. Its `session_id` is the one that the supplier took from the earlier verification's response (`session_id_for_order`), or `NULL`; never the ID the browser submitted.

### `{prefix}wc_fraud_protection_rules`

Merchant allow and block rules. Stored by `RuleStore`. The REST routes and the `custom-rules` WP-CLI commands change them through `RuleManager`.

| Column | Content |
|--------|---------|
| `id` | Auto-increment ID |
| `action` | `allow` or `block` |
| `status` | `active`, `disabled` or `deleted` (soft delete). A deleted rule keeps its `conditions`, including the email or IP address; only `condition_hash` is cleared. Deleting payment attempts doesn't remove rules, so a privacy request for a shopper must also cover the rules that name them. |
| `position` | Evaluation order; allow rules are seeded above block rules |
| `conditions` | JSON condition document: field (`email` or `ip`), operator, value |
| `condition_hash` | Hash of the normalized conditions; unique among live rules, `NULL` when deleted |
| `source_meta` | JSON with details about how the rule was created: `origin` (`rules`, `checkout_attempts` or `api` from the REST routes, `cli` from WP-CLI) and, for a rule created from a recorded attempt, `recorded_attempt_id` |
| `action_meta` | Reserved: read, but nothing writes it yet |
| `created_at`, `created_by`, `updated_at`, `updated_by` | Audit fields |
| `source_session_id` | Session the rule was created from, when created from the Payment activity list |

The active ruleset is cached in the object cache (group `wc_fraud_protection`, key `active_rules`). Every write invalidates it, and a 5-minute TTL covers a refill that races a write. A failed read throws a `RuntimeException` and isn't cached, so a database error never looks like a store without rules: no rule applies to that attempt (`RuleEvaluator` fails open), and the next one reads the rules again. [`$wpdb->get_results()`](https://developer.wordpress.org/reference/classes/wpdb/get_results/) returns an empty array when its query fails, so the store checks `$wpdb->last_error`.

## Options

| Option | Content |
|--------|---------|
| `woocommerce_fraud_protection_automatic_protection` | `yes` or `no`. Missing means the code default, which is enabled. |
| `woocommerce_fraud_protection_automatic_protection_enabled_at` | When automatic protection was last turned on explicitly. Deleted when it's turned off. |
| `woocommerce_fraud_protection_automatic_protection_opted_out_at` | Legacy: read (status, telemetry) and cleared on reset, but no longer written |
| `woocommerce_fraud_protection_merchant_facing_features` | `yes` or `no` override for the settings tab, its REST routes and the `payment-attempts` and `custom-rules` data commands. Missing means enabled. Recording and rules don't depend on it. |
| `woocommerce_fraud_protection_db_version` | Installed schema version |
| `woocommerce_fraud_protection_db_install_state` | Install attempts, last attempt time, last error, while an install is pending or failing |
| `woocommerce_fraud_protection_enabled_note_added` | State of the "automatic protection enabled" Inbox note: `yes` once the note is stored, `retirement_pending` while its retirement waits for a retry on the next admin request. Autoloaded. |
| `woocommerce_fraud_protection_early_access_note_retired` | `yes` once the early-access Inbox note was retired or found absent, so the check doesn't run again. Autoloaded. |

## WooCommerce session keys

The WooCommerce session ([`WC()->session`](https://woocommerce.github.io/code-reference/classes/WC-Session-Handler.html)) is server-side storage tied to the shopper's session cookie. It lasts across requests, which makes it the right place for per-attempt records.

| Key | Written by | Content | Lifetime |
|-----|------------|---------|----------|
| `_wc_fraud_protection_session_id` | `SessionVerifier` | Last session ID the service returned | Until the next verification, or a classic checkout that needs no payment, which clears it; copied to the classic-checkout order |
| `fraud_protection_collected_data` | `SessionDataCollector` | Tracker events, at most 128 | Until an order moves from `checkout-draft`, `pending` or `failed` to `processing`, `completed` or `on-hold` in a request that has the shopper's WooCommerce session. A status change made elsewhere, such as by a gateway webhook or cron, doesn't clear them; they then last until the WooCommerce session expires. |
| `fraud_protection_collected_events_truncated` | `SessionDataCollector` | `true` once older events were dropped | Same |
| `_fraud_protection_customer_identity_id` | `SessionIdentityManager` | Identity ID, mirrored from the `wfp_id` cookie | Session |
| `_wc_fraud_protection_reusable_decisions` | `GatewayRequestVerifier` | Kept decisions, keyed by the pattern of the matching reference reader (or the gateway ID when none matches), so gateways matched by the same reader share one: `ppcp-*`, `stripe*`, `woocommerce_payments`. Each holds the source, the session ID, the decision, the reference, and the hash of the cart items when the request was verified. It holds the decisions of gateways that call `reuse_decision_for()` and of the compatibility layers for PayPal Payments, Stripe and WooPayments. | Used up by the submission that carries the reference, even when its cart items changed and it's verified instead. Replaced or cleared by the next `reuse_decision_for()` for the same key, dropped when it fails validation, and discarded by `PayPalCompat` at each PayPal verification. `move_kept_decision()` changes its reference, and `store_session_id_on_order()` reads it without using it up. |
| `_wc_fraud_protection_kustom_sent_session_id` | `KustomCompat` | Session ID of the last Kustom order that reached verification on the Checkout block. Also sent to the browser in the Store API cart data | Until the next Kustom order reaches verification |

[`WC()->session->set()`](https://woocommerce.github.io/code-reference/classes/WC-Session.html#method_set) marks the session as changed, and WooCommerce writes it to the database at shutdown. Write only when the value changes.

Earlier versions kept the PayPal, Stripe and WooPayments request decisions in keys of their own: `_fraud_protection_paypal_verification`, `_fraud_protection_stripe_setup_intent_verification` and `_fraud_protection_woopayments_setup_intent_verification`. Nothing reads or writes them since those layers moved to `GatewayRequestVerifier`, and leftover values expire with the session.

## Order meta

| Key | Written by | Content |
|-----|------------|---------|
| `_wc_fraud_protection_session_id` | `SessionVerifier` | Session ID of the verification that covered the order, also when `GatewayRequestVerifier::store_session_id_on_order()` stores it for an order that a gateway creates and pays itself, such as PayPal's Pay Now orders. `FraudProtectionReporter` reads it, through `OrderEventsTracker`, to report outcomes. A block checkout that needs no payment removes it, because the order can be an earlier attempt's reused draft. Public constant `SessionVerifier::ORDER_BLACKBOX_SESSION_ID_KEY`. |
| `_wc_fraud_protection_pay_for_order_used_session_ids` | `PayForOrderProtector` | The session IDs that the order's Pay for order submissions sent to a completed verification, at most the latest 10; an ID longer than 255 characters isn't kept. A submission that sends a listed ID is verified without a session ID, with the reason `reused`. A fail-open or supplied decision doesn't add the ID, so it can be sent again. Only this protector writes the list, so that an ID that another flow stored in `_wc_fraud_protection_session_id` isn't taken for a used one. It's written through a fresh `wc_get_order()` instance after `read_meta_data( true )`, never through the order that `woocommerce_before_pay_action` passes, which WooCommerce saves later. Read and write errors are logged and fail open. |

Order meta goes through the WooCommerce order API ([`update_meta_data()`](https://woocommerce.github.io/code-reference/classes/WC-Data.html#method_update_meta_data), [`save_meta_data()`](https://woocommerce.github.io/code-reference/classes/WC-Data.html#method_save_meta_data)), so it works with both the posts table and HPOS order tables.

## User meta

| Key | Content |
|-----|---------|
| `woocommerce_admin_fraud_protection_checkout_attempts_banner_dismissed` | Whether the admin dismissed the checkout attempts banner. Saved through WooCommerce admin's user data. |

## Cookies and browser storage

| Name | Set by | Content |
|------|--------|---------|
| `wfp_id` cookie | `blackbox-init.js` or `SessionIdentityManager` | Random 32-character hexadecimal identity. Session cookie, `SameSite=Lax`, readable by the script. |
| `localStorage` entries | Settings app (`client/persisted-state.ts`) | Display preferences in the admin, per browser |

The server and the script generate and accept the same `wfp_id` format. The value isn't rendered into the page, so pages stay cacheable.

## Transients and cache

| Name | Purpose |
|------|---------|
| `wc_fraud_protection_missing_blog_id_log` | Limits the "no Jetpack blog ID" log to once an hour |
| `wcfp_init_bail_notice_{md5}` | Limits each startup bail-out message to once a day |
| `wc_fraud_protection_performance_counts` | Cached attempt counts for the settings page, for 5 minutes. Cleared when attempts are deleted, but not when they're pruned. |
| `wc_fraud_protection_tracker_counts` | Cached counts for WooCommerce usage tracking, for 5 minutes. Cleared like the counts above. |
| `wc_fraud_protection_checkout_decision_{md5}` | Decision of a block or classic checkout submission, keyed by the MD5 of the session ID that the browser sent, for 10 minutes. Written by `DuplicateCheckoutSubmissions` only when the service returned that same ID. Holds the source, the decision, a SHA-256 hash of the WooCommerce session's customer ID, the gateway ID, the hash of the cart items and a SHA-256 hash of the submitted billing and shipping details. The next submission that sends the ID deletes it, and reuses the decision only when it comes from the same checkout, customer, gateway, cart items and details. A Store API request that pays an existing order deletes it without reusing it, and doesn't write one. A transient, not WooCommerce session data, because WooCommerce saves the session at shutdown, after a duplicate request may already have started. |
| Object cache group `wc_fraud_protection` | Active merchant rules |

Unlike the other transients, `wc_fraud_protection_checkout_decision_{md5}` is written for each scored block or classic checkout submission. Without a persistent object cache, each one adds two `wp_options` rows, the value and its timeout, which aren't autoloaded, so page loads don't read them. Most are never read again. WordPress deletes an expired transient when it's read, and the rest in its daily expired-transient cleanup, so unread rows stay until that cleanup runs, or longer when WP-Cron doesn't run. A burst of checkout attempts, such as card testing, adds rows at the same rate until then. With a persistent object cache, the records live in the cache instead.

## Scheduled actions

| Hook | Scheduler | Schedule | Purpose |
|------|-----------|----------|---------|
| `wc_fraud_protection_prune_sessions` | Action Scheduler, group `woocommerce-fraud-protection` | Daily | Delete sessions rows older than 30 days |
| `woocommerce_fraud_protection_managed_translation_update` | WP-Cron | Periodic | Update translations on managed installations |

## Request fields

Fields the plugin reads from requests. Public ones are in the [API reference](../api-reference.md#where-the-server-reads-the-session-id).

| Field | Where | Public |
|-------|-------|--------|
| `wc_fraud_protection_session_id` | Form fields, top-level JSON properties | Yes |
| `extensions['woocommerce/fraud-protection']['blackbox_session_id']` | Store API checkout | Yes |
| `wc_fraud_protection_session_id_error` | Form fields, top-level JSON properties | No |
| `extensions['woocommerce/fraud-protection']['blackbox_session_id_error']` | Store API checkout | No |

## Schema management

`SchemaManager` installs and upgrades the tables. The plugin can run as a must-use plugin, which has no activation hook, so:

- the install is checked on [`init`](https://developer.wordpress.org/reference/hooks/init/) and runs when the stored version is older than the code's (not under WP-CLI, where `wp wc fraud-protection database install` does it);
- it runs only while `MerchantListsFeature` is enabled;
- [`dbDelta()`](https://developer.wordpress.org/reference/functions/dbdelta/) doesn't report failures reliably, so after running it the manager checks that every expected column and index exists (by name; types aren't compared), and only then stamps the version;
- errors are captured from `$EZSQL_ERROR`, because later queries clear [`$wpdb->last_error`](https://developer.wordpress.org/reference/classes/wpdb/);
- a failed install is retried at most once an hour and abandoned after 24 failures; the state is kept in `woocommerce_fraud_protection_db_install_state`;
- the version check uses "installed version is at least the code's version", so rolling back to an older plugin doesn't re-run migrations.

Rules for migrations:

- **Additive only.** A newer schema must keep working with an older plugin version.
- **Index text columns at 191 characters or fewer** (`KEY email (email(191))`). Older MySQL versions limit utf8mb4 index keys to 767 bytes.
- **Truncate with `mb_substr()`.** Splitting a multibyte character makes the insert fail in strict SQL mode.

Rules for queries:

- **Compare stored values as the PHP normalizer does.** SQL `=` on a text column follows the column's collation, and common collations ignore case and accents, so `jose@example.com` would also match `josé@example.com`. `SessionEventStore::MATCH_EXPRESSIONS` holds the one comparison that the list filters and `payment-attempts delete` share: emails as `CAST(email AS BINARY)` against the normalized value, and IP addresses packed with `INET6_ATON()` on both sides, because MySQL and PHP write some IPv6 addresses differently.
- **Check for errors.** A failed `$wpdb` read returns an empty result. Check `$wpdb->last_error`, and don't cache a failure.

`wp wc fraud-protection database install` runs a pending install or upgrade by hand, including one that was abandoned after too many failures. It can't repair a schema whose stored version is already current: if a table is missing while the version option says the schema is installed, the command fails with "installation did not complete", because the installer only compares versions. Components that read the tables check `SchemaManager::is_schema_installed()` first and skip their work while it isn't.
