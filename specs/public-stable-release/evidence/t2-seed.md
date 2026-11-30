# T2 evidence: idempotent seed and integration-test helpers

Date: 2026-11-30. Shops: tier-app (dockware Shopware 6.7.16.0, APP_ENV dev, shop lock held 13:18–13:26 CET) and a throwaway `dockware/shopware:6.7.16.0` container (no published ports, removed afterwards). PHP 8.2.35 in both.

## Seed (`tests/ci/seed.php`)

### tier-app, two runs
Plugin synced to `custom/plugins/MnMultiDelivery`, `plugin:refresh`, `plugin:update MnMultiDelivery` (1.3.0 → 2.0.0), `cache:clear`. Then `php custom/plugins/MnMultiDelivery/tests/ci/seed.php "$PWD"` twice: exit 0 both times, outputs identical (`diff` empty):

```
MN_MULTI_DELIVERY_SALES_CHANNEL_ID=01a1a1791a087006bde663e50af6b0bb
MN_MULTI_DELIVERY_CUSTOMER_ID=01a1e89e55337268808263ec198f9a1a
MN_MULTI_DELIVERY_PRODUCT_ID=01a1e89e54cf732fa3974d3c80cd5d97
MN_MULTI_DELIVERY_ABROAD_ADDRESS_ID=01a22c67160b709ea9db38f90f4aa660
MN_MULTI_DELIVERY_PAYMENT_METHOD_ID=01a1a1777bfa71488b6b69283f8d3b6f
```

Row counts (the shop had the products and the customer from an earlier run of the old seed; the new seed reused them):

| Rows | before | after run 1 | after run 2 |
|---|---|---|---|
| product `MD-CI-*` | 2 | 2 | 2 |
| product_visibility of `MD-CI-*` | 2 | 2 | 2 |
| customer `MD-CI-1` | 1 | 1 | 1 |
| customer_address of `MD-CI-1` | 2 | 3 | 3 |
| tax `MD CI standard` | 0 | 1 | 1 |
| tax_rule of `MD CI standard` | 0 | 1 | 1 |
| sales_channel_country (first storefront) | 250 | 250 | 250 |
| sales_channel_payment_method (first storefront) | 4 | 4 | 4 |
| sales_channel_shipping_method (first storefront) | 2 | 2 | 2 |
| cart | 833 | 833 | 833 |
| sales_channel_api_context | 12 | 12 | 12 |
| order | 12 | 12 | 12 |

Fixture values after the runs: tax `MD CI standard` 19 % (home), tax rule AT 20 %; both `MD-CI-*` products use it, stock 50 / 2; payment method `payment_invoicepayment`; shipping method `shipping_standard` (the channel default, rule "Cart >= 0", matches home and AT).

The first version of the seed left one `sales_channel_api_context` row per run (loading a cart for the rule check persists a context); fixed (the seed deletes it), the stray row removed, then the two runs above were repeated.

### Fresh throwaway shop (stands in for the CI shop)
`docker run -d --name md-t2-throwaway dockware/shopware:6.7.16.0` (no `-p`), plugin copied in, `plugin:refresh`, `plugin:install --activate MnMultiDelivery`, `cache:clear`. Seed twice: exit 0, identical output, all five variables printed (customer, product and address ids new, sales channel and payment method ids as in dockware's defaults). Same row counts after run 1 and run 2 (products 2, customer 1, addresses 3, tax 1, tax rule 1; cart, context and order tables 0). Abroad country AT, tax 19 % / 20 %, payment `payment_invoicepayment`.

Break runs (throwaway shop only; data restored, then the seed printed the same output again):

| Change | Exit | stdout | stderr |
|---|---|---|---|
| invoice and prepayment inactive | 1 | empty | `Seed failed: No active invoice or prepayment method.` |
| all shipping methods inactive | 1 | empty | `Seed failed: No active shipping method whose availability rule matches both the home country and AT.` |
| AT, NL, FR, BE inactive | 1 | empty | `Seed failed: No active, shippable country of AT, NL, FR, BE other than the sales channel's country.` |

Container removed (`docker rm -f md-t2-throwaway`).

## Helpers (`tests/Integration/IntegrationTestCase.php`)

Added: `env()`, `kernel()`, `storeApi()`, `json()`, `loggedInToken()`, `setSetting()`, `trackOrders()`, `cleanUpOrdersOf()`, `deleteOrders()`; tearDown runs every cleanup step (orders, carts, contexts, settings, memoized config) and rethrows the first failure. Carts that `calculate()` persists (Shopware's rule loader saves a cart when the calculation changed it) are deleted too: before, each run of the 8 existing tests left 10 rows in `cart`.

### Throwaway check (not committed)
A scratch test class (`ZzT2ScratchCheckTest`, copied into the shop's plugin copy, run, deleted) in tier-app with APP_ENV dev and test, and in the throwaway shop with dev and test. Same results in all four runs:

| Check | Result |
|---|---|
| `GET /store-api/checkout/multi-delivery` via `storeApi()` without context token | 403, error code `FRAMEWORK__ROUTING_CUSTOMER_NOT_LOGGED_IN` |
| same with `loggedInToken(MN_MULTI_DELIVERY_CUSTOMER_ID)` | 200 |
| `configure()` override read in-process before any request, after request 1, after request 2 | kept every time |
| `configure(['countryMode' => 'allSeparate'])`, then GET (requests 3 and 4) | `separateOrders.mode` = `allSeparate` |
| `setSetting('countryMode', 'separateOrders')` | row written (`{"_value": "separateOrders"}`); GET returns `separateOrders`; the `configure()` override of `enabled` is gone afterwards (memoized store cleared) |
| real order placed through the Store API (line item + `checkout/order`, seed product) after `cleanUpOrdersOf()` | 200; customer's orders 0 → 1 |
| after tearDown (checked by a dependent test) | customer's orders 0, the token's context and cart rows 0, `countryMode` row gone again (no row before) |

Memoization finding: the architecture's inferred reason (a second kernel request resets services and drops `configure()`) does **not** hold. Shopware's `Kernel::handle()` overrides Symfony's and never sets `resetServices`, so `services_resetter` doesn't run between `kernel->handle()` calls (same code in 6.7.14.0 and 6.7.16.0, compared in the sources). `configure()` therefore works for Store API tests; it is lost only when the memoized store is cleared (any system-config write for the channel, e.g. `setSetting()`, or an explicit services reset). Both behaviours are in the class docblock. Note for T5/T6: tier-app has `MnMultiDelivery.config.enabled = false` globally, so a test using `setSetting()` must also set `enabled`.

Order cleanup: no `state_machine_history` rows left for the deleted order, its deliveries and transactions; no orphaned `order_transaction`; `MD-CI-PLENTY` stock back at 50 (Shopware gives stock back when line items are deleted).

## Existing checks in tier-app (after the changes)

| Check | Command (in the plugin copy) | Result |
|---|---|---|
| Unit tests | `SHOPWARE_DIR=/var/www/html ../../../vendor/bin/phpunit --testsuite unit` | 121 tests, 8 skipped (Commercial parity) |
| PHPStan level 8 | `phpstan/phpstan ^2.1` installed in a temp dir in tier-app, `phpstan analyse` with the plugin's `phpstan.neon.dist` (own `tmpDir`) | no errors |
| Integration, APP_ENV dev | seed variables exported; `../../../vendor/bin/phpunit --testsuite integration --display-skipped` | OK, 8 tests, no skips |
| Integration, APP_ENV test | same with `APP_ENV=test` | OK, 8 tests, no skips |
| Leftovers | row counts of cart, sales_channel_api_context, order before and after the runs | equal (833 / 12 / 12) |

Temp files in tier-app removed; shop lock released.
