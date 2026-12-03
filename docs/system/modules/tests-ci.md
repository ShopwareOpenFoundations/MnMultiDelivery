# Module: tests-ci (Tests & CI)
_Path: tests/, .github/workflows/tests.yml, phpunit.xml.dist, phpstan.neon.dist, composer.json (scripts)_
_Rewritten 2026-11-30 for 2.0.0 (FEAT-0001); first written 2026-11-17 by /onboard._

## Responsibility

Holds the PHPUnit unit suite (no DB, no kernel), the integration suite (real Shopware kernel, writes and removes its own data), PHPStan level 8, the CI helper scripts (seed, version resolver, skip check, build check, admin override check) and the release tools (term scanner, rewrite verifier). [verified: phpunit.xml.dist, phpstan.neon.dist, tests/ci/*, tests/release/*]
One GitHub Actions workflow with five jobs: `versions`, `static`, `builds`, `integration`, `tag-check`. [verified: .github/workflows/tests.yml]

## Entry points and interfaces

Composer scripts [verified: composer.json `scripts`]: `composer test` (unit), `composer test:integration`, `composer phpstan` (`--memory-limit=2G`).

Local (no PHP on the host is fine: use a dockware Shopware 6.7 container; commands from CONTRIBUTING.md and CLAUDE.md) [verified: run 2026-11-30]:
```
SHOPWARE_DIR=<shop root> <shop root>/vendor/bin/phpunit --testsuite unit
php tests/ci/seed.php <shop root> > env        # five MN_MULTI_DELIVERY_* variables; export them
../../../vendor/bin/phpunit --testsuite integration   # from custom/plugins/MnMultiDelivery
php tests/ci/check-admin-overrides.php <shop root>/vendor/shopware/administration/Resources/app/administration/src
php tests/ci/check-builds.php                  # --write after a rebuild
```

CI (`.github/workflows/tests.yml`; triggers: push to `main`, tags `[0-9]+.[0-9]+.[0-9]+` without `v`, every pull request; `permissions: contents: read`; third-party actions pinned by SHA) [verified]:
- `versions`: `python3 -I tests/ci/resolve-shopware-versions.py` reads Packagist and outputs 6.7.14.0, the newest stable 6.7 and `trunk`; fails without a fallback.
- `static` (6.7.14.0 lowest deps / PHP 8.2; newest highest / PHP 8.3 and 8.4): asserts the installed `shopware/core`; `composer phpstan`; `composer test` with JUnit; `check-skips.php` (only `WarehouseStrategyParityTest::*` allowed, `--min-tests 131`).
- `builds`: `php tests/ci/check-builds.php` (source hash in `src/Resources/app/build-sources.sha256`, build outputs present).
- `integration` (6.7.14.0, newest, `trunk` with `continue-on-error`): `shopware/github-actions/setup-extension` (pinned by SHA, `install-storefront: true`); version assertion; example plugin copied, installed and activated; admin override check; seed into `$GITHUB_ENV`; integration suite with JUnit; `check-skips.php` (nothing allowed, `--min-tests 21`); JUnit artifact.
- `tag-check` (tag runs only): tag = `composer.json` `version`, `CHANGELOG.md` has `## <version>`.

Helper scripts:
- `tests/bootstrap.php`: Shopware autoload from `SHOPWARE_DIR`, then the shop the plugin sits in, then the plugin's `vendor/`. [verified]
- `tests/ci/seed.php <shop root>`: idempotent (looks rows up by fixed numbers and names, creates what's missing); prints `MN_MULTI_DELIVERY_SALES_CHANNEL_ID`, `_CUSTOMER_ID`, `_PRODUCT_ID`, `_ABROAD_ADDRESS_ID`, `_PAYMENT_METHOD_ID`; fails loudly (exit 1, message on stderr) when a fixture can't be created. [verified]
- `tests/ci/check-skips.php <junit> [--min-tests N] [--allow pattern]`: fails on any skip not allowed and on fewer tests than the floor. [verified]
- `tests/ci/check-builds.php [--write] [--root DIR]`: SHA-256 over the git-tracked sources of `src/Resources/app/{administration,storefront}/src`. [verified]
- `tests/ci/check-admin-overrides.php` with `tests/ci/admin-overrides.json` (`sw-order-detail`: `orderDetailTabs`, block `sw_order_detail_content_tabs_extension`). [verified]
- `tests/release/check-terms.py` (files, history, objects, idents, inventory, table) and `tests/release/verify-rewrite.py`: see RELEASING.md. [verified]

Build scripts: `bin/build-storefront.sh` and `bin/build-administration.sh` are the shop's scripts (shop root), not the plugin's; the builds are committed (ADR-0015). [verified]

## Data model

No tables or migrations belong to this module. What the integration tests need [verified: seed.php, IntegrationTestCase.php]:
- The five seed variables; `IntegrationTestCase::env()` skips with a message when one is missing, and the CI skip check turns such a skip red.
- Seeded rows in the first storefront sales channel: products `MD-CI-PLENTY` (stock 50) and `MD-CI-FEW` (stock 2) with an own tax `MD CI standard` (the shop's home rate) and a tax rule at a different rate for the abroad country; an abroad country (first of AT, NL, FR, BE that is active and shippable) assigned to the channel; customer `MD-CI-1` (`md-ci@example.com`) with two home addresses and one abroad; an active invoice (else prepayment) method; a shipping method whose rule matches both countries.
- DB and env come from the shop (`.env` if present, else the process environment, as setup-extension provides). Tests run with `APP_ENV` dev or test (both verified).
- Tests write real data (persisted settings via `setSetting()`, logged-in contexts, carts, orders placed through the Store API and `CartOrderRoute`) and remove it in tearDown; leftovers were checked by row counts in tier-app and throwaway shops (evidence in `specs/public-stable-release/evidence/`).

## Dependencies
- Uses: `src/` classes under test; Shopware's test helpers (`Generator`, `StaticSystemConfigService`); `examples/MnMultiDeliveryExample` (ExamplePluginTest, PHPStan, installed in the CI shop); `phpunit/phpunit ^11.5`, `phpstan/phpstan ^2.1` (2.1.0 is the lowest leg and reports no errors). [verified]
- Used by: RELEASING.md (release gate), docs/compatibility.md (*How compatibility is checked*). [verified]

## Patterns and conventions

- `Mn\MultiDelivery\Tests\Unit\<Area>\` mirrors `src/<Area>`; `tests/Unit/Docs/DataPageTest.php` checks the data page against config.xml, the custom field installer and the cart extension constants. [verified]
- `#[CoversClass]` on most unit tests; `failOnRisky` and `failOnWarning` on; unit tests pass with `zend.assertions=1` (CI images' default). [verified]
- Integration tests extend `IntegrationTestCase`: `storeApi()` (real kernel requests with access key and context token), `loggedInToken()`, `setSetting()` (persisted, restored in tearDown) or `configure()` (in-process memoized config), `trackOrders()`/`cleanUpOrdersOf()`; new tests use seed ids only, never `product()` (which picks from the local catalogue). [verified]
- One integration run at a time per database; tests change settings and place orders, so only in a test shop (CONTRIBUTING.md). [verified]
- PHPStan: level 8, paths `src`, `tests`, `examples/MnMultiDeliveryExample/src`, `treatPhpDocTypesAsCertain: false`, `reportUnmatchedIgnoredErrors: false` (Commercial classes unknown in CI). [verified]
- `composer.lock` is gitignored: both static legs resolve fresh each run. [verified]

## Tests

Unit: 131 tests (8 `WarehouseStrategyParityTest` cases skip without SwagCommercial). Integration: 21 tests [verified: run 2026-11-30]:
- `SplitCartTest` (7): manual and availability splits of real carts, Rule Builder condition, allocation listeners, blocked payment handlers, shipping methods of other sales channels.
- `OrderConversionTest` (1): each delivery becomes an order delivery with its group; `SplitOrderConvertedEvent` once.
- `StoreApi/DeliveryPlanRouteTest` (8): planner state against the schema and every action, each with the documented response and refused inputs.
- `SeparateOrder/SeparateOrderPlacementTest` (3 methods, 5 runs with data sets): two countries with their taxes; everything abroad keeps the customer logged in; a failing main order cancels the placed order and its payment.

Not covered by automated tests (README *Known limitations*): the storefront controller, the planner JS, the admin *Deliveries* tab, the warehouse rule outside the by-hand parity check; also `DeliveryNoteSubscriber`, the mail and finish-page subscribers and the plugin lifecycle (uninstall observed by hand, `specs/public-stable-release/evidence/t9-gate.md`).

## Risks

- Integration tests reach Shopware internals by reflection (`calculator`, config store, persister); trunk may break them, and trunk is allowed to fail. [verified code; inferred risk]
- setup-extension's nested actions (`shopware/setup-shopware@main`, `shopware-version@main`) float. [verified]
- No dockware image for 6.7.14.0: the lowest version's integration run happens only in CI. [verified]
- No coverage reporting or threshold. [verified]
- The integration job doesn't run with SwagCommercial; the Commercial check is by hand before each release (ADR-0008, RELEASING.md section 4). [verified]

## Open questions
- Should `admin-overrides.json` list more components? Today the plugin overrides only `sw-order-detail`. [verified for the JSON]
- Policy for reacting to a red trunk leg isn't written down.

## Learnings and decisions (FEAT-0001 retro)
- [LRN-0003](../../../knowledge/learnings/LRN-0003-run-suites-locally-the-way-ci-runs-them.md): Before a push, run the suites as CI does: example plugin active, lowest core and lowest PHPStan leg; assert containment on extensible registries; hash `git ls-files` content.
- [LRN-0005](../../../knowledge/learnings/LRN-0005-integration-kernel-and-cart-persistence-quirks.md): Integration kernel quirks (memoized config, cart and context persistence): clean rows by token, write and restore settings, export conditionally seeded fixtures.
- [LRN-0007](../../../knowledge/learnings/LRN-0007-verify-history-rewrites-per-commit.md): Release tools verify a history rewrite per commit, compare remote with replaced ids and local refs by command, scratch git work sets an explicit identity.
- [LRN-0008](../../../knowledge/learnings/LRN-0008-close-releases-only-after-the-post-publish-task.md): A release isn't closed until the after-publish task ran; each owner step gets a checkable line (Packagist JSON, rulesets, `ls-remote`).
