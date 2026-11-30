# T5 evidence: Store API integration tests

Date: 2026-11-30. Shops: tier-app (dockware Shopware 6.7.16.0, shop lock taken after T6 released it, released at the end) and a throwaway `dockware/shopware:6.7.16.0` container (no published ports, removed afterwards). PHP 8.2.35 in both. Plugin working tree synced into `custom/plugins/MnMultiDelivery` (`tar --no-xattrs --no-mac-metadata`), seed run first (`php tests/ci/seed.php "$PWD"`, the five variables printed and exported).

New file: `tests/Integration/StoreApi/DeliveryPlanRouteTest.php`, 8 tests, every request through `storeApi()` with a context token of the seed customer (`loggedInToken()`), the seed product `MN_MULTI_DELIVERY_PRODUCT_ID`, the seed's `MD-CI-FEW` (stock 2, looked up by its product number, so the availability rule splits it into `now` / `later`) and the seed customer's addresses. No schema helper file: the small JSON-schema check (`$ref`, `type` incl. lists, `enum`, `pattern`, `required`, `properties`, `additionalProperties`, `items`) is a private method of the test. Since round 2 it runs on **every** `GET` of every test (inside `state()`), on the response decoded with JSON objects as `stdClass`, so an empty object and an empty list differ (see *Empty maps*).

## Settings
`setUp()` persists with `setSetting()` (restored in tearDown): `enabled` true, `blockedPaymentHandlers` empty, `strategies` manual / availability / deliveryTime (warehouse left out on purpose: the refused strategy), `defaultStrategy` manual, `autoSplit` false, `countryMode` sameCountry, `extraDeliveryCosts` each. Two tests set `defaultStrategy` availability. Nothing is read from the shop's own settings, catalogue, domains or languages.

## Tests: documented response and refused input (outcomes from api-review.md part D and the schema descriptions)

| Test | Valid call and documented response | Refused input → outcome asserted |
|---|---|---|
| `testStateHasEveryDocumentedPropertyAndNeedsACustomer` | `GET`: 200, whole response checked recursively against `MnMultiDelivery.json` (every `required` property present with its type, nested `separateOrders`, `plan` via `$ref`, patterns, enum `apiAlias`); `blockReason` null; the built-in rules among `strategies` are exactly manual, availability, deliveryTime (rules of other plugins, e.g. the example's `bulky`, are always offered, ADR-0010) and `warehouse` is absent; `addressIds` = the two home addresses (not the abroad one: address policy) | no context token → 403, `errors[0].code` `FRAMEWORK__ROUTING_CUSTOMER_NOT_LOGGED_IN`; unknown action `POST …/split-everything` → 404 |
| `testToggleTurnsTheSplitOnAndAMissingValueCountsAsOff` | `toggle` `enabled: true` (availability): cart deliveries `now` = stock, `later` = 1, each with `extensions.mnDeliveryGroup.groupId`; `plan.enabled` true | body without `enabled` → plan off, one delivery |
| `testStrategyChoosesAnOfferedRuleOnly` | `strategy` availability → split `now`/`later`, state `strategy` availability | `warehouse` (not in `strategies`) and an unknown name → strategy and split unchanged |
| `testGroupStoresAddressOfAShownDeliveryOnly` | `group` `delivery-2` with the second home address → delivery's `location.address.id`, `plan.groups.delivery-2` = `{addressId, shippingMethodId: null}`, no cart errors | `delivery-9` (not shown) → plan unchanged; upper-case id → stored as null; abroad address → stored, cart error `mn-multi-delivery-address-blocked` |
| `testAddGroupAddsUpToFiveDeliveries` | `add-group` → `manualGroups` `delivery-2, delivery-3`, `moveTargets` incl. them, split cart keeps group ids | sixth `add-group` → still five, distribution unchanged |
| `testRemoveGroupRemovesAnAddedDeliveryOnly` | `remove-group` `delivery-2` → its item back to `main`, its settings gone, `main`'s settings kept, `delivery-3` stays | manual rule: `main` (with its own address), `delivery-9` → whole plan and distribution unchanged; availability rule with a real split (`MD-CI-FEW` now/later) and an address stored for `now`: `remove-group now` → plan (incl. `groups.now`) and split unchanged (P1) |
| `testMoveMovesCappedQuantitiesToAShownTarget` | `move` 1 `main`→`delivery-2` → distribution 3/1, `plan.assignments` | target not in `moveTargets`, a `fromGroupId` not holding the item, same group, unknown line item → plan and distribution unchanged; quantity 50 from a delivery holding 1 → capped; missing quantity → whole quantity |
| `testResetDropsTheAdjustmentsOfTheActiveRuleOnly` | availability, one item moved `now`→`later` (`adjusted` true), `reset` → split back to stock / 1, `adjusted` false, no availability adjustments | `reset` while deliveryTime is active → availability's adjustments untouched |

Not covered (documented but not asserted): `group` 31st configured delivery, the shipping-method warning, `move` with a rule allowing neither moves nor adjustments, `reset` with the manual rule. One refused input per action was the requirement; each test has two or more.

## Runs
| Run | Command | Result |
|---|---|---|
| tier-app, APP_ENV dev | `../../../vendor/bin/phpunit --testsuite integration --display-skipped` | OK, 18 tests, 502 assertions, no skips |
| tier-app, APP_ENV test | same with `APP_ENV=test` (same database: `.env.test` sets no other `DATABASE_URL`) | OK, 18 tests, 502 assertions, no skips |
| throwaway 6.7.16.0 shop (fresh install, plugin installed, seed) | dev and test | OK, 18 tests each, no skips |
| PHPStan level 8 (2.3.7, temp dir in tier-app, plugin's `phpstan.neon.dist`, own `tmpDir`) | `phpstan analyse` | no errors |

18 integration tests = 7 existing + 8 (T5) + 3 (T6, uncommitted, in the tree): above T4's floor of 15.

Cleanup, tier-app rows before and after both full runs (identical): `cart` 833, `sales_channel_api_context` 12 (of the seed customer: 0), `order` 12, `MnMultiDelivery.config.*` rows of the test sales channel 0, MD5 over all `MnMultiDelivery.*` config rows unchanged, stock `MD-CI-FEW` 2, `MD-CI-PLENTY` 50.

## Break runs (tier-app copy only, restored from the host tree; SHA-256 of every touched file compared with the host afterwards: same)
Each `match` arm of `DeliveryPlanRoute::change()` replaced by `$this->cartService->getCart(...)` (no-op), one at a time, `--filter DeliveryPlanRouteTest`:

| Arm made a no-op | Failing tests |
|---|---|
| toggle | 7 (every action test needs splitting on) |
| strategy | strategy, reset |
| group | group, remove-group |
| add-group | group, add-group, remove-group, move |
| remove-group | remove-group |
| move | group, add-group, remove-group, move, reset |
| reset | reset |

Schema: `"addressIds"` in `MnMultiDelivery.json`'s `required` renamed to `addressIdList` → the GET test fails (required property missing). P1: both guards (`DeliveryPlan::removeManualGroup()`, `DeliveryPlanService::removeGroup()`) removed → the remove-group test fails.

The first group break run also gave a PHP warning in the remove-group test (it read `main`'s settings that the broken `group` never stored); the test now asserts that precondition, and the rerun fails cleanly (2 failures, no warning).

## Round 2 (review changes)
1. **Strategies assertion** (blocker): asserted only the built-in rules among `strategies` plus `warehouse` absent, because CI installs the example plugin, whose `bulky` rule is always offered.
2. **Strict schema check**: objects decoded as `stdClass`; pattern delimiter `~`.
3. **Schema check in `state()`**: every test checks every state it reads.
4. **`remove-group now` under the availability rule** with a real split and settings stored for `now` (see the table).

### Empty maps
With strict decoding, empty maps (schema `type: object`) arrive as `[]` because PHP encodes an empty array as a JSON list. A discovery run (container copy only: every `[]` accepted for an object and its path logged, all 18 tests) found exactly these, all in `plan`:

| Path | Seen (calls) |
|---|---|
| `plan.groups` | 21 |
| `plan.adjustments` | 29 |
| `plan.assignments` | 10 |
| `plan.assignments.<line item id>` (all quantities moved back: zeros are filtered) | 1 |

The test keeps the strict check and lists these four in `EMPTY_MAPS_AS_LISTS`: only there `[]` is accepted, only when empty; everywhere else an object must be a JSON object. Not seen in the runs, but the same encoding applies when empty: `groupNumbers` (a cart always has a delivery, so never empty in the tests), `plan.adjustments.<rule>.<item>`, `separateOrders.orders[].lineItems`. Handoff to T9: document that empty maps of the planner state serialise as `[]`.

### Runs, throwaway `dockware/shopware:6.7.16.0` with the example plugin (as CI)
`docker run -d` (no `-p`); plugin copied in, `plugin:refresh`, `plugin:install --activate MnMultiDelivery`; then exactly CI's step: `cp -r custom/plugins/MnMultiDelivery/examples/MnMultiDeliveryExample custom/plugins/`, `plugin:refresh`, `plugin:install --activate MnMultiDeliveryExample` (`plugin:list`: both installed and active), `cache:clear`; seed.

| Run | Result |
|---|---|
| round-1 test file, strict decoding added (before the empty-map list) | 8 failures (`state.plan.groups` / `state.plan.adjustments`: expected object, got array): this led to the list above |
| final, APP_ENV dev | OK, 18 tests, 2816 assertions, no skips |
| final, APP_ENV test | OK, 18 tests, 2816 assertions, no skips |
| PHPStan level 8 (2.3.7, plugin's `phpstan.neon.dist`, own `tmpDir`) | no errors |
| rows afterwards | `cart` 0, `sales_channel_api_context` 0, `order` 0, `MnMultiDelivery.config.*` rows for a sales channel 0; stock `MD-CI-FEW` 2, `MD-CI-PLENTY` 50 |

Container removed afterwards. tier-app wasn't used in round 2 (no example plugin there; shop lock not taken).

### Break runs (container copy; SHA-256 of every touched file compared with the host afterwards: same)
| Break | Failing tests |
|---|---|
| `StrategyRegistry::availableNames()` skips `deliveryTime` | GET test (built-in rules), reset test |
| `required` `addressIds` renamed to `addressIdList` in the schema | every test (the check runs in `state()`) |
| `plan.groups` taken off `EMPTY_MAPS_AS_LISTS` (strictness is live) | 4 tests: `state.plan.groups: expected object, got array` |
| both P1 guards reduced to `if ($groupId === 'main')` (so only `main` is refused) | remove-group test, at the `now` refusal under the availability rule |

## 6.7.14.0
Only a 6.7.16.0 container was allowed, so the 6.7.14.0 side was checked in Shopware's sources (tags `v6.7.14.0` and `v6.7.16.0`): `SalesChannelRequestContextResolver`, `ProductLineItemFactory`, `DeliveryPosition`, `Delivery`, `ShippingLocation`, `Error`, `ErrorCollection`, `CartResponse`, `Cart` identical; `RoutingException` (same `CUSTOMER_NOT_LOGGED_IN_CODE`; 6.7.16 adds two factories), `CartItemAddRoute` (6.7.16 wraps `add()` in an extension point) and `LineItemFactoryRegistry` (update path only) differ in parts the test doesn't use. CI's 6.7.14.0 leg (T4) runs the test.

## Findings
- The schema's `GET` description (and api-review.md part D) name the 403 code `CHECKOUT__CUSTOMER_NOT_LOGGED_IN`; Shopware answers `FRAMEWORK__ROUTING_CUSTOMER_NOT_LOGGED_IN` (`RoutingException`) on 6.7.14.0 and 6.7.16.0 (T2 saw the same). The test asserts the real code; the description needs correcting (not a T5 file).
- An unsplit cart's single delivery carries no `extensions.mnDeliveryGroup` (the processor only adds it when there are two or more deliveries); the test checks the group id on every delivery of a split cart, and the response schema says "Each delivery carries extensions.mnDeliveryGroup.groupId" without that condition.
