# Contributing

Thank you for helping. Bug reports and feature ideas go into [GitHub issues](https://github.com/ShopwareCommunityProjects/MnMultiDelivery/issues); security problems never do: see [SECURITY.md](SECURITY.md). Changes come as pull requests. Support is best effort, so a review can take a while.

This plugin is an Open Foundation of the [ShopwareCommunityProjects](https://github.com/ShopwareCommunityProjects) organisation and follows its contribution rules: the rules of Shopware's own [CONTRIBUTING.md](https://github.com/shopware/shopware/blob/trunk/CONTRIBUTING.md) apply (licence, pull request checklist, conventional commit titles, tests, release notes, review), with the additions below. Maintainer: Moritz Naczenski (GitHub `mnaczenski`), who reviews and decides on changes.

Start with the [README](README.md) (features, how it works, *Extending*), then [docs/compatibility.md](docs/compatibility.md) (what is public API) and [docs/data-and-privacy.md](docs/data-and-privacy.md) (what the plugin stores).

## Setting up a development shop

You need a Shopware 6.7 shop you can throw away. The simplest is a [dockware](https://dockware.io) container, for example `dockware/shopware:6.7.16.0` (PHP 8.2 or newer and Node are included); any Shopware 6.7.14 or newer development installation works the same way. Never develop or run the tests against a live shop: the integration tests place and delete orders and change the plugin's settings, and the seed script adds test data to the shop.

1. Clone your fork into the shop's `custom/plugins/MnMultiDelivery` (or copy it there) and make it readable by the web server user.
2. In the shop root:

   ```bash
   bin/console plugin:refresh
   bin/console plugin:install --activate MnMultiDelivery
   bin/console theme:compile
   bin/console cache:clear
   ```

   The administration and storefront builds are committed, so nothing needs to be built until you change their sources (see [Builds](#builds)).
3. Turn on *Let customers split their order* in the plugin settings for the storefront sales channel.
4. The tests need Shopware's classes. `tests/bootstrap.php` takes them from `SHOPWARE_DIR`, else from the shop the plugin sits in, else from the plugin's own `vendor/` (`composer install` in the plugin directory, as CI does for the static checks).

Optional: the [example plugin](examples/MnMultiDeliveryExample) shows the public API in use (a splitting rule, a blocker, events, a Twig block). Copy it to `custom/plugins/`, `plugin:refresh`, `plugin:install --activate MnMultiDeliveryExample`, `cache:clear`. CI installs it next to this plugin.

## Running the tests

From the plugin directory unless noted. `<shop root>` is the shop's root directory (`/var/www/html` in dockware).

| What | Command |
|---|---|
| Unit tests | `SHOPWARE_DIR=<shop root> <shop root>/vendor/bin/phpunit --testsuite unit`, or `composer test` after `composer install` |
| PHPStan (level 8; `src`, `tests` and the example plugin) | `composer phpstan`, or any PHPStan 2 with `SHOPWARE_DIR=<shop root> phpstan analyse --memory-limit=2G` |
| Integration tests | plugin active; `php tests/ci/seed.php <shop root> > <env file>`; `set -a; . <env file>; set +a`; `<shop root>/vendor/bin/phpunit --testsuite integration` (add `--filter <Test>` for one class) |
| Administration override check | `php tests/ci/check-admin-overrides.php <shop root>/vendor/shopware/administration/Resources/app/administration/src` |
| Builds match their sources | `php tests/ci/check-builds.php` |

Notes:
- **The seed** (`tests/ci/seed.php`) is idempotent: in the first storefront sales channel it ensures a second country, a tax with a different rate for that country, two test products, an offline payment method, a shipping method for both countries and a test customer with addresses in both countries (it changes the sales channel's country, payment and shipping assignments), and prints the variables `MN_MULTI_DELIVERY_SALES_CHANNEL_ID`, `MN_MULTI_DELIVERY_CUSTOMER_ID`, `MN_MULTI_DELIVERY_PRODUCT_ID`, `MN_MULTI_DELIVERY_ABROAD_ADDRESS_ID` and `MN_MULTI_DELIVERY_PAYMENT_METHOD_ID`. It stops with a message when it can't create a fixture.
- **Without the exported seed variables the integration tests skip.** Check the summary for skips; CI fails on them (`tests/ci/check-skips.php`).
- **`WarehouseStrategyParityTest` skips without SwagCommercial.** It compares the warehouse rule with Commercial's Multi-Warehouse allocation. A change to the warehouse rule or the quote and subscription detection needs it run in a shop with SwagCommercial; say in the pull request whether you could.

CI runs PHPStan and the unit tests, the build check, and the integration tests (with the example plugin installed and the administration override check) on Shopware 6.7.14.0 and the newest released 6.7, resolved on every run; trunk as an early warning. A pull request is merged only when CI is green.

## Rules for the test shop

- **One integration run at a time per database.** The tests change the plugin's settings for the test sales channel and place orders for the seed customer; two runs at once break each other.
- **Tests own their data:** each test creates what it needs, depends only on what the seed creates (never on the shop's own catalogue, domains or languages), sets every setting it relies on, and removes what it wrote in `tearDown()` (`IntegrationTestCase` cleans up orders, carts, contexts and settings it knows about). No raw SQL rows "for a quick check".
- **After service or template changes, delete the compiled container and Twig cache:** `cache:clear` rebuilds neither the test kernel's container nor its compiled Twig. After adding, removing or rewiring services delete `<shop root>/var/cache/*/Shopware_Core_Kernel*Container.php*`; after template changes delete `<shop root>/var/cache/*/twig`. Otherwise tests silently run old code or render old templates.
- **Build the administration only with `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1`.** A full administration build needs a lot of memory and, when it fails halfway, leaves the shop's administration broken.

## Builds

The administration build (`src/Resources/public/administration`) and the storefront build (`src/Resources/app/storefront/dist`) are committed, so a Composer install works without Node. After changing a file in `src/Resources/app/administration/src` or `src/Resources/app/storefront/src`:

1. In the shop root, with the plugin active: `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 bin/build-administration.sh` and `bin/build-storefront.sh` (these are Shopware's scripts, not the plugin's).
2. Commit your source changes (the next step refuses untracked files in the source directories), then record the source hash: `php tests/ci/check-builds.php --write`.
3. Commit the builds and `src/Resources/app/build-sources.sha256` together with the change.

CI fails when the sources changed without a recorded rebuild, or when a build output is missing.

## Conventions

- `declare(strict_types=1);` in every PHP file; constructor injection with `private readonly`; services in `src/Resources/config/services.php` (PHP config, not XML).
- **Public API vs internal:** public classes carry the docblock `Public API: stable within a major version`, everything else `@internal`. Everything listed in [docs/compatibility.md](docs/compatibility.md) (classes, events, service tags, custom fields, Store API fields and refusal outcomes, Twig block names, snippet keys, setting keys) only changes incompatibly in a major version. A change to the public API updates `docs/compatibility.md` and the README section *Extending*; a new extension point also goes into the example plugin and its test (`tests/Unit/Example/ExamplePluginTest.php` fails when the example uses a class that isn't public or isn't listed).
- **No tables of its own:** state lives in the cart extension `mnDeliveryPlan`, the settings `MnMultiDelivery.config.*` and the order custom fields `mn_multi_delivery` and `mn_multi_delivery_orders`.
- **Data:** a new setting, custom field, cart extension, cookie or other stored item goes into [docs/data-and-privacy.md](docs/data-and-privacy.md) with purpose, retention and consent (`tests/Unit/Docs/DataPageTest.php` fails for settings, custom fields and cart extensions otherwise).
- **Store API:** routes and fields are described in the OpenAPI schema (`src/Resources/Schema/StoreApi`); a changed route changes its schema and `docs/compatibility.md`.
- **Errors:** error codes `MN_MULTI_DELIVERY__*` in `MultiDeliveryException`, shown in the storefront as the snippets `error.MN_MULTI_DELIVERY__*`.
- **SwagCommercial is optional** and not a Composer dependency: code that touches it (warehouse rule, quote and subscription detection) must work without it.
- **Changelog:** every change that matters to users gets a line in `CHANGELOG.md` under the next version, with new public API named explicitly and upgrade notes where an update needs more than `plugin:update` and `cache:clear` (for example a rebuilt storefront: `theme:compile`).
- **Texts in English and German:** storefront and mail snippets `mnMultiDelivery.*`, administration snippets `mn-multi-delivery.*`; keep both in sync.
- **Templates** add to core blocks with `{{ parent() }}`, never replace them.
- **Theme-neutral:** the plugin works with any theme. Fixes for one particular theme belong in that theme, not here; README, docs and tests describe a generic shop.
- **Tests** mirror `src/` under `tests/Unit/<Area>`, with shared fixtures in `tests/Fixtures.php`; integration tests extend `tests/Integration/IntegrationTestCase.php`. One test per requirement and real risk, on the most suitable layer; no tests of Shopware core behaviour the plugin only passes through. Every test must be able to fail: break the input once and see it fail before you rely on it.

## Engineering rules

- Use Shopware's extension points only; never patch the core.
- Build for extension: configuration first, so the next project can build on the plugin without a fork.
- Stay upgrade-safe: follow the Shopware release cycle and the supported range in [docs/compatibility.md](docs/compatibility.md).
- Add tests that fail without your change.
- Write documentation for humans and for AI coding agents: exact class names, file paths and commands.

## Submitting a change

- **Bug fix:** reproduce it and open an issue; fix it with a test that fails without the fix; open a pull request titled `fix: <what>` that references the issue.
- **Large change** (a new extension point, a changed data model or public API, a new splitting rule or integration): open an **RFC first**, as an issue titled `RFC: <topic>`, before writing the code. Describe the problem, your proposed solution and the alternatives, and give the maintainer a clear decision to make; state a deadline for comments. When it has passed, the maintainer decides and writes the decision and its reasons into the issue. Accepted RFCs are then implemented in pull requests that link the issue. This keeps big discussions out of pull request comments.
- **Everything else:** open a pull request directly; for anything beyond a small fix, an issue first helps to agree on the approach.

Steps:
1. Fork the repository and create a branch.
2. Make the change with tests, update the docs and the changelog as above.
3. Run the unit tests, PHPStan, the build check and the integration tests your change touches.
4. Open a pull request with a [conventional commit](https://www.conventionalcommits.org) title (`feat:`, `fix:`, `docs:`, `test:`, `refactor:`, `chore:`; `!` after the type for a breaking change) that says what changed and why, and how you tested it. CI must be green.
5. **Release notes:** a change that matters to users or extension developers gets its `CHANGELOG.md` line under the next version (see *Changelog* above); breaking changes and deprecations also get an upgrade note there. New public API needs its documentation in `docs/compatibility.md` and the README section *Extending*, and an example in the example plugin.
6. **Licence:** state in the pull request that you contribute your code under the project's [MIT license](LICENSE). By contributing you agree that your contribution is licensed under it.

Write access to the repository is granted after your first merged pull request.
