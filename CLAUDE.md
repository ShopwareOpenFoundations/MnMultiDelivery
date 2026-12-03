# Multi Delivery (Shopware 6.7 plugin)

Customers split one order into several deliveries (own address and shipping method each), by rule, optionally as separate orders. Start with `docs/system/overview.md`, then the module docs in `docs/system/modules/`. Decisions and learnings: `knowledge/INDEX.md`. Features: `specs/INDEX.md`.

## Commands
Verified on 2026-12-03 in dockware Shopware 6.7.14.0 and 6.7.16.0 shops (PHP 8.2); PHPStan ran in those shops with the PHPStan 2.1.0 phar (6.7.14.0) and the newest phar (6.7.16.0). The tests need Shopware's classes: `tests/bootstrap.php` uses `SHOPWARE_DIR`, then the shop the plugin sits in (`custom/plugins/MnMultiDelivery`), then the plugin's own `vendor/`.

| What | Command | Result on 2026-12-03 |
|---|---|---|
| Unit tests | `SHOPWARE_DIR=<shop root> <shop root>/vendor/bin/phpunit --testsuite unit` (or `composer test` after `composer install`, as CI does); must pass with `zend.assertions=1` | 167 tests, 8 skipped (Commercial warehouse parity) |
| PHPStan (level 8) | `composer phpstan` (CI: lowest deps = Shopware 6.7.14.0 with PHPStan 2.1.0, and highest) | no errors on both |
| Integration tests | plugin installed and active in a **test** shop; `php tests/ci/seed.php <shop root> > env` (idempotent; prints `MN_MULTI_DELIVERY_SALES_CHANNEL_ID`, `_CUSTOMER_ID`, `_PRODUCT_ID`, `_ABROAD_ADDRESS_ID`, `_PAYMENT_METHOD_ID`); export them; from `custom/plugins/MnMultiDelivery`: `../../../vendor/bin/phpunit --testsuite integration` (APP_ENV dev or test). Tests write settings and orders and clean up; one run at a time per database. `DeliverySeparationTest` needs the example plugin active. After changing service wiring, delete `<shop>/var/cache/*`: `cache:clear` doesn't refresh the non-debug containers the tests boot | 29 tests, no skips |
| Skip check | `php tests/ci/check-skips.php <junit.xml> --min-tests <n> [--allow <pattern>]` (CI: unit 167 with the parity test allowed, integration 29 with nothing allowed) | exit 0 |
| Admin override check | `php tests/ci/check-admin-overrides.php <shop>/vendor/shopware/administration/Resources/app/administration/src` | 1 component checked, 0 problems |
| Build check | `php tests/ci/check-builds.php` (after a rebuild: `--write`, needs a git work tree) | builds recorded, outputs present |
| Release tools | `python3 -I tests/release/check-terms.py files\|history\|objects\|idents --expect m.naczenski@shopware.com\|inventory`, `python3 -I tests/release/verify-rewrite.py`; see RELEASING.md | – |
| Install in a shop | `composer require mnaczenski/multi-delivery`, `bin/console plugin:refresh && bin/console plugin:install --activate MnMultiDelivery && bin/console theme:compile && bin/console cache:clear` (README) | installs and activates |

There's no PHP locally on the author's machine; a dockware container works (copy the working tree with `COPYFILE_DISABLE=1 tar --no-xattrs` (plain macOS `tar` adds `._*` files that PHPUnit reports as broken test classes), not `git archive`: the export rules in `.gitattributes` leave out `tests/`).

**CI** (`.github/workflows/tests.yml`): Shopware 6.7.14.0 and the newest released 6.7, resolved from Packagist on every run; trunk as an early warning (integration only, allowed to fail). Jobs: `versions`, `static` (PHPStan, unit, skip check), `builds`, `integration` (example plugin installed, admin override check, seed, suite, skip check), `tag-check` (tags `1.0.0` style, no `v`). Actions pinned by SHA. SwagCommercial isn't in CI: before a release run `WarehouseStrategyParityTest` and the quote/subscription check by hand (RELEASING.md section 4; last: 2.1.0 with SwagCommercial 7.16.0).

**Building assets:** `bin/build-storefront.sh` and `bin/build-administration.sh` are the **shop's** scripts (shop root, plugin active, Node needed; admin with `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1`), not the plugin's. `dist/` and `public/administration` stay committed until release zips exist (ADR-0015; ADR-0007 postponed): after changing anything under `src/Resources/app/{administration,storefront}/src`, rebuild, copy the builds into the plugin and run `php tests/ci/check-builds.php --write`; CI fails otherwise.

## Conventions (observed in the code)
- `declare(strict_types=1);` in every PHP file; constructor injection with `private readonly` properties; services registered in `src/Resources/config/services.php` (PHP config, not XML).
- **Public API vs internal:** classes promised stable carry the docblock `Public API: stable within a major version`; everything else is `@internal`. Anything listed in `docs/compatibility.md` (classes, events, service tags, custom fields, Twig block names, snippet keys, Store API fields, setting keys) only changes in a major version. Update `docs/compatibility.md` and the README "Extending" section with every public change.
- Extension points are service tags (`mn.multi_delivery.strategy`, `.blocker`, `.address_policy`, `.separation`), decoration (`ShippingCostPolicyInterface`, `AbstractDeliveryPlanRoute`) and events in `src/Event`. New extension points belong in `examples/MnMultiDeliveryExample` and `tests/Unit/Example/ExamplePluginTest.php`.
- No database tables: state in the cart extension `mnDeliveryPlan`, config `MnMultiDelivery.config.*`, order custom fields `mn_multi_delivery` / `mn_multi_delivery_orders` (installed by `CustomFieldInstaller`).
- Error codes `MN_MULTI_DELIVERY__*` (see `MultiDeliveryException`); storefront errors as `error.MN_MULTI_DELIVERY__*` snippets.
- Texts in English and German (storefront snippets, admin snippets, mail); keep both in sync.
- Tests mirror `src/` under `tests/Unit/<Area>`; shared fixtures in `tests/Fixtures.php`; integration tests extend `tests/Integration/IntegrationTestCase.php` and read the seed environment variables.
- Every version gets a `CHANGELOG.md` entry (`## x.y.z`, bold feature names, new public API named explicitly) and the README is updated with it; version in `composer.json`.
- SwagCommercial is optional and not a Composer dependency: code touching it (warehouse rule, quote/subscription detection) must work without it. Before a release, run `WarehouseStrategyParityTest` in a shop with Commercial (ADR-0008); CI skips it.
- **Never write the live shop's references** (its name, domains, theme names, server, paths, IP addresses, deploy or backup details, machine host names) into files, commit messages or tags; the docs stay generic. Check with `python3 -I tests/release/check-terms.py files` (and `history`, `idents`) before committing; RELEASING.md section 2 explains the term list. Commits use the repository-local identity `m.naczenski@shopware.com`.
- Public API changes follow the binding promise (ADR-0014): only in a major version, deprecated in a minor version before.
- Lifecycle claims (install, update, uninstall with and without keeping data, code removed with data left, incl. stored carts) are observed in a throwaway shop before they are planned or documented; docs name the version observed (LRN-0001). Uninstall code uses only `Connection` and container parameters (LRN-0006).
- Every documented error code, refusal or "no effect" is backed by a test assertion or a cited code line; unchecked claims in a plan are marked `[assumption]` (LRN-0002).
- Integration tests clean cart and context rows by the tokens they created and restore settings they wrote; memoized config isn't reset between kernel requests (LRN-0005).
- History rewrites are verified commit by commit; "remote equals local" and "no replaced id published" are checked by command, not by reading (LRN-0007).
- A release feature stays `in-progress` until its after-publish task has run; every owner step (Packagist, rulesets, tags) gets a checkable line in that task (LRN-0008).
