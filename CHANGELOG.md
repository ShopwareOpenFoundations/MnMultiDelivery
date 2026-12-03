# Changelog

## 2.1.0

- **Delivery separation, a new extension point:** project plugins name top-level cart items that must never share a delivery (dangerous goods, items from different stock owners, …) with the new interface `Mn\MultiDelivery\Policy\DeliverySeparationInterface` (`separationKeys()`: line item id => separation key), tagged `mn.multi_delivery.separation`. While the cart may be split and the plan is on:
  - every delivery holding items of two or more keys is divided into one delivery per key, under every rule, after the rule ran and again after `DeliveryAllocationEvent` listeners, so no listener undoes it. The key of the delivery's first keyed item keeps the delivery's id, address and shipping method; the other keys get derived group ids `<group id cut to 55 characters>-<8 hex characters of sha256(key)>` (a new public group id format);
  - with two or more keys in the cart, the customer can't switch the plan off: `DeliveryPlanService::toggle(false)` and the Store API's `toggle` with `enabled: false` are refused like any refused input (`200`, plan unchanged, `DeliveryPlanChangedEvent` still dispatched), and the planner hides *Ship everything together* and says why (new snippet `mnMultiDelivery.splitRequired`, EN/DE);
  - a move into a delivery holding items of another key is refused; with the manual rule the first delivery always accepts.
  - Nothing else changes: no setting is overridden, the plan is never switched on, no cart error is added, and orders are placed as before. Without a separation policy, everything behaves as in 2.0.0.
- **New planner state fields** (`DeliveryPlanService::describe()`, Store API `GET /store-api/checkout/multi-delivery`, confirm page data): `splitRequired` (bool) and `moveTargetsByItem` (line item id => the group ids of `moveTargets` that item may be moved to). The storefront planner offers per item only those targets.
- **Delivery numbers match the orders:** while deliveries become separate orders, the planner lists and numbers the deliveries in the order the checkout places their orders: those that become separate orders first, then those that stay in the main order (placed last, as before). With *Every delivery* (`allSeparate`), "Delivery n" in the planner, "Order n" in the confirm summary and the n-th order number of the checkout are now the same delivery under every rule (manual, by availability, by delivery time), also when the first delivery goes abroad or the customer split the items. Before, the planner numbered in cart order while the delivery kept in the main order was placed last. `groupNumbers` (planner state, Store API, confirm page data) follows that order (documented in `docs/compatibility.md`), the cart errors `mn-multi-delivery-address-blocked` and `mn-multi-delivery-shipping-method-changed` name the delivery by the same number, and the storefront planner lists the deliveries in it: `component_mn_multi_delivery_list` iterates `page.cart.deliveries` sorted by `md.groupNumbers` (the variable `mnDeliveries`); a theme or plugin that overrides the whole block should keep that sort. Which delivery stays in the main order, the order of the cart's deliveries and the placing order are unchanged. In the hybrid mode the deliveries abroad are now listed first, as their orders are placed first. No new Twig blocks or snippets.
- **Example plugin:** `ShipSeparatelyPolicy` keeps products with the custom field `example_ship_separately` out of other products' deliveries; inert unless the field is set. It also allows that custom field in stored carts (`CartBeforeSerializationEvent`), which a policy reading product custom fields from the line item payload needs.
- **New tests:** unit tests for the separation (division, id format, several policies, adjustments to derived groups, listeners re-mixing keys, also in derived groups of long group ids, refused toggle and moves, `moveTargetsByItem`) and integration tests with the example plugin installed (two deliveries and two orders with every delivery as its own order, nothing split with the plan off or the plugin switched off, refused toggle and move through the Store API); unit tests for the placing order of the deliveries under each rule and fallback and for the numbers in cart errors, and integration tests that compare the planner's numbers, the summary's orders and the placed order numbers through the Store API (the customer's own split, the first delivery abroad, the availability rule).

**Upgrade:** `composer update mnaczenski/multi-delivery`, `bin/console plugin:update MnMultiDelivery`, `bin/console cache:clear`. Nothing to configure; no storefront or administration rebuild (Twig only).

## 2.0.0

First Composer release, as the package `mnaczenski/multi-delivery` (before: `mn/multi-delivery`, never published on Packagist). The plugin name `MnMultiDelivery`, the PHP namespace `Mn\MultiDelivery` and every public identifier are unchanged; settings and order data stay. No new features.

- **The public API is now a binding promise:** from 2.0.0 on, everything listed in `docs/compatibility.md` only changes incompatibly in a new major version, and anything a major version removes or changes is deprecated in an earlier minor version first. Before, the policy was followed on a best-effort basis; best effort now applies to support and fixes only, not to the API promise.
- **Support period:** 2.x receives bug and security fixes for 12 months after 3.0.0 is released, on a best-effort basis (no guarantee that a problem is fixed, nor when). 1.x receives no fixes.
- **Supported:** Shopware 6.7.14 and newer 6.7 releases, PHP 8.2 or newer. CI runs on 6.7.14.0 and the newest released 6.7, resolved on every run; trunk as an early warning. CI also installs the example plugin, fails when tests that should run were skipped, checks that the committed administration and storefront builds match their sources, and checks on a version tag that it matches `composer.json` and this changelog.
- **New tests:** integration tests for the Store API (planner state and every action, each with a refused input) and for separate orders placed for real (two countries with their taxes; a failure while placing cancels the orders already placed and their open payments).
- **API review before 2.0.0:** the whole public API was reviewed once (`specs/public-stable-release/api-review.md`). It removed or renamed nothing; apart from the `remove-group` fix above it changed no code or behaviour; it made explicit what was ambiguous:
  - now **internal** (doc and docblock only): `SeparateOrderSplit` and `SeparateOrderPart` (no public method, event or route passes them; they are marked `@internal`); the constructors of the services `DeliveryPlanService`, `SplitGuard` and `SplitSettings` (get them from the container; subclassing or decorating them isn't covered, mocking them in tests is); the cart extension `mnSingleDelivery` (use the Store API field `extraShippingCosts`). The values of `DeliveryPlanService::MAX_MANUAL_GROUPS` and `MAX_CONFIGURED_GROUPS` may be raised in a minor version;
  - now **listed as public**: `DeliveryAddressPolicies` with `isAllowed()` and `isCountryAllowed()` (announced in 1.3.0 while the class was `@internal`); the constructors of the events, for tests of listeners; the cart processor's position at priority −5050 between Shopware's `DeliveryProcessor` and `PromotionDeliveryProcessor`; the built-in rules' tag priorities; the block `mn_multi_delivery_cart_hint` and the page data `page.extensions.mnMultiDeliveryCartHint`; the keys of the confirm page data `page.extensions.mnMultiDelivery`; the variables inside a planner delivery; the storefront plugin's selector and option names; the route name of the admin *Deliveries* tab; the snippet keys `checkout.mn-multi-delivery-*` and `error.MN_MULTI_DELIVERY__*` and the snippet naming conventions; the values of the choice settings; the document config key `mnOrderDeliveryId`;
  - **rules stated:** no new methods on public interfaces (and no new abstract methods on `AbstractDeliveryPlanRoute`) in minor versions; new constructor arguments of events and value classes only as optional trailing ones;
  - **Store API, documented in the schema** (`/store-api/_info/openapi3.json`): what each action does with an input it refuses (it is not an error: `200` with the recalculated cart and an unchanged plan; see `docs/compatibility.md`); `blockReason`, `extraShippingCosts`, `separateOrders.mode`, `separateOrders.separateGroupIds`, `orders[].groupId` and `orders[].addressId` are marked as always present (they always were); `DeliveryPlanChangedEvent` is also dispatched after a refused input, and not while Multi Delivery is switched off for the sales channel.
- **Fixed:** Store API and storefront `remove-group` with an id that isn't a delivery the customer added (`main`, or a delivery of an automatic rule) cleared the address and shipping method chosen for that delivery. It now changes nothing, like every other refused input; `DeliveryPlan::removeManualGroup()` ignores such ids too.
- **Fixed:** with separate orders, a checkout in which every delivery became a separate order, or in which placing failed, logged the customer (guests included) out: Shopware stores each placed order's context and keeps one stored context per customer, so it ended up under a separate order's token. The customer's stored context is now put back under the customer's token, with the same payment and shipping method (after a failed checkout exactly as before; after placed orders with the chosen addresses reset, as Shopware does after every order).
- **Fixed:** with separate orders, a failure while discarding the main order's calculated copy of the cart, after the main order was placed, cancelled the separate orders while the main order stayed active (and could hide the main order's own error). It is now logged, and the placed orders stand.
- **Fixed:** when every delivery became a separate order, a failure while deleting the customer's cart after placing cancelled the orders already placed. It is now logged, and the placed orders stand.
- **Fixed:** after uninstalling and removing the plugin's code, a stored cart that held a delivery plan made the Store API's cart responses (`GET /store-api/checkout/cart`, adding items) fail with 500 for that customer. Uninstalling (with or without keeping data) now removes the plugin's extensions from stored carts in the `cart` table; their items stay.
- The example plugin is now `mnaczenski/multi-delivery-example` and requires `mnaczenski/multi-delivery ^2.0` and Shopware 6.7.14; its test also checks that it uses only public API.

**Upgrade:** nothing to configure. The administration and storefront builds ship with the package; no Node needed.

1. Install with Composer:
   - from a copied or cloned 1.x plugin in `custom/plugins/MnMultiDelivery`: delete that directory, then `composer require mnaczenski/multi-delivery:^2.0`;
   - if your project required the plugin as `mn/multi-delivery` (from a path or VCS repository): `composer remove mn/multi-delivery` first, then `composer require mnaczenski/multi-delivery:^2.0`.
2. `bin/console plugin:refresh` and `bin/console plugin:update MnMultiDelivery`.
3. `bin/console theme:compile` and `bin/console cache:clear`.

## 1.4.0

- **No silent fallbacks for a delivery's address and shipping method**, following Shopware's behaviour for the order's own address and shipping method:
  - A delivery whose address can't be used (deleted, not the customer's, or rejected by the address policies) keeps the shipping address and gets the new cart error `DeliveryAddressBlockedError` (`mn-multi-delivery-address-blocked`). It blocks the order until the customer picks another address.
  - A delivery whose shipping method is unavailable ships with the main delivery's method and gets the new warning `DeliveryShippingMethodChangedError` (`mn-multi-delivery-shipping-method-changed`). It doesn't block the order.
  - Store API: both appear in the cart's `errors`; before, the input silently had no effect.
- **Separate orders are more robust:**
  - Blocking errors of the main order are checked before any order is placed, so no separate order (and no confirmation mail) goes out for a checkout that can't complete.
  - When placing fails halfway, the open payments of the cancelled orders are cancelled too.
  - Once every order is placed, the checkout succeeds: a failed link of the orders (retried once) or an exception in a `SeparateOrdersPlacedEvent` listener is logged instead of thrown, so customers don't place their orders twice.
- Docs: the compatibility policy is best effort (reference plugin); fixed the *Extending* table and the *Events* table (`SeparateOrdersPlacedEvent`), the example plugin's file name, and the development commands.

## 1.3.0

- **New address in the planner**: each delivery has a *New address* form. The address is checked by Shopware like any other, added to the customer's address book and used for the delivery; the delivery keeps its shipping method. Works for guests and without JavaScript. Only countries the delivery can go to are offered (the address policies decide); others are refused before the address is saved (`error.MN_MULTI_DELIVERY__COUNTRY_NOT_ALLOWED`).
- **Saving shown**: *Ship everything together* says how much shipping that saves, compared with the single delivery Shopware would build.
- **Cart page hint** (new setting *Mention the option on the cart page*, on by default): how many deliveries the order arrives in, or that it can be split in the last step.
- Store API: `extraShippingCosts` in `GET /store-api/checkout/multi-delivery`.
- New `DeliveryPlanService::setGroupAddress()` and `DeliveryAddressPolicies::isCountryAllowed()`; the cart extension `mnSingleDelivery` (`SplitDeliveryProcessor::SINGLE_DELIVERY_EXTENSION`) holds the single delivery's shipping costs while the cart is split.
- New Twig blocks `component_mn_multi_delivery_item_new_address` and `mn_multi_delivery_cart_hint`.

## 1.2.2

Security review of the storefront and Store API endpoints.

- **Shipping methods per delivery** are limited to active methods of the current sales channel. The planner accepted any shipping method id; Shopware's own checks block inactive methods and those whose availability rule doesn't match, but not methods of another sales channel (for example a free shipping method of a B2B channel). This also applies to separate orders, which take their shipping method from the delivery.
- **Addresses per delivery** are only used when they belong to the logged-in customer, also when the cart's data was collected earlier (they were already loaded for the customer only).
- **Delivery settings** (address, shipping method) are only stored for deliveries the planner shows, at most 30: made-up delivery ids grew the stored cart without limit.
- Fixed the integration test of the order conversion, which failed since separate orders decorate Shopware's order route.

## 1.2.1

- Fixed: placing separate orders failed on Shopware releases before 6.7.16 (`SalesChannelContextService::SHIPPING_ADDRESS` exists only since 6.7.16).
- Requires Shopware 6.7.14 or newer. The administration's Deliveries tab builds on `sw-order-detail` internals that exist since 6.7.14; `composer.json` promised `~6.7.0`.
- Continuous integration: PHPStan level 8 and the unit tests against the lowest and highest Shopware 6.7 on PHP 8.2 to 8.4; integration tests in installed shops (6.7.14.0, 6.7.16.0, trunk) with seeded test data; a check that the administration internals the plugin overrides still exist. See `docs/compatibility.md`.
- The tests also run without a shop (`composer install` in the plugin, `composer test`).

## 1.2.0

- New mode for *Deliveries to addresses in another country*: **Separate orders: every delivery is its own order**, in the shipping country too (setting value `allSeparate`). Only the main delivery stays in the main order. With a payment method that doesn't allow separate orders, deliveries in the shipping country stay one order.
- The existing mode `separateOrders` is now labelled **Hybrid: separate orders only for other countries**; its behaviour is unchanged.
- The settings page explains all three modes; the planner marks every delivery that becomes a separate order.
- Store API: `separateOrders.mode` and `separateOrders.separateGroupIds` in `GET /store-api/checkout/multi-delivery`.
- New `SplitSettings::COUNTRY_ALL_SEPARATE` and `SplitSettings::separateOrdersEnabled()`.

## 1.1.0

- New setting *Deliveries to addresses in another country*: keep deliveries in the shipping country (default, as before) or place each delivery to another country as a separate order, calculated by Shopware for that country. The settings page explains what happens.
- New setting *Payment handlers that allow separate orders* (default: Shopware's offline payment handlers).
- Confirm page: deliveries abroad are marked as separate orders, and the summary shows each order's totals and the sum of all orders.
- Finish page shows every order of the checkout in full (address, shipping and payment method, items, totals per order and in total); account order details list the orders placed together.
- New order custom field `mn_multi_delivery_orders`, new event `SeparateOrdersPlacedEvent`, new exception `MultiDeliveryException` (error codes `MN_MULTI_DELIVERY__SEPARATE_ORDER_PAYMENT`, `MN_MULTI_DELIVERY__SEPARATE_ORDER_INVALID`).
- Store API: `separateOrders` in `GET /store-api/checkout/multi-delivery`; `/store-api/checkout/order` places separate orders the same way as the storefront.
- Fixed: `GET /store-api/checkout/multi-delivery` now returns `shippingCountryId`, as documented.
- Previews of separate orders are calculated on copies with tokens of their own, so the customer's cart is never changed by them.

## 1.0.0

- First release.
