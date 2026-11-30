# T9c evidence: uninstall removes the plugin's extensions from stored carts

Date: 2026-11-30. Repository at `00a4eb5` plus the uncommitted T9c changes. Throwaway containers: `dockware/shopware:6.7.16.0` (no published ports, removed afterwards) and `php:8.2-cli` with Composer 2 from `composer:2` (extensions `intl gd zip pdo_mysql bcmath`, removed afterwards). tier-app under the shop lock (taken and released by this task).

## What a stored cart holds (tier-app, 6.7.16.0, before any change)

833 carts, all uncompressed (`shopware.cart.compress: false`, the default). 22 payloads hold `Mn\MultiDelivery\Cart\DeliveryPlan` (cart extension `mnDeliveryPlan`), 19 hold `Mn\MultiDelivery\Cart\DeliveryGroupInfo` (38 objects; extension `mnDeliveryGroup` on deliveries) and 19 the `ArrayStruct` extension `mnSingleDelivery`. So besides the plan, the deliveries' group info is stored too (T9's single cart had only the plan: its split had collapsed to one delivery). No other plugin class was found. The plugin's cart errors (`DeliveryAddressBlockedError`, `DeliveryShippingMethodChangedError`) are cleared by `CartPersister` before saving unless the cart behaviour has `PERSIST_CART_ERRORS`; the cleaner removes them anyway.

## Design (and why)

- **Where it runs:** `MnMultiDelivery::uninstall()`, with and without keeping data, before the custom-field removal. During uninstall the plugin's classes are still autoloadable (Composer installs: classmap; copied installs: `KernelPluginLoader::registerPluginNamespaces()` registers PSR-4 for every row of the `plugin` table, active or not), so carts unserialize into real objects.
- **No plugin service, no core service:** `PluginLifecycleService::uninstallPlugin()` deactivates first and rebuilds the container without the plugin (`rebuildContainerWithNewPluginState()`), then hands the plugin that container. The plugin's own services are gone, and `CartPersister`, `CartCompressor`, `CartSerializationCleaner` and every logger (`logger`, `Psr\Log\LoggerInterface`, `monolog.logger`) are private (probed in tier-app: `ServiceNotFoundException`). Public: `Doctrine\DBAL\Connection` and the container parameters.
- **Why not `CartPersister`:** `load()`/`save()` need a `SalesChannelContext` per cart (creating one per stored token would write contexts and dispatch cart events), `save()` resets `created_at` (which is Shopware's cart expiry: every cleaned cart would live 120 more days), writes `rule_ids` from the context, may delete the cart (`CartVerifyPersistEvent`), and `CartLoadedEvent` listeners would run. Not wanted for a maintenance pass.
- **Core's format, not a re-implementation:** each row is read with core's `CartCompressor::unserialize($payload, $compressed)` and written with `CartCompressor::serialize()`, built from the shop's parameters `shopware.cart.compress` and `shopware.cart.compression_method` (exactly as `cart.php` wires the service, minus the size cap). The constructor is marked `@internal` in core; it is identical in 6.7.14.0 and 6.7.16.x (`CartCompressor`, `CartPersister` load/save and `CartSerializationCleaner` diffed: only `CartPersister::exists()` added in 6.7.16), and the unit tests construct it on both static legs, so a change shows up in CI. If it can't be built, the uninstall logs an error and goes on.
- **What is removed:** cart extensions `mnDeliveryPlan`, `mnSingleDelivery`; delivery extension `mnDeliveryGroup`; plus any extension on the cart or its deliveries and any cart error whose class is in `Mn\MultiDelivery\` (also recognised as `__PHP_Incomplete_Class` by its stored name). After stripping, a remaining serialized `Mn\MultiDelivery\` object is logged as a warning.
- **Write:** `UPDATE cart SET payload, compressed WHERE token AND auto_increment AND created_at` (the values read): `created_at` and `rule_ids` unchanged, and a cart saved again by the customer in the meantime isn't overwritten (counted as skipped, logged).
- **Batches:** keyset on `auto_increment`, 100 rows per query; pre-filter `compressed <> 0 OR payload LIKE '%MultiDelivery%' OR payload LIKE '%mnSingleDelivery%'` (compressed rows can't be searched). Carts without plugin data aren't written.
- **Never fails:** every row in its own `try`; the whole run in a `try`; building the cleaner in a `try`. Skipped rows are logged by `auto_increment` only (the token is the customer's context token).
- **Logging:** no logger service is reachable, so a Monolog logger (core dependency) with `ErrorLogHandler` writes to PHP's error log: on the console when `error_log` isn't set, otherwise the configured file (dockware: `/var/log/php/fpm_errors.log`, also for the CLI).
- **Hooks checked:** `CartSerializationCleaner` / `CartBeforeSerializationEvent` run only when a cart is saved (they never touch carts at rest, and the plugin's listener would be gone after deactivation); `CartLoadedEvent` likewise. `PluginPreUninstallEvent`/`PluginPostUninstallEvent` are dispatched by core but a plugin can't subscribe to its own lifecycle once deactivated. No supported hook for carts at rest, hence the direct pass.
- **Redis cart storage:** not reached (the Redis connection service is private and the format differs); a notice is logged, documented as a limit.
- **Deactivation:** not cleaned. Deactivating keeps the plugin row and the code, so the classes stay loadable and the carts work (observed below); the plan is wanted again on re-activation. A `DeactivateContext` doesn't say whether an uninstall follows.

## Tests

| Check | Result |
|---|---|
| `tests/Unit/Service/StoredCartCleanerTest.php` (new, 10 tests): extensions and plugin errors removed, line items, deliveries, foreign extension and core error kept, `created_at` guard; gzip read and written; unreadable rows (bad gzip, not a cart) skipped and logged without the token, the next row still cleaned; cart without plugin data not written; batches continue after the last id; concurrently saved cart not overwritten; database failure logged, not thrown; incomplete plugin objects recognised by name, foreign incomplete objects kept; `fromContainer()` from parameters (Redis notice) and without a connection (null, error logged) | OK |
| Static lowest (`shopware/core` 6.7.14.0, PHPStan 2.1.0), `zend.assertions=1` | unit OK, 141 tests, 8 skipped (parity, allowed; skip check `--min-tests 131` exit 0); PHPStan level 8 no errors |
| Static highest (`shopware/core` 6.7.16.2, PHPStan 2.3.7) | unit OK, 141 tests, 8 skipped (skip check exit 0); PHPStan no errors (rerun after the doc edits: same) |
| tier-app (lock), working tree synced, example plugin installed as in CI | unit 141 tests, 8 skipped; seed; integration APP_ENV dev and test: OK, 21 tests, 2919 assertions each, skip check (`--min-tests 21`) 0 skipped; example plugin uninstalled and removed again; rows `cart` / `sales_channel_api_context` / `order` 833 / 12 / 12 before and after |
| `check-terms.py files` | same 16 known hits in `knowledge/decisions/ADR-0006…0008` only (T10's rewrite), none in the changed files |

## Observation in a throwaway shop (`dockware/shopware:6.7.16.0`)

Plugin from the working tree as a Composer package (path repository to a copy, `symlink: false`, version 2.0.0), `plugin:install --activate`, seed, `enabled` on. Split cart through the Store API for the seed customer: login, 3 × `MD-CI-PLENTY`, `toggle`, `add-group`, `move` 1 to `delivery-2` → 2 deliveries; stored row holds `DeliveryPlan` ×1, `DeliveryGroupInfo` ×2 and `mnSingleDelivery`.

| Run | Uninstall | Log (PHP error log) | Stored row after uninstall | After `composer remove` + `cache:clear`: `GET /store-api/checkout/cart` | `POST …/cart/line-item` |
|---|---|---|---|---|---|
| A: uncompressed | `--keep-user-data` | `removed the delivery plan from 1 stored carts (1 checked, 0 skipped)` | no plugin class, no `mnSingleDelivery`; `created_at` unchanged; 28481 → 27511 bytes | **200**, line item 3×, 1 delivery, extensions `cart-promotions` only | **200**, item added |
| B: gzip (`shopware.cart.compress: true`, reinstalled) | without keeping data | same, 1 cleaned | `compressed` 1, gunzipped payload without plugin classes; `created_at` unchanged | **200**, items kept | **200** |
| C: gzip, 4 rows (customer's cart, a copy under another token, an unreadable row `compressed=1` with non-gzip bytes, an uncompressed `a:0:{}` row) | `--keep-user-data` | `WARNING … stored cart #6 skipped: Failed to deserialize cart.` and `removed … from 2 stored carts (3 checked, 1 skipped)`; uninstall `[OK]` | both carts cleaned, `created_at` unchanged; the unreadable and the plain row untouched (the plain one not even read: pre-filter) | – | – |
| **Break run D**: uninstall with `$this->cleanStoredCarts()` commented out in the installed copy | `--keep-user-data` | nothing logged | `DeliveryPlan` ×1, `DeliveryGroupInfo` ×2 still in the payload | **500**: `Struct::getExtension(): Return value must be of type ?Struct, __PHP_Incomplete_Class returned` | **500**, same |

Settings: after A (kept data) `enabled` was still set; after B (no keep) the key was gone.

### Copied install in `custom/plugins` (deactivation question)

| Step | `GET /store-api/checkout/cart` | Stored plan |
|---|---|---|
| Copy into `custom/plugins/MnMultiDelivery`, install, activate (the broken cart of D heals: the classes load again), split | 200, 2 deliveries | yes |
| `plugin:deactivate`, `cache:clear` | **200** (1 delivery; `mnDeliveryPlan` still in the response), `POST line-item` 200 | kept (`DeliveryPlan` ×1) |
| Directory moved away **without uninstalling**, `plugin:refresh` (removes the plugin row), `cache:clear` | **500** (same TypeError) | – |
| Directory back, install, activate, split, `plugin:uninstall` (no keep): log `removed … from 1 stored carts`; directory deleted, `plugin:refresh`, `cache:clear` | **200**, items kept; `POST line-item` 200 | removed |

Result: deactivation alone doesn't break (T9's inference "autoloading only while active" was wrong: `DbalKernelPluginLoader` loads every plugin row, and `registerPluginNamespaces()` registers PSR-4 regardless of `active`). It breaks only when the code disappears without an uninstall; documented as a limit with the remedy (put the code back, uninstall, remove).

Containers `md-t9c-shop` and `md-t9c-static` removed.

## Review follow-up

After the review: `set_time_limit(0)` at the start of `clean()` (an uninstall from the administration is a web request); serialized enums (`E:`) included in the leftover check; `MnMultiDelivery::cleanStoredCarts()` logs an error when the plugin has no container; the `fromContainer()` test now cleans one uncompressed row and asserts it is written gzip-compressed (the shop's parameters reach the compressor); data page: skipped carts (install and uninstall again before removing the code), many carts (`bin/console plugin:uninstall`), carts saved by requests during the uninstall; unit floor 141 in `tests.yml` and CLAUDE.md.

| Check | Result |
|---|---|
| Static lowest (6.7.14.0, PHPStan 2.1.0), `zend.assertions=1` | unit OK, 141 tests, 392 assertions, 8 skipped; skip check `--min-tests 141` exit 0; PHPStan no errors |
| Static highest (6.7.16.2, PHPStan 2.3.7) | same |
| actionlint (`--network none`, workflow on stdin) | exit 0 |
| `check-terms.py files` | 16 known ADR hits only, none in changed files |

Integration not re-run: the only behaviour change in `src/` is `set_time_limit(0)` and one log line.
