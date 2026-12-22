# Admin and operations

This reference covers the parts of the plugin that merchants and operators see: the settings app, its REST routes, Inbox notes, WP-CLI commands, logging, telemetry, and how the plugin is deployed and switched off.

WordPress hooks link to the WordPress developer reference. WooCommerce hooks link to WooCommerce's documentation where it describes them; the others have no stable page, so look them up by name in the [WooCommerce codebase](https://github.com/woocommerce/woocommerce/tree/trunk/plugins/woocommerce).

## Contents

- [Feature gates](#feature-gates)
- [Settings app](#settings-app)
- [REST routes](#rest-routes)
- [Automatic protection](#automatic-protection)
- [Merchant rules](#merchant-rules)
- [Inbox notes](#inbox-notes)
- [WP-CLI commands](#wp-cli-commands)
- [Logging](#logging)
- [Telemetry](#telemetry)
- [Deployment and kill switches](#deployment-and-kill-switches)

## Feature gates

| Gate | Where | Controls |
|------|-------|----------|
| `FraudProtectionController::feature_is_enabled()` | Code, always `true` | Everything. Checked once, at the start of `register()`. |
| `MerchantListsFeature::is_enabled()` | Code, always `true` | Database tables, session recording, rule evaluation |
| `MerchantFacingFeaturesGate` | Option `woocommerce_fraud_protection_merchant_facing_features` (default on) | Settings tab, settings assets, per-user preferences, REST controllers, and the `payment-attempts` and `custom-rules` WP-CLI data commands. Recording and rules keep working when it's off. |

The code gates are switched by releasing a new version. The option gate can be set per site with WP-CLI.

## Settings app

`FraudProtectionSettingsPage` adds a **Fraud prevention** tab (ID `woocommerce_fraud_protection`) under WooCommerce > Settings. The tab renders a React app from `client/`, compiled into `build/`:

| Path | Content |
|------|---------|
| `client/admin-settings/` | App entry point, settings page, **Custom rules** page (`rules-page.tsx`), navigation |
| `client/admin-settings/components/`, `data/`, `hooks/` | The app's components, [`@wordpress/data`](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-data/) stores, and React hooks |
| `client/admin-checkout-attempts/` | The **Payment activity** list (checkout attempts, in DataViews), rule chips, the banner and drawer that turn on **Automatic blocking** |
| `client/ui-compat/` | Stand-ins for `@wordpress/ui` components missing from the version WooCommerce bundles, with the upstream names, so switching back is an import change |
| `client/list-state.ts`, `persisted-state.ts`, `rest-api.ts` | List state, preferences kept in the browser's `localStorage`, and REST helpers |

Things to know when working on it:

- Run `npm start` or `npm run build` after changing `client/`.
- The app is only loaded on the WooCommerce > Settings screen (`page=wc-settings&tab=woocommerce_fraud_protection`). It moves between its own views with WooCommerce admin's history object and a `path` query parameter; build URLs with the plugin's route helpers.
- Settings live in one data store. Every write goes through its actions, so all routes see the same state.
- Load the `woocommerce-frontend-dev` skill before changing `client/` or `tests/js/`.

`FraudProtectionController::add_user_data_fields()` allows the plugin's per-user preferences, such as a dismissed banner, through WooCommerce admin's user data.

## REST routes

All routes are under the `wc-admin` namespace and require the `manage_woocommerce` capability.

| Route | Methods | Controller | Purpose |
|-------|---------|------------|---------|
| `/wc-admin/fraud-protection/settings` | `GET`, `POST`/`PUT`/`PATCH` | `SettingsRestController` | Read and change settings, including automatic protection |
| `/wc-admin/fraud-protection/sessions` | `GET` | `SessionsRestController` | Page, sort, filter and search the Payment activity list (checkout attempts). Returns an error when the attempts' rules can't be read, rather than rows without them. |
| `/wc-admin/fraud-protection/sessions/payment-methods` | `GET` | `SessionsRestController` | Payment methods for the list's filter |
| `/wc-admin/fraud-protection/rules` | `GET`, `POST` | `RulesRestController` | List and create rules |
| `/wc-admin/fraud-protection/rules/{id}` | `GET`, `POST`/`PUT`/`PATCH`, `DELETE` | `RulesRestController` | Read, update and delete a rule |

These routes are internal to the settings app. They aren't a public API.

## Automatic protection

Automatic protection decides whether the service's block decisions are enforced. The settings page and the WP-CLI messages call it **Automatic blocking**. Merchant block rules are enforced either way.

- The setting is stored in `woocommerce_fraud_protection_automatic_protection` (`yes` or `no`). Without the option, the code default applies: enabled.
- `AutomaticProtectionSetting::get_status()` returns `enabled`, `disabled`, `default_enabled` or `default_disabled`; `get_source()` returns `manual`, `auto_enroll` or `none`. Both are sent with each verification.
- `AutomaticProtectionSettingUpdater` changes it and records the change in telemetry. Turning it on explicitly sets `woocommerce_fraud_protection_automatic_protection_enabled_at`; turning it off deletes that option. The Inbox note follows the option through WordPress's option hooks.

With automatic protection off, an automated block is still recorded with `decision = block` and `final_status = allowed`, so the merchant can see what it would have stopped.

### Test mode exemption

Automatic blocking doesn't apply to payments made in test mode, so automated checkout tests on a store in test mode aren't blocked. There is no setting for it.

- `DecisionHandler` applies the exemption after the automatic-protection setting: a block isn't enforced when the attempt's resolved payment data has `transaction_mode` `test`. The mode comes from the gateway's configuration on the server, through its compatibility layer or its own payment data resolver (see [Compatibility layers](compatibility-layers.md)). `unknown`, `live` and missing payment data keep the attempt protected.
- The [`woocommerce_fraud_protection_block_test_mode_payments`](../api-reference.md#woocommerce_fraud_protection_block_test_mode_payments) filter keeps automatic blocking for test mode payments when it returns `true`, for example to test automatic blocking with a gateway in test mode. A callback that throws or returns a value that isn't a boolean is logged, forwarded to the platform log, and leaves the payment unblocked.
- Merchant block rules are enforced either way, and the exemption has no effect while automatic protection is off.
- An exempted block is recorded with `final_status = allowed` and the `test_mode` trigger, which the Payment activity list shows as **Allowed, test mode**. As for any row, `decision` keeps the decision the service returned, which is a synthetic `allow` when the verification failed open and the block came from the `woocommerce_fraud_protection_automated_decision` filter.

## Merchant rules

A rule has an action (`allow` or `block`), a status, a position, and one condition: the shopper's email or IP address equals a value.

- **Evaluation.** `RuleEvaluator` walks the active rules in position order and returns the first match. A malformed rule, an unknown operator or a missing field doesn't match. The whole evaluation fails open: when the rules can't be read, it logs and forwards "Rule evaluation failed, no rule applied.", and the next attempt reads them again.
- **Supplied decisions.** A matching rule also replaces a decision supplied through `woocommerce_fraud_protection_skip_session_verify`, such as a kept decision of an earlier request in the same attempt, and is recorded like a rule over a service decision. A [`SuppliedDecision`](../api-reference.md#supplieddecision) created with `$apply_merchant_rules` set to `false` keeps its decision.
- **Management.** `RuleManager` holds what the REST routes and the `custom-rules` WP-CLI commands share: building conditions, detecting the type of a value, creating, reading, updating and deleting active rules, duplicate messages, and the `fraud_protection_rule_changed` Tracks event. `RuleStore` only persists the rules.
- **Normalization.** Emails and IP addresses are normalized when a rule is saved and when an attempt is evaluated, so textual variants compare equal (for example, the long and compressed forms of an IPv6 address).
- **One source of facts.** The IP address and email come from the same collected data that's recorded and sent to the service.
- **Ordering.** New allow rules go above block rules, so an allow rule can fix a false positive.
- **Uniqueness.** Two live rules can't have the same condition (`condition_hash` is unique). Deleting a rule clears its hash and keeps the row.

See [From verdict to decision](../tutorial/03-fraud-protection.md#from-verdict-to-decision) for where rules sit in the decision.

## Inbox notes

| Note | Class | Shown when |
|------|-------|------------|
| `wc-fraud-protection-automatic-protection-enabled` | `AutomaticProtectionEnabledNote` | Automatic protection is on by default and the merchant-facing features are on. Leaves the Inbox when either is turned off. |
| `wc-fraud-protection-automatic-protection-early-access` | `AutomaticProtectionEarlyAccessNote` | Retired: the class removes an old invitation. |

Notes register outside the merchant-facing gate, so they're cleaned up even when the gate is off. Admin note reads can fail; keep retry state until a write is confirmed.

## WP-CLI commands

Registered from `PluginInitializer` when WP-CLI runs (added on WP-CLI's `after_wp_load`), outside the controller. They aren't available when the plugin bails out at startup.

These commands are available whatever the gates say:

| Command | Purpose |
|---------|---------|
| `wp wc fraud-protection status` | Local status: version, installation type, merchant-facing features and automatic blocking status, source and opt-out date, Jetpack blog ID, schema versions and install state, tables, database charset and collation, next pruning action |
| `wp wc fraud-protection connection create` | Connect the site to WordPress.com with a Jetpack site connection, without a user connection. Needs `--user` with an administrator. Asks to accept the [WordPress.com Terms of Service](https://wordpress.com/tos/), which `--yes` skips. When the site already has connection data, only checks it with WordPress.com. Fails when WordPress.com doesn't confirm that the connection works. |
| `wp wc fraud-protection connection status` | Connection status (`connected`, `unconfirmed` or `not_connected`), type and WordPress.com site ID. Checks the connection with WordPress.com. Accepts `--fields`, `--field` and `--format` (`table`, `json` or `yaml`). |
| `wp wc fraud-protection connection delete` | Disconnect the site, which affects every plugin and connected user. Lists them in a warning and asks for confirmation, which `--yes` skips. Needs `--user` with an administrator. |
| `wp wc fraud-protection native-integrations list` | Native integrations declared by gateways and extensions, one row per declaration. `--id` prints only those declared under one gateway ID or plugin slug; `--fields` and `--format` (`table`, `csv`, `json`, `yaml` or `count`) work as usual. See the [API reference](../api-reference.md#wp-cli). |
| `wp wc fraud-protection automatic-protection set <state>` | Set automatic blocking to `enabled` or `disabled`, or to `default`, which deletes the stored setting and its dates |
| `wp wc fraud-protection merchant-facing-features set <state>` | Set the merchant-facing features to `enabled` or `disabled`, or to `default`, which deletes the option |
| `wp wc fraud-protection database install` | Install or upgrade the schema now, bypassing the retry limits (see [Schema installation](data-and-storage.md#schema-management)). Refuses a stored schema version newer than the plugin's. |
| `wp wc fraud-protection payment-attempts prune` | Prune attempts log rows older than 30 days now. Fails while the schema is incomplete. |
| `wp wc fraud-protection sessions prune` | Deprecated name of `payment-attempts prune`: prints a warning, then prunes |

The data commands follow the merchant-facing gate, like the settings pages that show the same data. The gate is read once per `wp` run, so a `merchant-facing-features set` change applies from the next one.

| Command | Purpose |
|---------|---------|
| `wp wc fraud-protection payment-attempts list` | The attempts log, with the filters of the Payment activity list: `--final_status`, `--outcome` and `--payment_method` (comma-separated), `--search` (part of the email or IP), `--email` and `--ip` (exact, normalized), `--rules=with\|without`, `--days` (default 30). Sorts by `recorded_at` (default), `email`, `ip`, `ip_country`, `billing_country` or `payment_method` (by its title). The risk score is never read. |
| `wp wc fraud-protection payment-attempts get <id>` | One attempt |
| `wp wc fraud-protection payment-attempts delete <attempt>...` | Delete attempts by ID, email or IP address (`--type` forces one; otherwise digits are an ID). An email or IP address deletes that shopper's attempts of any age. |
| `wp wc fraud-protection custom-rules list` | Active merchant rules, filtered by `--action`, `--type`, `--value` (exact, normalized), `--from` and `--to` (UTC, a date or a date and time). Sorts by `created_at` (default), `action`, `type` or `value`. |
| `wp wc fraud-protection custom-rules get <id>` | One rule |
| `wp wc fraud-protection custom-rules create <allow\|block> <value>` | Create a rule. The type is detected from the value unless `--type` is given; `--porcelain` prints only the ID. |
| `wp wc fraud-protection custom-rules update <id>` | Change `--action`, `--value`, or both; `--type` only with `--value` |
| `wp wc fraud-protection custom-rules delete <rule>...` | Delete rules by ID or value |

How they behave:

- `ConnectionCommands` implements the `connection` commands. Their names don't mention Jetpack, so that they stay valid if other kinds of connection are added; `status` reports the kind in `type`. They get the connection manager through `LegacyProxy`, so the tests can replace it. `status` always exits with success; scripts read `--field=status`.
- To replace an `unconfirmed` connection, run `connection delete` and then `connection create`, because `create` keeps existing connection data. Jetpack ignores whether WordPress.com accepted the disconnection and removes the local tokens anyway; `delete` then removes the site ID too, also when it was left by an earlier disconnection. User connections aren't restored.
- A host can supply the site ID and token through Jetpack's `External_Storage`, which takes priority over the database, and the `JETPACK_BLOG_TOKEN` constant supplies a token too. `delete` refuses to run in both cases: disconnecting would revoke the token at WordPress.com and leave the site using it.
- Put `--user` before the command name in examples and messages. With `WP_CLI_STRICT_ARGS_MODE` set, WP-CLI rejects global arguments after it.
- `PaymentAttemptsCommands` and `CustomRulesCommands` implement the data commands, with `CommandOutput` for the shared parts. They call WP-CLI through `LegacyProxy`, so the tests can intercept it.
- Each data command checks `SchemaManager::is_schema_installed()` first, and fails with a pointer to `database install` when it isn't installed.
- Lists accept `--fields`, `--field`, `--orderby`, `--order` (default `desc`), `--limit` (default 20) and `--format` (`table`, `csv`, `json`, `yaml`, `ids` or `count`, which ignores `--limit`). `get` accepts `table`, `json` and `yaml`. Times are in UTC.
- `payment-attempts list` reads in pages bounded by the latest attempt ID when the read started, so attempts recorded during the read don't shift later pages.
- The `delete` commands show what matched (a count of attempts, or a table of rules) and ask for confirmation, which `--yes` skips. A value that matches nothing gets a warning. They delete only what they matched before asking, attempts in batches of 100, and exit with an error when a value matched nothing or a deletion failed.
- `custom-rules` commands act on active rules only, and go through `RuleManager`, like the REST routes. `update` passes omitted fields as `null`, so a change made in the admin at the same time isn't overwritten. Rules created from WP-CLI have `{"origin":"cli"}` in `source_meta`.

Run `wp help wc fraud-protection <command>` for every argument. When you add a feature, consider whether operators need a command to inspect or repair it.

## Logging

Use `FraudProtectionController::log( $level, $message, $context, $forward )`.

- Entries go to the WooCommerce logger with source `woo-fraud-protection`: WooCommerce > Status > Logs. Don't put a `source` key in the context, because the logger uses it to pick the file; use `event_source`.
- When a WooCommerce session exists, the message is prefixed with `Identity: {identity ID} |`, to follow one browser across requests.
- Context values go through `EncodablePayload::for_log()`, which makes them safe to encode.
- Messages are in English and aren't translated.

### Forwarding to the platform log

With `$forward = true`, a copy goes to the PHP error log, for failures that need central attention: transport and parsing failures, plugin exception paths, third-party filter failures.

- The context is reduced by `LogContextSanitizer`: only allowlisted top-level keys with scalar values, strings cut to 200 characters. Adding a key needs a privacy review.
- The message is forwarded **as is**. Never put user data, payment data, form fields or third-party exception text in it.
- The line format, `PHP Warning: [woo-fraud-protection {level}] {message} {context} in {plugin file} on line {code}`, is a contract with the host's log parser. `FraudProtectionControllerTest` covers it.

The [AGENTS.md logging section](../../AGENTS.md#hooks-logging-and-errors) has the full rules.

## Telemetry

`SettingsTelemetry`:

- adds the plugin's settings state, 30-day attempt outcome counts and rule counts to WooCommerce's usage tracking (`woocommerce_tracker_data`). The counts include `test_mode_allows_30d`, the attempts allowed because the payment was made in test mode;
- records its own Tracks events, `fraud_protection_automatic_protection_changed` and `fraud_protection_rule_changed`. The automatic protection event's `channel` is `settings`, `cli` or `auto_enroll`. The rule event's `source` is `rules`, `checkout_attempts` or `api` for changes made through the REST routes, and `cli` for WP-CLI;
- adds a view-source property to the settings page's Tracks events.

All of it follows WooCommerce's usage-tracking opt-in.

## Deployment and kill switches

The plugin is distributed as a regular plugin ZIP, and on managed WooCommerce hosting it's also deployed as a must-use plugin through `woocommerce-fraud-protection-loader.php`. [Architecture](architecture.md#kill-switches-and-copies) describes how the two copies coexist.

To switch the plugin off on one site without uninstalling it:

```php
define( 'WC_FRAUD_PROTECTION_DISABLED', true );
```

When WooCommerce is older than 9.8 or `vendor/autoload.php` is missing, the plugin logs the reason once a day and registers no components or WP-CLI commands. It has still defined its constants and turned off WooCommerce Core's own fraud protection feature by then.

Caching and optimization plugins can delay, minify or copy the plugin's script tags. By default, the shared script tags carry `nowprocket` and `data-no-minify` for WP Rocket and `nitro-exclude` for NitroPack. The [`woocommerce_fraud_protection_script_attributes`](../api-reference.md#woocommerce_fraud_protection_script_attributes) filter replaces that list, so a site can add another plugin's opt-out attribute, or return an empty array to drop the opt-outs (see [Browser scripts](browser-scripts.md#caching-and-optimization-plugins)).

Without a Jetpack connection, the plugin loads but doesn't load its browser scripts or reach the service. Automated decisions fail open; merchant rules still apply, and attempts are still recorded, with the `verify_error` trigger when no rule matched. The plugin doesn't create the connection by itself; run `wp --user=<admin> wc fraud-protection connection create` on a site that doesn't have one.

The [README](../../README.md#releases) describes the release process.
