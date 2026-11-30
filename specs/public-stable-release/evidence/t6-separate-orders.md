# T6 evidence: separate orders placed for real

Date: 2026-11-30. Shops: tier-app (dockware Shopware 6.7.16.0, PHP 8.2.35; shop lock held 13:30–13:35 CET) and a throwaway `dockware/shopware:6.7.16.0` container (no published ports, removed afterwards). A `dockware/shopware:6.7.14.0` image doesn't exist on Docker Hub, so 6.7.14.0 is left to CI; the Shopware code the tests rely on was compared in the 6.7.14.0 sources instead (see "Shopware behaviour").

## The tests (`tests/Integration/SeparateOrder/SeparateOrderPlacementTest.php`)

Both tests: settings persisted with `setSetting()` (`enabled` true, `countryMode` `separateOrders`, `separateOrderPaymentHandlers` = the handler of `MN_MULTI_DELIVERY_PAYMENT_METHOD_ID`, `blockedPaymentHandlers` empty, `strategies` all, `defaultStrategy` manual, `autoSplit` off, `extraDeliveryCosts` each); `cleanUpOrdersOf()` before anything is placed; `loggedInToken()` for the seed customer, payment method set through `PATCH /store-api/context`; the customer's cart (CartService, the customer's token) with 3 × the seed product, 1 of them planned for a manual group with the seed's abroad address; placed through the container's `CartOrderRoute` (the decorated chain, the plugin's decorator asserted in it).

| Test | Asserts |
|---|---|
| `testDeliveriesToTwoCountriesBecomeOneOrderPerCountryWithItsTaxes` | exactly 2 new orders of the customer; one ships only to the home country (2 items), one only to the abroad country (1 item); product line items: tax rules and calculated taxes = the seed tax's home rate (main) and its abroad rule's rate (separate), read from the database, asserted different; the order price's calculated taxes contain that rate; both orders carry `customFields.mn_multi_delivery_orders` listing both ids, same group; `SeparateOrdersPlacedEvent` once, orders `[separate, main]`; the route's response is the main order |
| `testAFailingMainOrderCancelsThePlacedSeparateOrderAndItsPayment` | a `CartConvertedEvent` listener throws for the customer's context token (only the main order is placed with it); the route rethrows that exception; exactly 1 new order (the abroad one), state `cancelled`, every transaction `cancelled`; no main order |

## Runs

| Where | Command | Result |
|---|---|---|
| tier-app, APP_ENV dev | `--testsuite integration --display-skipped` | OK, 10 tests, 67 assertions, no skips |
| tier-app, APP_ENV test | same | OK, 10 tests, 67 assertions, no skips |
| tier-app, APP_ENV test and dev, `--order-by=random` | same | OK, 10 tests, no skips |
| tier-app PHPStan level 8 | `phpstan/phpstan ^2.1` in a temp dir, plugin's `phpstan.neon.dist` with own `tmpDir` (src, tests, example) | no errors |
| throwaway 6.7.16.0 (fresh seed: new customer, product, address ids), APP_ENV dev and test | `--filter 'SeparateOrderPlacementTest\|SplitCartTest\|OrderConversionTest'` | OK, 10 tests, 67 assertions, both |

The working tree also held T5's in-progress `tests/Integration/StoreApi/DeliveryPlanRouteTest.php` when it was copied into the throwaway shop; the unfiltered suite there ran 18 tests with one failure in T5's `testMoveMovesCappedQuantitiesToAShownTarget` (T5's work in progress, not T6's); T6's tests passed in that run too. tier-app's runs were before T5's file existed.

## Data before and after (tier-app)

| Rows | before | after every run below |
|---|---|---|
| orders of the seed customer | 0 | 0 |
| `order` | 12 | 12 |
| `cart` | 833 | 833 |
| `sales_channel_api_context` | 12 | 12 |
| `MD-CI-PLENTY` stock / available stock | 50 / 50 | 50 / 50 |
| channel-specific `MnMultiDelivery.config.*` rows | 0 | 0 |

Checked after the tearDown fix below, after break runs 1, 2 and 4 and after the final suite runs. Throwaway shop: all of these 0 before and after.

One leftover was found and fixed during development: the failure test left one `sales_channel_api_context` row of the seed customer under an unknown token (see "Surprise"). The rows the first runs left were deleted by SQL (only the seed customer's), the test's tearDown now deletes them, and the counts above were taken after that.

## Break runs (tier-app; each reverted, the restored file's md5 equal to the working tree's)

| Change | Result |
|---|---|
| `$this->cancel($orders, $context);` in the route's catch block commented out | failure test fails: `separate order cancelled`, expected `cancelled`, actual `open`; the two-country test passes |
| the transaction loop in `cancel()` iterating over `[]` (order cancelled, payment not) | failure test fails: `its payment cancelled`, expected `cancelled`, actual `open` |
| the seed tax's abroad rule deleted (SQL, `cache:clear`) | two-country test fails at the fixture guard `the seed tax has a rule for the abroad country`; restored by re-running the seed (same five variables) |
| the abroad rule kept but made non-matching (type `zip_code`, zip `00000`; `cache:clear`) | two-country test fails at the order assertion `separate order: the abroad tax rule`, expected `[20.0]`, actual `[19.0]`; rule deleted, seed re-run (same variables, rule `entire_country` 20 % again), `cache:clear` |

Data counts after break runs 1, 2 and 4: unchanged (table above), although a test failed in each.

## Mails and flows

tier-app sends mail over SMTP to its mailcatcher: every run sends the order confirmation for each order and, in the failure test, the cancellation mails (order and payment state); nothing threw. Shopware's `FlowExecutor::executeFlows()` catches every `Throwable` of a flow (mail action included) and logs it, in 6.7.14.0 and 6.7.16.0 (compared in the sources), so a mailer that fails in CI can't fail these tests; the architecture's fallback (disabling the order-placed flow in the test) wasn't needed. The tests' class docblock says so.

## Shopware behaviour relied on (same in 6.7.14.0 and 6.7.16.0 sources)

`CartConvertedEvent::getSalesChannelContext()`; `SalesChannelContextFactory::create($token, $salesChannelId, $options)` (public service; `SalesChannelContextService` isn't public in the container); `CartOrderRoute` dispatching `CheckoutOrderPlacedEvent` and deleting the cart of the context's token; `CartOrderEventSubscriber` on `CheckoutOrderPlacedEvent`; the context persister's `INSERT … ON DUPLICATE KEY UPDATE` (one row per customer and sales channel).

## Surprise: a separate order moves the customer's persisted context to its own token

Found with MySQL's general log (switched on for one run, then off and the log file setting restored). For every placed order Shopware's `CartOrderEventSubscriber::handleContextAddress()` calls the context switch route with the order's context, which saves it through the context persister. A separate order's context carries the customer and a random token; the persister keeps one row per customer and sales channel, so the customer's row is updated **to the separate order's token**. The main order, placed last with the customer's token, moves it back. When the main order fails (the compensation case), and in the "everything abroad" case where no main order is placed, the row stays under a token nobody holds, so the customer's own token has no persisted context any more (in a storefront: logged out after that checkout; derived from the code, not observed in a browser). Not covered by T6's acceptance criteria and not changed here; the test's tearDown deletes the seed customer's context rows of the test sales channel. Handed to the orchestrator.

## Handoff to T7 (docs/compatibility.md, "Separate orders" row on the context persister's option keys)

`SeparateOrderPlacementTest` now places real separate orders: the separate order ships to the abroad address and gets the abroad country's tax, for a persisted context holding the customer and the payment method. The test doesn't persist shipping-address keys (`sw-shipping-address`, `shippingAddressId`) in the customer's context, so the "could keep the main address" risk is covered only for a context without them. Suggested wording: "covered by `SeparateOrderPlacementTest` (separate order ships to its own address with its country's tax); persisted shipping-address keys not exercised".
