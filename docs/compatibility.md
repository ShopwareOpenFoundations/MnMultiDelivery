# Compatibility policy

Multi Delivery (Composer package `mnaczenski/multi-delivery`, plugin `MnMultiDelivery`, PHP namespace `Mn\MultiDelivery`) follows [semantic versioning](https://semver.org) for its **public API**.

Multi Delivery is a reference plugin: it shows how a Shopware plugin can be built to be extended, and projects build their own splitting rules, blockers, address and cost policies and headless checkouts on top of it.

## The promise

- **From 2.0.0 on, the public API below only changes incompatibly in a new major version.** Patch and minor versions never remove or incompatibly change anything listed here (see [Versions](#versions)).
- **Deprecation first:** anything a major version removes or changes incompatibly is first marked `@deprecated` (for things that aren't PHP: named as deprecated in this file) in a minor version released before that major version, with the replacement named in the docblock and the changelog.
- **Support period:** 2.x receives bug and security fixes for 12 months after 3.0.0 is released, on a best-effort basis (no guarantee that a problem is fixed, nor when). 1.x receives no fixes (it never had a binding promise); update to 2.x.
- **Everything not listed here is internal** and may change in any version, also in a patch version.
- **Support and fixes** (answers to questions, bug reports, bug and security fixes) are best effort, without a guaranteed response time or fix; this applies to support and fixes only, not to the API promise above. This is not a warranty; the licence is MIT.

The public API was reviewed once before 2.0.0; every change from that review is named in the changelog (2.0.0).

## What is public API

Everything marked `Public API: stable within a major version` in its docblock (except members marked `@internal` and the exceptions named below), plus the contracts below. How to use them: the README, section *Extending*.

### PHP

Namespace `Mn\MultiDelivery`. For services the container builds, the **constructor is internal**: get them from the container (the service id is the class name) and call them; mocking them in tests is fine, subclassing or decorating them isn't covered. For events and value classes the constructor is public, and new constructor arguments are only added as optional trailing ones.

- **Interfaces** (implement them; no method is added to them in a minor version: a new capability gets a new, optional interface):
  - `Strategy\DeliverySplitStrategyInterface` (tag `mn.multi_delivery.strategy`)
  - `Policy\SplitBlockerInterface` (tag `mn.multi_delivery.blocker`)
  - `Policy\DeliveryAddressPolicyInterface` (tag `mn.multi_delivery.address_policy`)
  - `Policy\DeliverySeparationInterface` (tag `mn.multi_delivery.separation`, since 2.1.0)
  - `Policy\ShippingCostPolicyInterface` (one service; change it by decorating the service id `Mn\MultiDelivery\Policy\ShippingCostPolicyInterface`, several policies combine by decorating each other)
- **Store API route:** `Route\AbstractDeliveryPlanRoute` (decorate it, Shopware's `getDecorated()` pattern; no abstract method is added in a minor version) and `Route\DeliveryPlanRouteResponse`.
- **Value classes:**
  - `Cart\DeliveryPlan`: its constructor, every public method, `EXTENSION` (`mnDeliveryPlan`), `MAIN_GROUP` (`main`), the id format of added deliveries (`delivery-<n>`)
  - `Cart\DeliveryGroupInfo`: its constructor (listeners that add deliveries attach it), the getters, `EXTENSION` (`mnDeliveryGroup`)
  - `Strategy\RootItem`, `Strategy\Allocation`, `Strategy\DeliveryGroup`: constructors, public properties and methods, the group id rule (1–64 letters, digits or dashes)
  - `Rule\DeliveryCountRule`: `RULE_NAME` (`mnMultiDeliveryCount`), the fields `count` and `operator`
- **Services** (constructor internal, see above):
  - `Service\DeliveryPlanService`: `getPlan()`, `toggle()`, `setStrategy()`, `setGroup()`, `setGroupAddress()`, `addGroup()`, `removeGroup()`, `move()`, `reset()`, `describe()` and the keys it returns, the constants `MAX_MANUAL_GROUPS` and `MAX_CONFIGURED_GROUPS` (their values may be raised in a minor version)
  - `Service\SplitGuard`: the `REASON_*` constants, `isActive()`, `blockReason()`
  - `Service\SplitSettings`: the constants and the public methods
  - `Policy\DeliveryAddressPolicies` (every registered address policy together): `isAllowed()`, `isCountryAllowed()`
- **Events** (listen to them; their constructors are public for tests of listeners; subclassing them isn't covered):
  - `Event\DeliveryAllocationEvent` (on every cart calculation while the plan is on and the cart may be split) and `Event\SplitDeliveriesBuiltEvent` (when that calculation builds at least two deliveries); keep their listeners fast
  - `Event\DeliveryPlanChangedEvent` and its `ACTION_*` constants: dispatched after every planner action (storefront or Store API), also when the input was refused and the plan stayed as it was; not dispatched while Multi Delivery is switched off for the sales channel
  - `Event\SplitOrderConvertedEvent`, `Event\SeparateOrdersPlacedEvent` (orders of the checkout, the main order last; exceptions of its listeners are logged, not thrown)
- **Errors:** `Exception\MultiDeliveryException` (extends `CartException`), its factory methods and its error codes `MN_MULTI_DELIVERY__SEPARATE_ORDER_PAYMENT`, `MN_MULTI_DELIVERY__SEPARATE_ORDER_INVALID`; the cart errors `Cart\Error\DeliveryAddressBlockedError` (blocks the order) and `Cart\Error\DeliveryShippingMethodChangedError` (warning): constructors, `KEY` (the message keys `mn-multi-delivery-address-blocked`, `mn-multi-delivery-shipping-method-changed`), `getGroupId()` and the parameters `delivery`, `groupId` and `addressId` or `newShippingMethodName`.
- **Cart calculation order:** the plugin's cart processor and collector run at priority −5050: after Shopware's `DeliveryProcessor` (−5000) built and priced the single delivery, before `PromotionDeliveryProcessor` (−5100) applies shipping discounts to the final deliveries.

### Service tags

- `mn.multi_delivery.strategy`: the priority is the position in the list customers see; the built-in rules use 300 (`manual`), 200 (`availability`), 150 (`deliveryTime`) and 100 (`warehouse`).
- `mn.multi_delivery.blocker`: blockers run after the built-in checks; the first reason wins.
- `mn.multi_delivery.address_policy`: an address must be allowed by every policy.
- `mn.multi_delivery.separation` (since 2.1.0): `DeliverySeparationInterface::separationKeys()` returns top-level line item id => separation key (1–64 letters, digits or dashes; an invalid key throws `\InvalidArgumentException`; items left out are unconstrained). Only while the cart may be split (`SplitGuard::isActive()`, no `blockReason()`), and nothing else changes: no setting is read differently or overridden, the plan is never switched on, no cart error is added, order placement is unchanged.
  - **Never in one delivery:** with the plan on, every group holding items of two or more keys is divided into one group per key, after the rule's allocation (before the customer's adjustments, which may target the divided groups) and again after `DeliveryAllocationEvent`, under every rule. The group of the key of the group's first keyed item (cart order) keeps the group's id, label and settings, with the unkeyed items; every other key gets a derived group (format under *Data*) with the source group's label and flags. With the manual rule, derived groups of a delivery count as that delivery in the customer's assignments.
  - **Several policies:** items no registered policy keys are unconstrained; two items share a delivery only if every policy gives them the same key, so an item one policy leaves out is kept apart from the items that policy keys (a missing key counts as its own value).
  - **Not optional:** with two or more keys among the cart's items and the plan on, `DeliveryPlanService::toggle(false)` is refused (no change, `DeliveryPlanChangedEvent` still dispatched); planner state `splitRequired` is true.
  - **Moves** (while the plan is on and the cart may be split): a move to a delivery holding items of another key is refused; with the manual rule, `main` and empty added deliveries accept every key (`main` is left out for an item already in `main` or a group divided off it while `main` holds another key). Planner state `moveTargetsByItem` lists the allowed targets per item; with the plan off it equals `moveTargets`.
  - Without a tagged service, or with only empty key maps, everything behaves as in 2.0.0 (`splitRequired` false, `moveTargetsByItem` equal to `moveTargets` for every item).

### Store API

The HTTP contract for headless checkouts: routes, route names, bodies, response fields, apiAliases, refusal outcomes and error keys, as described in `src/Resources/Schema/StoreApi` (part of Shopware's Store API reference, `/store-api/_info/openapi3.json`). The PHP class `DeliveryPlanRoute` behind it is internal.

- **Routes** (scope `store-api`, login required, guests allowed; without a customer `403` `FRAMEWORK__ROUTING_CUSTOMER_NOT_LOGGED_IN`, Shopware's error):

  | Route name | Method and path | Body | Response |
  |---|---|---|---|
  | `store-api.mn.multi-delivery` | `GET /store-api/checkout/multi-delivery` | none | `mn_multi_delivery` (planner state) |
  | `store-api.mn.multi-delivery.change` | `POST /store-api/checkout/multi-delivery/toggle` | `enabled` | cart |
  | | `POST …/strategy` | `strategy` | cart |
  | | `POST …/group` | `groupId`, `addressId`?, `shippingMethodId`? | cart |
  | | `POST …/add-group` | none | cart |
  | | `POST …/remove-group` | `groupId` | cart |
  | | `POST …/move` | `lineItemId`, `fromGroupId`, `toGroupId`, `quantity`? | cart |
  | | `POST …/reset` | none | cart |

  Other actions don't match the route (`404`). The storefront planner's form for moving items names the target `groupId`; the Store API names it `toGroupId`. Both stay.
- **Planner state** `mn_multi_delivery`: `plan` (`mn_delivery_plan`: `enabled`, `strategy`, `groups`, `assignments`, `manualGroups`, `adjustments`), `blockReason`, `strategies`, `strategy`, `manualMoves`, `adjustable`, `adjusted`, `manualGroups`, `moveTargets`, `moveTargetsByItem` (since 2.1.0: line item id => the group ids of `moveTargets` that item may be moved to), `groupNumbers` (since 2.1.0 in the order the checkout places the deliveries while deliveries become separate orders: those first, the main order's last; otherwise in cart order; deliveries without items last), `splitRequired` (since 2.1.0: items that must not share a delivery are in the cart, it may be split and the plan is on, so `toggle` with `enabled: false` is refused), `extraShippingCosts`, `shippingCountryId`, `addressIds`, `separateOrders` (`enabled`, `mode`, `paymentAllowed`, `separateGroupIds`, `totalPrice`, `orders[]` with `main`, `groupId`, `addressId`, `countryId`, `lineItems`, `positionPrice`, `shippingCosts`, `netPrice`, `totalPrice`, `taxStatus`, `calculatedTaxes[]` (`taxRate`, `tax`), `blockingErrors`). New fields may be added in minor versions; fields aren't removed or renamed within a major version. Empty maps are serialised as JSON lists (`[]`), not objects: `plan.groups`, `plan.assignments` and `plan.assignments.<line item id>`, `plan.adjustments` and its nested maps (`<rule>`, `<rule>.<line item id>`), `groupNumbers`, `moveTargetsByItem` and `separateOrders.orders[].lineItems` (clients treat `[]` as an empty map).
- **Cart responses:** in a split cart (two or more deliveries) every delivery carries `extensions.mnDeliveryGroup` (`mn_delivery_group`: `groupId`, `label`, `locked`, `warehouseId`, `warehouseName`); a delivery whose address can't be used puts `mn-multi-delivery-address-blocked` into the cart's `errors` (blocks the order), one whose shipping method is unavailable `mn-multi-delivery-shipping-method-changed` (warning).
- **Refused input is not an error:** every action answers `200` with the recalculated cart and an unchanged plan, and `DeliveryPlanChangedEvent` is still dispatched. While Multi Delivery is switched off for the sales channel, every action returns the unchanged cart. Per action:
  - `toggle`: a missing `enabled` counts as `false`. While `splitRequired` is true, `enabled: false` is refused (since 2.1.0).
  - `strategy`: a rule not in `strategies` leaves the active rule unchanged.
  - `group`: a group id the planner doesn't show (not `main`, not added, not a delivery of the current split) or a 31st delivery with its own settings stores nothing; an `addressId` or `shippingMethodId` that isn't a 32-character lowercase hex id is stored as null (the cart's shipping address or method).
  - `add-group`: a sixth added delivery leaves `manualGroups` unchanged. Added deliveries are used by rules with `manualMoves` (the manual rule); with another rule they are kept for when the customer switches.
  - `remove-group`: an id that isn't in `manualGroups` (`main`, a delivery of an automatic rule, an unknown id) leaves the plan unchanged.
  - `move`: an unknown line item, a `fromGroupId` that doesn't hold the item, a `toGroupId` not in `moveTargets` or equal to `fromGroupId`, a `toGroupId` not in the item's `moveTargetsByItem` (since 2.1.0), or a rule that allows neither manual moves nor adjustments leave the distribution unchanged; a quantity above what the delivery holds is capped; `quantity` 0 or missing moves the whole quantity.
  - `reset`: drops the adjustments of the active rule only; with the manual rule nothing changes.
- **Placing the order:** `POST /store-api/checkout/order` places separate orders the same way as the storefront and returns the main order; when every delivery is a separate order, it returns the last separate order. All orders of the checkout carry `customFields.mn_multi_delivery_orders`.

### Data

- Cart extensions `mnDeliveryPlan` (`DeliveryPlan`) and `mnDeliveryGroup` (`DeliveryGroupInfo`, on each delivery of a split cart)
- `order_delivery.customFields.mn_multi_delivery` (`group`, `label`, `warehouseId`, `warehouseName`)
- `order.customFields.mn_multi_delivery_orders` (`group`, `orders[]` with `id`, `orderNumber`, `country`, `countryIso`, `amountTotal`, `currencyIso`)
- the Rule Builder condition `mnMultiDeliveryCount`
- the technical rule names (`manual`, `availability`, `deliveryTime`, `warehouse`) and their group id formats (see *Delivery groups* in the README)
- the id format of groups divided off by the separation (since 2.1.0): `<source group id cut to 55 characters>-<first 8 hex characters of sha256(key)>`; with several separation policies the key is the policies' keys in tag order joined by `|`, an empty entry for a missing key, trailing empty entries left out
- setting keys `MnMultiDelivery.config.*` and the values of the choice settings (`countryMode`: `sameCountry`, `separateOrders`, `allSeparate`; `extraDeliveryCosts`: `each`, `free`, `flat`; `defaultStrategy` and `strategies`: rule names)
- the document config key `mnOrderDeliveryId` (an order delivery id): a delivery note created with it shows only that delivery's address, items and quantities

### Templates

- Twig block names in `component/mn-multi-delivery/planner.html.twig`, `component/mn-multi-delivery/delivery-overview.html.twig`, `component/mn-multi-delivery/finish-order.html.twig`, `component/mn-multi-delivery/separate-orders.html.twig`, the `page_checkout_summary_mn_separate_*` blocks in `page/checkout/summary.html.twig`, and `mn_multi_delivery_cart_hint` in `page/checkout/cart/index.html.twig`
- the variables inside a planner delivery (`delivery`, `info`, `groupId`, `groupNumber`, `settings`) and in the separate-order templates (`mnOrder`, `summary`, `order`)
- the page data `page.extensions.mnMultiDelivery` on the confirm page (the keys of `DeliveryPlanService::describe()`, including `separateOrders` with `cart` and `country` per order, and `addresses`), `page.extensions.mnSeparateOrders` on the finish page (`orders`, main order last, `others`, `totalPrice`) and `page.extensions.mnMultiDeliveryCartHint.deliveries` on the cart page
- the mail templates `mn-multi-delivery/mail/order-deliveries.{html,txt}.twig` and their variables (`order`, `currencyIsoCode`, `mnDeliveryTexts` with `heading`, `delivery`, `shipsFrom`, `deliverTo`, `expected`)

### Storefront and administration

- The form actions of the planner (the storefront routes `frontend.mn.multi-delivery.toggle`, `.strategy`, `.group`, `.address`, `.add-group`, `.remove-group`, `.assign`, `.reset`, their paths under `/checkout/multi-delivery/` and their field names); the JS plugin name `MnMultiDelivery`, its selector `[data-mn-multi-delivery]`, its option names (`updatingText`, `updatedText`, `summarySelector`, `hashSelector`, `submitSelector`, `loadingClass`) and its `updated` event
- The admin component `mn-multi-delivery-card`, its blocks (`mn_multi_delivery_card`, `_details`, `_address`, `_shipping`, `_items`, `_actions`) and the route name of the *Deliveries* tab, `mn.multi.delivery.order.detail.deliveries`

### Snippet keys

- Everything under `mnMultiDelivery` (storefront and mail) and `mn-multi-delivery` (administration), including the naming conventions `mnMultiDelivery.strategies.<rule>`, `mnMultiDelivery.strategyHints.<rule>`, `mnMultiDelivery.groups.<group id>` and `mnMultiDelivery.blocked.<reason>` that extensions add to
- `checkout.mn-multi-delivery-address-blocked`, `checkout.mn-multi-delivery-shipping-method-changed` and `error.MN_MULTI_DELIVERY__*`

## What is not

- Classes marked `@internal`: controllers, subscribers, the cart processor (`SplitDeliveryProcessor`; its position in the calculation is public, see above), installers (`CustomFieldInstaller`), `StrategyRegistry`, `MailBlock`, `DeliverySeparation` (the registered separation policies together; use the interface and the tag), and the separate-order classes (`SeparateOrderSplitter`, `SeparateOrderCalculator`, `SeparateOrderContextFactory`, `SeparateOrderCartOrderRoute`, and the values they pass around, `SeparateOrderSplit` and `SeparateOrderPart`).
- Built-in implementations: `ManualStrategy`, `AvailabilityStrategy`, `DeliveryTimeStrategy`, `WarehouseStrategy`, `SameCountryAddressPolicy`, `ExtraDeliveryCostPolicy`, `DeliveryPlanRoute`. Use them through their interfaces, tags and service ids (to replace `SameCountryAddressPolicy`, decorate it). Their code and exact results can improve in minor versions.
- The constructors of the services listed above.
- The cart extension `mnSingleDelivery` (a calculation detail; use `extraShippingCosts`), the cart hash extension, the confirm page's `addressForm`, the storefront controller behind the planner's form actions and its HTML responses (`planner-partial.html.twig`).
- Shopware's own blocks the plugin adds to (`page_checkout_cart_product_table`, `page_checkout_confirm_product_table`, `page_checkout_finish_product_table`, `page_checkout_finish_order`, `page_checkout_summary_inner`, `page_account_order_item_detail_table_footer`, and the pending-order blocks): they belong to Shopware, and which of them the plugin uses can change in a minor version.
- The admin component `mn-multi-delivery-country-mode-info` and the `sw-order-detail` override.
- The texts of log entries and exception messages.
- Markup and CSS classes inside the blocks. Override blocks, don't depend on the HTML they render today.

## Versions

- **Patch (2.0.x):** bug fixes only.
- **Minor (2.x):** new features and new extension points. Nothing public is removed or changed incompatibly.
- **Major (3.0):** may remove or change public API. Anything removed or changed incompatibly is first marked `@deprecated` in an earlier minor version, with the replacement named in the docblock and the changelog.
- **Support period:** after 3.0.0 is released, 2.x receives bug and security fixes for 12 months, on a best-effort basis (no guarantee that a problem is fixed, nor when). 1.x is not supported.

Each minor version supports the Shopware versions named in `composer.json` (currently `~6.7.14`: Shopware 6.7.14 and newer 6.7 releases; PHP 8.2 or newer). Raising the minimum Shopware version is announced in the changelog.

## How compatibility is checked

Every push to `main`, every pull request and every version tag runs `.github/workflows/tests.yml`, on Shopware 6.7.14.0 and the newest released 6.7, resolved on every run; trunk as an early warning. The job names show the version tested.

- **PHPStan (level 8) and the unit tests:** 6.7.14.0 with the lowest dependencies on PHP 8.2, the newest 6.7 with the highest dependencies on PHP 8.3 and 8.4. PHPStan also analyses the example plugin.
- **The example plugin's test** (`tests/Unit/Example/ExamplePluginTest.php`) also checks that every class of this plugin the example uses is marked public and listed in this file.
- **Integration tests in an installed shop** on both versions, with the example plugin installed next to this one, including the Store API (planner state and every action, each with a refused input) and separate orders placed for real. They also run on `trunk` (the next minor; allowed to fail, as an early warning).
- **The administration internals the plugin overrides** (`tests/ci/admin-overrides.json`) are checked against each of these versions. The admin extension builds on a computed property and a Twig block of `sw-order-detail`; if Shopware renames one, the Deliveries tab would silently disappear, and this check fails instead.
- **A run without data can't look green:** a check fails the job when tests were skipped that should have run.
- **The committed builds** of the administration and storefront JS match their sources (recorded source hash).

Known dependencies on Shopware internals:

| Where | Depends on | If it changes |
|---|---|---|
| Administration | `sw-order-detail`: `orderDetailTabs`, block `sw_order_detail_content_tabs_extension` (since 6.7.14) | the Deliveries tab is missing; caught by the override check |
| Delivery note per delivery | `DocumentOrderCriteriaEvent`, `DeliveryNoteOrdersEvent` | Shopware plans to replace them in 6.9 |
| Separate orders | the context persister's option keys (`sw-shipping-address`, rule ids) | a separate order could keep the main address; covered by `SeparateOrderPlacementTest` (a separate order ships to its own address with its country's tax); persisted shipping-address keys aren't exercised |
| Separate orders | the context persister keeps one stored context per customer and sales channel, and `save()` with a customer id moves it to the saving token; `CartOrderEventSubscriber` saves each placed order's context | if Shopware stops moving the row, putting the customer's context back is a no-op; covered by `SeparateOrderPlacementTest` (the customer stays logged in) |
