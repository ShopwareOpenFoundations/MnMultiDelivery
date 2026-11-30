# T6b evidence: separate orders keep the customer logged in

Date: 2026-11-30. Shop: tier-app (dockware Shopware 6.7.16.0, PHP 8.2.35; shop lock held for every run, released afterwards). 6.7.14.0 compared in its sources (tag `v6.7.14.0` of `shopware/shopware`, `src/Core/...`, downloaded to the scratch area and diffed against tier-app's vendor copy); no `dockware/shopware:6.7.14.0` image exists (see T6), so the 6.7.14.0 run is CI's.

## Cause (6.7.14.0 and 6.7.16.0)

| Shopware code | 6.7.14.0 vs 6.7.16.0 |
|---|---|
| `CartOrderEventSubscriber::handleContextAddress()` on `CheckoutOrderPlacedEvent` and `CartDeletedEvent`: `ContextSwitchRoute::switchContext([shippingAddressId => null, billingAddressId => null], $orderContext)` | identical |
| `ContextSwitchRoute`: `contextPersister->save($context->getToken(), $parameters, $salesChannelId, $customer && $context->getPermissions() === [] ? $customer->getId() : null)` | identical (6.7.16 only wraps it in an extension point) |
| `SalesChannelContextPersister::save()`: `load($token, $salesChannelId, $customerId)` (by token **or** customer), `array_replace_recursive`, `INSERT … ON DUPLICATE KEY UPDATE token = :token` (unique key sales channel + customer) | identical; `load()` in 6.7.16 additionally fills `customerId` from the row's column when the payload lacks it |
| `SalesChannelContextService::get()`: `contextPersister->load($token, $salesChannelId)` (by token only) | identical |

A separate order's context has the customer and a random token, so saving it moves the customer's single row to that token (payload kept, addresses set to null). The main order, placed last with the customer's token, moves it back. Without a main order (every delivery abroad) or when placing fails, the customer's token loads nothing: logged out. Guests are customers with an id, same path.

## Fix (`src/SeparateOrder/`)

- `SeparateOrderContextFactory::stored()` reads the customer's stored context before anything is placed (only for a context with a customer and without permissions, the case in which `ContextSwitchRoute` stores under the customer); `restore()` saves it under the customer's token again. Shopware's persister finds the row by the customer wherever it is and the upsert moves it. Failure path: the snapshot is saved, so the context is restored exactly as before (a chosen address included). Orders placed (everything abroad): only `shippingAddressId`/`billingAddressId` = null are saved, exactly what Shopware's own order (and the main order in a mixed checkout) does; the persister merges them into the current row and moves it, so changes listeners made while placing stay. Nothing stored before: nothing done.
- `SeparateOrderCalculator::storedContext()` / `restoreContext()` pass through to the factory, next to its cart-token hygiene (`discard()`); the route reaches the factory this way without new constructor arguments, so `services.php` is unchanged.
- `SeparateOrderCartOrderRoute`: reads the stored context after all checks, before placing; restores it in the catch block (after cancelling, before rethrowing) and after the try when there is no main order. A failing restore is logged, never thrown (orders stand, original exception rethrown). Mixed checkouts: unchanged (the main order moves the row back).
- Two robustness fixes in the same block (review follow-up): the main order is added to the placed orders before the main cart is discarded, and a failing discard is logged, not thrown, so it can neither cancel the separate orders while the main order stays active nor hide the main order's own error; in the all-abroad case the customer's cart is deleted after the try, a failure logged, so placed orders are never cancelled because of it.

Why not avoid the save: the save is Shopware's subscriber reacting to the order's own event with the order's context. Stopping it would need a context without the customer (wrong order data), a non-empty permission set on the part context (permissions also switch price/cart behaviour) or removing a core subscriber; none of these is clean. Restoring after the fact uses only the persister's public `load()`/`save()`.

Public API: none changed (all classes `@internal`; no constructor change).

## Tests

`tests/Integration/SeparateOrder/SeparateOrderPlacementTest.php`:

| Test | New assertions |
|---|---|
| `testDeliveriesToTwoCountriesBecomeOneOrderPerCountryWithItsTaxes` (mixed) | `GET /store-api/context` with the customer's token: same customer, guest flag, payment and shipping method as before placing; stored payload = before minus the address ids |
| `testEverythingAbroadKeepsTheCustomerLoggedIn` (new; data sets customer, guest) | two deliveries both to the abroad address (one delivery isn't split, `SplitDeliveryProcessor` `count() < 2`): 2 orders, both ship abroad, quantities 1 and 2, response is one of them; same selection; stored payload = before minus the address ids |
| `testAFailingMainOrderCancelsThePlacedSeparateOrderAndItsPayment` (now data sets customer, guest) | same selection; stored payload exactly as before (billing address id included) |
| tearDown (all) | T6's delete of the seed customer's context rows replaced by an assertion: after the parent removed the test token's context, no context row of the seed customer is left in the sales channel (rows found are deleted first, then the test fails) |

`checkoutContext()` now also stores the customer's default billing address id in the context (`PATCH /store-api/context`), so restore-as-before and reset-after-order are distinguishable. Guest cases set `customer.guest = 1` for the seed customer and restore the previous value in tearDown.

`tests/Unit/SeparateOrder/SeparateOrderCartOrderRouteTest.php` (logger mocked: `error` exactly once in each):

| Test | Asserts |
|---|---|
| `testAFailingContextRestoreNeverFailsTheCheckout` | all abroad, restore throws: the placed order is the response, nothing cancelled, linked, event dispatched |
| `testAFailingContextRestoreDoesNotHideTheFailureOfPlacing` | main order fails and restore throws: `RuntimeException('placing failed')` reaches the caller, the separate order is cancelled |
| `testAFailingDiscardOfTheMainCartNeverFailsTheCheckout` | discarding the main cart throws after the main order: main order is the response, nothing cancelled, event dispatched |
| `testAFailingDeleteOfTheCustomerCartNeverFailsTheCheckout` | all abroad, deleting the customer's cart throws: last separate order is the response, nothing cancelled, event dispatched |

## Runs (tier-app, example plugin installed and active as in CI, seed re-run: same five variables)

| Run | Result |
|---|---|
| integration, APP_ENV dev, `--display-skipped --display-incomplete` | OK, 21 tests, 2919 assertions, no skips |
| integration, APP_ENV test, same | OK, 21 tests, 2919 assertions, no skips |
| integration, APP_ENV test, `--order-by=random` (seed 1796043505) | OK, 21 tests |
| unit, APP_ENV dev and test | OK, 131 tests, 8 skipped (Commercial parity, allowed) |
| PHPStan 2.3.6 level 8 (plugin's `phpstan.neon.dist`, own tmpDir), APP_ENV dev and test | no errors |

The 21 integration tests include T5's in-progress `tests/Integration/StoreApi/` from the working tree (copied with it, not changed). The example plugin was uninstalled and removed again afterwards (it wasn't installed before).

## Break runs (mutations in tier-app's copy only; restored by re-syncing from the host, md5 of the route equal to the working tree's)

| Mutation | Result |
|---|---|
| B1: fix removed (both `restoreContext()` calls in the route commented out) | 8 failures: all-abroad customer/guest and failure customer/guest each fail at "the customer's token still resolves to the customer, same selection" (actual: customer null, guest null, the channel's default payment method) **and** at tearDown's "no stored context of the customer is left under another token" (1 vs 0); mixed test passes (the main order moves the row back; the fix isn't involved there) |
| B2: fix removed and the failure test's selection assertion disabled | failure test customer/guest fail at "the stored context is as before" (null vs the payload) and at the tearDown assertion |
| B3: failure path restores with addresses reset (`false` → `true`) | failure test customer/guest fail at the stored payload: `billingAddressId` missing |
| B4: all-abroad path restores the old addresses (`true` → `false`) | all-abroad customer/guest fail at "addresses reset as after any order": `billingAddressId` present |
| B5 (unit): the route's restore call outside its try/catch | `testAFailingContextRestoreNeverFailsTheCheckout` errors with `RuntimeException: database gone` |
| B6 (unit): main-cart discard outside its try/catch | only `testAFailingDiscardOfTheMainCartNeverFailsTheCheckout` errors (`database gone`) |
| B7 (unit): customer-cart delete outside its try/catch | only `testAFailingDeleteOfTheCustomerCartNeverFailsTheCheckout` errors (`database gone`) |

After the review follow-up (ordered path saves only the address resets) the integration runs, B3 and B4 were repeated with the same results as above; B6 and B7 were added then.

The mixed test's new assertions can't fail with the fix removed (Shopware's main order restores the row itself); they guard that the fix leaves the mixed case as Shopware has it.

## Data before and after (tier-app)

| Rows | before | after every run, break runs included |
|---|---|---|
| orders of the seed customer | 0 | 0 |
| `order` | 12 | 12 |
| `cart` | 833 | 833 |
| `sales_channel_api_context` | 12 | 12 |
| context rows of the seed customer | 0 | 0 |
| seed customer `guest` | 0 | 0 |
| channel-specific `MnMultiDelivery.config.*` rows | 0 | 0 |

## Not changed / open

- A customer context **with permissions** (Shopware stores it without the customer) and a context with a customer but **no stored row** aren't restored: Shopware leaves a row per separate order under its random token (without the customer, or with it when none existed). Not a logout; rows expire with Shopware's context lifetime. Not covered by tests.
- `docs/system/modules/separate-orders.md` still says the separate-order context is "not persisted" (T9 corrects it).
- Handoff to T9: `docs/compatibility.md` "Known dependencies on Shopware internals" needs the row: Separate orders | the context persister keeps one row per customer and sales channel, and `save()` with a customer id moves it; `CartOrderEventSubscriber` saves each placed order's context | if Shopware stops moving the row, the restore is a no-op; covered by `SeparateOrderPlacementTest`.
