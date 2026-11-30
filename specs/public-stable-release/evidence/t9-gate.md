# T9 evidence: local release gate (partial, stopped)

Date: 2026-11-30. Repository at `f40df8c` (T1–T8, T6b committed). Shops: tier-app (dockware Shopware 6.7.16.0, PHP 8.2; shop lock held for every run, released afterwards) and throwaway `dockware/shopware:6.7.16.0` containers (no published ports, one at a time, removed afterwards). Static legs in a throwaway `php:8.2-cli` container (Composer 2 copied from `composer:2`, extensions `intl gd zip pdo_mysql bcmath`, removed afterwards).

**Status:** the run stopped at the stored-cart check (see *Stored cart after the plugin is removed*; the orchestrator's instruction for a broken stored cart was to stop and report) and continued on the orchestrator's go-ahead; the stored-cart issue stays open with the owner. Everything else is in the sections after it.

## tier-app (6.7.16.0, working tree of `f40df8c` synced with tar, example plugin installed as in CI)

| Check | Result |
|---|---|
| Unit, `php -d zend.assertions=1` | OK, 131 tests, 340 assertions, 8 skipped (`WarehouseStrategyParityTest`, Commercial missing) |
| Skip check, unit (`--min-tests 131`, parity allowed) | exit 0, 8 allowed, 0 unexpected |
| Admin override check | 1 component checked, 0 problems |
| `php tests/ci/check-builds.php` | exit 0: 16 source files, hash `45b961a7…72dc`, builds recorded, outputs present |
| Seed | exit 0, the five variables printed |
| Integration, APP_ENV dev / test (`--display-skipped --display-incomplete`) | OK, 21 tests, 2919 assertions each, no skips |
| Skip check, integration (`--min-tests 21`, nothing allowed) | exit 0 both |
| Integration, `--order-by=random`, test and dev | OK, 21 tests each |
| Rows `cart` / `sales_channel_api_context` / `order` before → after | 833 / 12 / 12 → 833 / 12 / 12 |

The example plugin was uninstalled and removed from tier-app afterwards (it wasn't installed before).

Note: `git archive` can't be used to sync a test copy: the `.gitattributes` export rules leave out `tests/`.

## Static legs (throwaway `php:8.2-cli`, PHP 8.2, `zend.assertions => 1` image default)

| Leg | Installed | PHPStan | Unit | Skip check (`--min-tests 131`) |
|---|---|---|---|---|
| `composer update --prefer-lowest` | `shopware/core` 6.7.14.0, PHPStan 2.1.0 | **1 error** | OK, 131 tests, 8 skipped | exit 0 |
| `composer update` (highest) | `shopware/core` 6.7.16.2, PHPStan 2.3.7 | no errors | OK, 131 tests, 8 skipped | exit 0 |

The lowest-leg error (CI's `static` job on 6.7.14.0 would fail):

```
tests/Unit/Docs/DataPageTest.php:145: Parameter #2 $events of class EntityWrittenContainerEvent constructor expects
NestedEventCollection<EntityWrittenEvent<…>>, NestedEventCollection<NestedEvent> given.
```

`DataPageTest.php` came with T8 (`e52c2cc`), after T4's last lowest-leg run; it isn't a T9 file. Checked in the scratch copy only: replacing the line with `return EntityWrittenContainerEvent::createWithWrittenEvents([], $context, []);` (and dropping the `NestedEventCollection` import) gives no PHPStan error on both legs and `DataPageTest` passes (3 tests) on both.

## Fresh throwaway shop as CI stand-in (6.7.16.0)

Working tree copied to `custom/plugins/MnMultiDelivery`, `plugin:install --activate MnMultiDelivery`; example plugin copied and installed exactly as CI does; seed: exit 0. Integration APP_ENV test and dev: OK, 21 tests, 2919 assertions each, skip check (`--min-tests 21`) exit 0; `--order-by=random` (test): OK. Rows `cart` / `sales_channel_api_context` / `order` afterwards: 0 / 0 / 0.

**6.7.14.0:** no `dockware/shopware:6.7.14.0` image exists (as recorded by T6/T6b), so the lowest supported version runs only in CI (integration leg `v6.7.14.0`); the static legs above cover 6.7.14.0 for PHPStan and unit tests.

## README flows in a fresh throwaway shop (6.7.16.0)

Package source standing in for Packagist: a Composer `artifact` repository holding `git archive --format=zip HEAD` of `f40df8c` (the export rules applied, as in GitHub's zipball; `composer.json` says `2.0.0`). Deviation from the plan's "local VCS copy aliased to 2.0.0": a VCS repository would install from source and ignore the export rules; the zip is what Packagist users get.

1. **Copied 1.4.0 install with data:** `git archive f518859` in `custom/plugins/MnMultiDelivery`, installed and activated. Settings: `enabled`, `countryMode` `separateOrders`, `extraDeliveryCosts` `free` for all sales channels, `cartHint` off for the storefront channel. Seed (2.0.0's, shop fixtures only) for customer, abroad address and tax. A checkout through the Store API with three deliveries (one abroad as a separate order, one to a second home address): 2 orders. One `mnMultiDeliveryCount` rule condition added to a rule.
2. **Switch per README** (*Switching from a copied or cloned install*): the project's `composer.json` didn't require `mn/multi-delivery`; `custom/plugins/MnMultiDelivery` deleted; `composer require mnaczenski/multi-delivery` (resolved `^2.0`, installed 2.0.0 into `vendor/`), `plugin:refresh`, `plugin:update MnMultiDelivery` ("updated successfully"), `theme:compile`, `cache:clear`. Plugin 2.0.0 active. Custom field sets, both custom fields, every config row (MD5 over all `MnMultiDelivery.*` rows) and the order and order-delivery custom-field values (MD5) unchanged. The dist holds `src`, `docs` (without `docs/system` and the video), `examples`, README, CHANGELOG, LICENSE, SECURITY, CONTRIBUTING, `composer.json`; no `tests`, `specs`, `knowledge`. Admin bundle present in `public/bundles/mnmultidelivery/administration` (`.vite/entrypoints.json`, `manifest.json`, the JS and CSS assets); the storefront JS in the compiled theme.
3. **Confirm page (README *Installation* step 3, *Configuration*):** *Let customers split their order* set for the storefront channel; logged in through the storefront login form, 2 items in the cart; confirm page 200 with the planner. Planner forms: toggle, add delivery, move 1 item to delivery 2, *New address* for delivery 2 (home country): each 302 back to the confirm page; confirm page 200 with 2 deliveries (numbers 1 and 2), the new address shown in delivery 2, no error alert, the planner script `mn-multi-delivery/mn-multi-delivery.js` loaded. The address was added to the customer's address book (3 → 4).

## Uninstall, observed (README *Uninstalling*)

Data before: 2 config rows per channel and 11 for all channels, both custom field sets, order-delivery and order values (4 delivery rows and 3 order rows: the delivery note below creates a versioned copy of its order), the customer's 4 addresses (one from the planner), 1 rule condition, 1 delivery note created through the Admin API with `config.mnOrderDeliveryId`, 1 stored cart with the plan.

| After | Custom field sets / fields | `MnMultiDelivery.*` config | Order and delivery values | Addresses | Rule condition | Delivery note config | `public/bundles/mnmultidelivery` |
|---|---|---|---|---|---|---|---|
| `plugin:uninstall --keep-user-data` | both stay | all stay (MD5 unchanged) | unchanged (MD5) | 4 | stays | stays | stays |
| then `composer remove`, `theme:compile`, `cache:clear` | stay | stay | unchanged | 4 | stays; rule `invalid` = 1 once a storefront request loaded the rules | stays | **stays** (the `administration` build files) |
| reinstall (`composer require`, `plugin:install --activate`) | stay | **settings for all sales channels reset to the defaults** (`enabled` false, `countryMode` `sameCountry`, `extraDeliveryCosts` `each`); per-channel values stay | unchanged | 4 | rule valid again | stays | – |
| `plugin:uninstall` (no keep) | **deleted** | **deleted** (all channels and per channel: 0 rows) | unchanged (MD5) | 4 | stays | stays | stays |
| then `composer remove`, `theme:compile`, `cache:clear` | – | – | unchanged | 4 | stays, rule `invalid` = 1 | stays | **stays** |
| install again | created again | defaults (11 rows for all channels, 0 per channel) | unchanged | 4 | rule valid | stays | – |

After `composer remove` and `theme:compile`, the storefront no longer references the plugin's script (the theme no longer contains it).

Differences to `docs/data-and-privacy.md` (corrected in `f62de98`): (1) the plugin's files in `public/bundles/mnmultidelivery` are **not** removed by uninstalling or by `composer remove` (page: "removed"); (2) reinstalling after keeping user data does **not** continue with every setting: Shopware writes the plugin's defaults for all sales channels on install, only per-channel values survive (page: "Installing … again continues with them"). Everything else on the page matched.

## Stored cart after the plugin is removed: **breaks the Store API**

A customer cart split on the confirm page (stored in the `cart` table, uncompressed; its serialized payload holds one plugin object, `Mn\MultiDelivery\Cart\DeliveryPlan`, the `mnDeliveryPlan` cart extension), then the plugin uninstalled and its code removed with `composer remove`:

| Request with that customer's context | Plugin installed | Code removed (kept data) | Reinstalled | Code removed (data deleted) |
|---|---|---|---|---|
| storefront `/checkout/cart`, `/checkout/confirm` | 200 | 200 (cart shown) | 200 | 200 |
| `GET /store-api/checkout/cart` | 200 | **500** | 200 | **500** |
| `POST /store-api/checkout/cart/line-item` | – | **500** | – | – |
| `GET /store-api/checkout/cart` with a new context (no plugin data) | – | 200 | – | – |

The 500 is a `TypeError`: `Struct::getExtension(): Return value must be of type ?Struct, __PHP_Incomplete_Class returned` (`ExtendableTrait.php:53`), from Shopware's `StructEncoder::encodeExtensions()` called by `StoreApiResponseListener::encodeResponse()`: the cart unserializes with the plan as `__PHP_Incomplete_Class`, the cart calculation works (the storefront renders it), and the Store API's JSON encoding of the cart's extensions fails. Every Store API route returning that cart fails for that customer until the cart is ordered through the storefront, deleted, or expires (Shopware's cart lifetime, 120 days by default); a storefront visit re-saves the cart with the incomplete object, it doesn't heal it.

Deactivating a Composer install (code still autoloadable from `vendor/`) doesn't trigger it (200). Not checked: deactivating or uninstalling a copied install in `custom/plugins` without removing it (Shopware registers the autoloading of a plugin in `custom/plugins` only while it is active, so the same 500 is expected there; inferred, not observed). The cause is Shopware's encoder and applies to any plugin that stores an object of its own in the cart; the plugin can't run code after it is removed. Handed to the orchestrator for an owner decision (fix in the plugin, e.g. remove the extension from stored carts on uninstall or store it as a core struct; document it in the README and the data page; or report to Shopware).

## Continued after the orchestrator's go-ahead (stored-cart issue left open with the owner)

### Static legs after the DataPageTest fix (throwaway `php:8.2-cli`, `zend.assertions => 1`)

| Leg | PHPStan | Unit | Skip check (`--min-tests 131`) |
|---|---|---|---|
| lowest: `shopware/core` 6.7.14.0, PHPStan 2.1.0 | no errors | OK, 131 tests, 8 skipped (parity) | exit 0 |
| highest: `shopware/core` 6.7.16.2, PHPStan 2.3.7 | no errors | OK, 131 tests, 8 skipped | exit 0 |

actionlint 1.7.12 (`--network none`, workflow on stdin) on `tests.yml` with the floors 131 (unit) and 21 (integration): exit 0, no findings.

### SwagCommercial check (ADR-0008, RELEASING.md section 4)

Throwaway `dockware/shopware:6.7.16.0` (no published ports, removed afterwards). The Shopware package token came from an env file outside the repository through `docker run --env-file`; inside, `COMPOSER_AUTH` was built from the environment by a script (never on a command line, never printed, no `auth.json` written). `composer config repositories.shopware-packages composer https://packages.shopware.com`, `composer require store.shopware.com/swagcommercial`: resolved **SwagCommercial 7.16.0** (requires `shopware/core >=6.7.16.0 <6.8`), installed and activated. Plugin (working tree) and example plugin installed as in CI; seed.

| Check | Result |
|---|---|
| `--testsuite unit --filter WarehouseStrategyParityTest` | runs (not skipped): OK, 8 tests |
| Unit suite, `zend.assertions=1` | OK, 131 tests, 348 assertions, **no skips** |
| Integration suite, APP_ENV test and dev, Commercial active | OK, 21 tests, 2919 assertions each |
| Scratch test (container copy only, not committed): Commercial's markers | `QuoteToCartConverter::ORIGINAL_QUOTE_ID` = `originalQuoteId`, `SubscriptionContextStruct::SUBSCRIPTION_EXTENSION` = `subscription` (the names `SplitGuard` checks) |
| same: cart of `MD-CI-FEW` × 4, plan on, availability rule | 2 deliveries (control) |
| same cart with the quote extension exactly as `QuoteToCartConverter` adds it (`IdStruct`) | 1 delivery (not split) |
| same cart with a context carrying Commercial's `SubscriptionContextStruct` | 1 delivery (not split) |
| Break: `SplitGuard`'s quote check disabled (container copy, restored) | the quote test fails, the others pass |

README *Known limitations* names the checked versions (Shopware 6.7.16.0, SwagCommercial 7.16.0).

### Final run on the final content (tier-app, shop lock held, example plugin installed as in CI and removed again)

After the DataPageTest fix, the schema descriptions and the data page changed (both read by tests): unit 131 tests, 8 skipped (parity, allowed; skip check `--min-tests 131` exit 0); `check-builds.php` exit 0; admin override check 0 problems; seed; integration APP_ENV dev and test 21 tests, 2919 assertions, no skips (skip check `--min-tests 21` exit 0 both); `--order-by=random` OK. Rows `cart` / `sales_channel_api_context` / `order`: 833 / 12 / 12 before and after.

### Term scanner (`python3 -I tests/release/check-terms.py`, categories and locations only)

`files` after the docs/system commit: exit 1, 442 files, hits only in `knowledge/decisions/ADR-0006…`, `ADR-0007…` and `ADR-0008…` (category shop-name, which the ssh-alias category shares; HEAD and working tree). These are pre-rewrite lines from `f518859` (ADR-0007 re-touched by T7's `e46cf9f`); T10's rewrite removes them. No hit in docs/system any more (T9 rewrote those sentences generically and removed the absolute local path), none in this feature's files, no new file.

`inventory` (informational, for T10):

```
SUMMARY	files	files scanned 442	hits 16	compressed (not scanned, flagged) 0
SUMMARY	files	shop-name	hits 8	locations 6
SUMMARY	files	ssh-alias	hits 8	locations 6
SUMMARY	history	commits scanned 42	hits 1957	compressed (not scanned, flagged) 0
SUMMARY	history	commit-domain	hits 14	commits 7
SUMMARY	history	commit-host	hits 14	commits 7
SUMMARY	history	shop-name	hits 964	commits 9
SUMMARY	history	ssh-alias	hits 964	commits 9
SUMMARY	history	workspace-dir	hits 1	commits 1
SUMMARY	objects	objects scanned 1305	hits 1943	compressed (not scanned, flagged) 0
SUMMARY	objects	commit-domain	hits 36	locations 11
SUMMARY	objects	commit-host	hits 42	locations 12
SUMMARY	objects	shop-name	hits 932	locations 223
SUMMARY	objects	ssh-alias	hits 932	locations 223
SUMMARY	objects	workspace-dir	hits 1	locations 1
SUMMARY	inventory	total hits 3916 (informational; files/history/objects fail on any hit)
```

Against T3's inventory: history shop-name 9 commits instead of 8; the additional one is on `main`, `e46cf9f` (T7), a changed line of ADR-0007 (known file, same category). On `main` only `f518859` and `e46cf9f` add such lines; the rest is the local-only side branch. Identities: still the 7 known commits with the machine address (commit-host/commit-domain), none of this feature's commits (`idents`: 14 wrong identities = 7 commits × author and committer, as before; all 24 commits since the planning commit `eba66e8` use `m.naczenski@shopware.com`).

### Consistency

| Check | Result |
|---|---|
| `mn/multi-delivery` outside `specs/`, `knowledge/` | only the README switch step, the CHANGELOG 2.0.0 intro and upgrade note, the history note in `docs/system/overview.md` and RELEASING.md's Packagist step (all name it as the old package) |
| Version | `composer.json` `2.0.0`, CHANGELOG top `## 2.0.0`; example `mnaczenski/multi-delivery-example` requires `mnaczenski/multi-delivery ^2.0` |
| Repository URLs | only `github.com/ShopwareCommunityProjects/MnMultiDelivery` (and Shopware's) |
| Tag naming | workflow trigger `[0-9]+.[0-9]+.[0-9]+`, tag check; RELEASING.md `1.0.0` style; `v*` only as the old tags to delete |
| Supported range and CI wording | README (Requirements, Limitations, Support), compatibility.md, CHANGELOG 2.0.0, CONTRIBUTING, `tests.yml`: "Shopware 6.7.14 and newer 6.7 releases; CI on 6.7.14.0 and the newest released 6.7, resolved on every run; trunk as an early warning" |
| 12-month period | README, compatibility.md (promise and Versions), CHANGELOG, SECURITY.md; best effort, API promise unchanged |
| R7 limitations | README *Known limitations*: storefront controller, planner JS, admin Deliveries tab, warehouse rule untested; SwagCommercial by hand with the checked versions; supported versions only |
| R11 topics | README: Composer install, activation per sales channel, update, switch from a copied install, uninstall (with/without data), configuration, supported range, support promise, versioning, 12-month period, known limitations |
| R13 | SECURITY.md: private channel (Shopware's form), what to include, what may happen next, supported versions. CONTRIBUTING.md: setup, tests, test-shop rules (one run at a time, tests clean up, compiled container, admin build flag), builds, conventions, submitting |
| `api-review.md` | every one of the 24 classes with the public docblock named; every compatibility.md section reviewed (part A) |
