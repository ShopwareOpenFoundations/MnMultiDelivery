# Public API review before 2.0.0 (FEAT-0001, T7)

Reviewed 2026-11-30 at `21af794` (T1 committed; T2, T3, T4 in progress, none of their files touched). Scope: every item of every section of `docs/compatibility.md` (as of 1.4.0), every class with the docblock `Public API: stable within a major version` (`grep -rl "Public API: stable" src`: 24 files, plus `DeliveryPlanService`, whose docblock read "Public API: the public methods are stable"; all in part B), and the known topics of `docs/system/modules/extension-surface.md` (*Risks*, *Open questions*; part C).

Review questions per item (architecture.md, *R9, R14*):

1. **Used:** used by the example plugin (`examples/MnMultiDeliveryExample`) or documented in the README (*Extending*, *Store API*)?
2. **Stable:** can it be kept stable for a whole major version?
3. **Too much:** is a constructor, method, constant or field promised (or left ambiguous) that should be internal?
4. **Still true:** are the 1.x statements still true (best effort, CI versions, package name, "not covered by tests")?
5. **Matches code:** does the promise match the code?

Verdicts (as in the sibling plugin's review): **keep** (no change), **clarify** (wording only, nothing narrowed or widened that was relied on), **narrow** (a promise or an ambiguous public member becomes explicitly internal; doc and docblock only, no code changes), **widen** (something already relied on or documented elsewhere becomes explicitly promised; doc and docblock only), **change code** (changes code or behaviour an extension or a Store API client could observe; waits for the owner's approval, Open question 4).

## Result

- **One `change code` item, approved by the owner on 2026-11-30 and applied:** P1 below (`remove-group` with an id that isn't a delivery the customer added now changes nothing). Everything else is doc or docblock only; no PHP signature, route, field, block or key changes.
- **Store API refusals (Open question 4, decided: keep the silent no-op):** every action returns `200` with the recalculated, otherwise unchanged cart for an input it refuses; the outcome per action is written into the schema descriptions (`src/Resources/Schema/StoreApi/paths/multi-delivery.json`) and in compatibility.md. Table in part D; T5 tests these outcomes.
- **Narrow (doc and docblock only):**
  - `SeparateOrderSplit`, `SeparateOrderPart` become `@internal`: no public method, event or route accepts or returns them; they only travel between `@internal` classes (`SeparateOrderSplitter`, `SeparateOrderCalculator`, `SeparateOrderContextFactory`). Promising them would freeze the separate-order internals for no extension use.
  - The constructors of the services `DeliveryPlanService`, `SplitGuard` and `SplitSettings` are internal (the container builds them); subclassing or decorating these services isn't covered (mocking them in tests is). Their public methods, constants and service ids stay promised.
  - The cart extension `mnSingleDelivery` (`SplitDeliveryProcessor::SINGLE_DELIVERY_EXTENSION`, named in the 1.3.0 changelog) is internal: it is a calculation detail of `extraShippingCosts`, which is the public field. The processor stays `@internal`.
  - The values of the limits `DeliveryPlanService::MAX_MANUAL_GROUPS` (5) and `MAX_CONFIGURED_GROUPS` (30) may be raised in a minor version; the constants stay.
- **Widen (doc and docblock only):**
  - `DeliveryAddressPolicies` (all address policies together; `isAllowed()`, `isCountryAllowed()`, service id) becomes public: the 1.3.0 changelog announced `isCountryAllowed()` as new API while the class was `@internal`. Constructor internal.
  - Event constructors (for unit tests of listeners, as `ExamplePluginTest` does) with the rule "new constructor arguments only as optional trailing ones"; the same rule for the constructors of the value classes.
  - The cart processor's position: after Shopware's `DeliveryProcessor` (−5000) and before `PromotionDeliveryProcessor` (−5100), at priority −5050.
  - Template contracts the README already documents but compatibility.md didn't list: the block `mn_multi_delivery_cart_hint` and page data `page.extensions.mnMultiDeliveryCartHint.deliveries`; the confirm page data `page.extensions.mnMultiDelivery` (the keys of `DeliveryPlanService::describe()` plus `addresses`); the variables inside a planner delivery; the storefront plugin's selector `[data-mn-multi-delivery]` and option names; the admin route name `mn.multi.delivery.order.detail.deliveries`; the snippet keys outside the two namespaces (`checkout.mn-multi-delivery-*`, `error.MN_MULTI_DELIVERY__*`) and the naming conventions `mnMultiDelivery.strategies.<name>`, `.strategyHints.<name>`, `.groups.<id>`, `.blocked.<reason>`; the document config key `mnOrderDeliveryId` (one delivery note per delivery, sent by the admin card; Admin API clients can send it too).
  - The Store API response schema: `blockReason`, `extraShippingCosts`, `separateOrders.mode`, `separateOrders.separateGroupIds`, `orders[].groupId`, `orders[].addressId` are always present and become `required` (they always were in the response); `extraShippingCosts` uses the same `["number", "null"]` form as the other nullable fields instead of the OpenAPI 3.0 `nullable`.
- **Clarify:** the binding promise replaces "best-effort basis" (R9, ADR-0014); deprecation rule; support period (R14); 1.x unsupported; package name `mnaczenski/multi-delivery`; supported range and CI wording (convention: "6.7.14.0 and the newest released 6.7, resolved on every run; trunk as an early warning"); "no new methods on public interfaces in minor versions"; `DeliveryPlanChangedEvent` is also dispatched after a refused input and never while Multi Delivery is switched off for the sales channel; `add-group`/`remove-group` "manual rule only" (the code doesn't check the rule; see part D); Store API `move` takes `toGroupId`, the storefront form `groupId` (both kept); `SplitSettings`'s misplaced docblock (the text of `defaultPlan()` stood above `cartHint()`); the order route's return value when every delivery is a separate order.
- **Changelog:** `CHANGELOG.md` `## 2.0.0` names the review and every item above.
- **ADRs:** ADR-0014 (binding promise, 12-month 2.x support) supersedes ADR-0011; ADR-0015 (committed builds until release zips exist, CI source-hash check; Open question 1 accepted) with a note in ADR-0007; ADR-0005 points to ADR-0014.

## Change code (owner-approved)

| # | Proposal | Today | Why | Applied (owner-approved 2026-11-30) |
|---|---|---|---|---|
| P1 | `remove-group` only acts on ids in `plan.manualGroups`; any other id (including `main` and the group ids of an automatic rule) returns the unchanged cart | `DeliveryPlan::removeManualGroup()` also clears the address and shipping method stored for any other id it gets: `remove-group` with `main` resets the first delivery's address and shipping method; with an automatic rule's id (`now`, `time-1`, …) it resets that delivery's choice. No storefront path sends such ids; the Store API accepts them. | The README (*Store API, Behavior*) already promises "input that doesn't fit has no effect … an unknown group"; the code contradicts it for these ids. Fixing it after 2.0.0 would be a behaviour change under the binding promise, so 2.0.0 is the moment. | `DeliveryPlanService::removeGroup()` returns early when the id isn't in `getManualGroups()` (the event is still dispatched, like every refused input), and `DeliveryPlan::removeManualGroup()` ignores such ids too (defence in depth, owner's choice). Unit tests `DeliveryPlanTest::testOnlyAddedGroupsCanBeRemoved` and `DeliveryPlanServiceTest::testRemovingADeliveryThatWasNotAddedChangesNothing`; schema description of `remove-group` and compatibility.md say "any other id: plan unchanged"; CHANGELOG 2.0.0 *Fixed* line. T5 can test `main` as the refused input. |

Break run (scratch copy, reverted): with both guards removed, both tests fail; with only the `DeliveryPlan` guard removed, `DeliveryPlanTest` fails. The service test can't fail on its own while the `DeliveryPlan` guard exists (the service guard is the second line of defence). `docs/system/modules/` (T9) still describe the old behaviour where they mention `removeManualGroup()`; T9 corrects them.

Considered and **not** proposed (changes behaviour without a PRD need; kept and documented instead): turning refused inputs into `400` errors (Open question 4 decided: silent no-op); rejecting `add-group` with an automatic rule; rejecting `group` ids that aren't 32-character lowercase hex (treated as null today, i.e. "use the cart's shipping address / shipping method"); rejecting `move` quantities above what the delivery holds (capped today); a `toggle` without `enabled` (taken as `false` today).

## A. docs/compatibility.md, item by item

### Introduction and policy

| Item | Used | Verdict | Reason |
|---|---|---|---|
| "follows semantic versioning for its public API" | README *Extending* | keep | |
| "reference plugin … best-effort basis; not a support or warranty commitment" (ADR-0011) | README | clarify | Q4: replaced by *The promise* (R9): binding for the API from 2.0.0; best effort only for support response times; no warranty (MIT). ADR-0011 superseded by ADR-0014. |
| Package identity (not stated) | README install | clarify | Q4: `mnaczenski/multi-delivery` (T1); plugin `MnMultiDelivery` and namespace `Mn\MultiDelivery` unchanged. Named in the first line. |
| "Everything marked `Public API: stable…` in its docblock" | ExamplePluginTest | clarify | Q3: class marker vs. constructors of services was ambiguous. Now: "except members marked `@internal` and the exceptions in the table"; per class, what is promised is listed. |

### PHP

| Item | Used | Verdict | Reason |
|---|---|---|---|
| `DeliverySplitStrategyInterface` | example `BulkyGoodsStrategy`, README | keep + clarify | Q2: an added method breaks every implementer. Rule added: no new methods on public interfaces in minor versions (a new capability gets a new, optional interface). |
| `SplitBlockerInterface` | example `PreorderBlocker` | keep + clarify | as above |
| `DeliveryAddressPolicyInterface` | README | keep + clarify | as above. Decorating `SameCountryAddressPolicy` "takes over its tag" relies on Symfony moving tags to the decorator [inferred, no test]; wording kept, as documented since 1.0.0. |
| `ShippingCostPolicyInterface` | README | keep + clarify | as above. Topic "why decorate-only": one service prices the extra deliveries; several policies combine by decorating each other (`.inner`), which keeps the order explicit. Stated in compatibility.md. |
| `AbstractDeliveryPlanRoute` | README | keep | Shopware's abstract-route pattern; new abstract methods would break decorators, so the same rule as for interfaces applies (stated). |
| `DeliveryPlanRouteResponse` | README | keep | |
| `DeliveryPlan` | example (constructed in tests), README *Data* | keep | All public methods, `EXTENSION`, `MAIN_GROUP`, the manual group id format `delivery-<n>`. |
| `DeliveryGroupInfo` | README *Data* | keep + widen | Constructor listed: listeners of `SplitDeliveriesBuiltEvent` that add deliveries need it to attach `mnDeliveryGroup`. |
| `RootItem`, `Allocation`, `DeliveryGroup` | example, README contract table | keep | `final` value classes; constructor rule "new arguments only optional and trailing" stated. |
| `DeliveryCountRule` | README *Rule Builder* | keep | `RULE_NAME`, fields `count`, `operator`. |
| `SplitGuard` | README *How it works* | narrow | Constructor internal (service); `REASON_*`, `isActive()`, `blockReason()`, service id promised. Subclassing/decorating not covered. |
| `SplitSettings` | README | narrow + clarify | Constructor internal; constants and public methods promised. Misplaced docblock fixed (no code change). |
| `DeliveryPlanService` "public methods" | README *Store API* (same logic) | narrow + clarify | Constructor is a public method but internal (service). Promised: `getPlan()`, `toggle()`, `setStrategy()`, `setGroup()`, `setGroupAddress()`, `addGroup()`, `removeGroup()`, `move()`, `reset()`, `describe()` and its keys, the constants, the service id. Limit values may be raised in minors. Docblock changed to the standard marker so the grep cross-check finds it. |
| events (5) | example: `DeliveryAllocationEvent`, `SplitOrderConvertedEvent` | keep + widen + clarify | Constructors listed (tests of listeners; optional trailing arguments only). `DeliveryPlanChangedEvent`: dispatched after every action of the planner, also when the input was refused (plan unchanged), never while Multi Delivery is off for the sales channel (docblock and compatibility.md). Subclassing events isn't covered. |
| `SeparateOrderSplit`, `SeparateOrderPart` | — | narrow | Not reachable from any public API (see *Result*). `@internal`. |
| `MultiDeliveryException` and its error codes | README *Data* | keep | Codes, factory methods, `CartException` parent (storefront snippet `error.<code>`). |
| `DeliveryAddressBlockedError`, `DeliveryShippingMethodChangedError`, message keys, parameters | README *Store API* | keep | `KEY`, constructor, `getParameters()` keys, `getGroupId()`, level and `blockOrder()`. |
| `DeliveryAddressPolicies` (not listed; `@internal`) | CHANGELOG 1.3.0 | widen | See *Result*. |

### Service tags

| Item | Verdict | Reason |
|---|---|---|
| `mn.multi_delivery.strategy` (priority = position in the list) | keep + clarify | Built-in priorities (manual 300, availability 200, deliveryTime 150, warehouse 100) listed, so extensions can place their rule (the example uses 120). |
| `mn.multi_delivery.blocker` | keep | Runs after the built-in checks. |
| `mn.multi_delivery.address_policy` | keep | All policies must allow. |
| Cart processor and collector priority −5050 (not listed) | widen | Topic "is −5050 a contract": yes; promotions on split deliveries depend on it and extensions placing own processors need the position. |

### Store API

| Item | Verdict | Reason |
|---|---|---|
| "the routes and fields in `src/Resources/Schema/StoreApi`" | clarify + widen | Routes, route names, bodies, fields and refusal outcomes listed in compatibility.md; schema: always-present fields `required`; refusal outcomes in each action's description (part D). |
| Store API `move` `toGroupId` vs storefront `groupId` (topic) | keep + clarify | Two contracts (Store API body, storefront form field); renaming either breaks its clients. Documented side by side. |
| Silent no-ops (topic) | keep + clarify | Open question 4 decided; documented per action. |
| "the order route placing separate orders and returning the main order" | clarify | When every delivery is a separate order (`allSeparate` with nothing left for the main order) the route returns the last separate order (README already says so). |
| Cart response: `extensions.mnDeliveryGroup` | keep + clarify | Fields `groupId`, `label`, `locked`, `warehouseId`, `warehouseName`, apiAlias `mn_delivery_group`. |

### Data

| Item | Verdict | Reason |
|---|---|---|
| cart extensions `mnDeliveryPlan`, `mnDeliveryGroup` | keep | |
| `mnSingleDelivery` (not listed; changelog 1.3.0) | narrow | Stated internal. |
| `order_delivery.customFields.mn_multi_delivery` | keep | |
| `order.customFields.mn_multi_delivery_orders` | keep | |
| `mnMultiDeliveryCount` | keep | |
| technical rule names and group id formats | keep | Matches `docs` README table and the strategies. |
| setting keys `MnMultiDelivery.config.*` | clarify | Values of the choice settings (`countryMode`, `extraDeliveryCosts`, `defaultStrategy`, `strategies`) promised too. |
| document config `mnOrderDeliveryId` (not listed) | widen | See *Result*. |

### Templates, Storefront, Snippets, Administration, Mail

| Item | Verdict | Reason |
|---|---|---|
| planner blocks (24, checked against `planner.html.twig`) | keep | All 24 `component_mn_multi_delivery*` blocks exist; README lists them. |
| delivery overview, finish order, separate orders blocks | keep | Checked against the templates. |
| `page_checkout_summary_mn_separate_*` | keep | |
| `mn_multi_delivery_cart_hint` (missing) | widen | Topic from extension-surface.md; README documents it. |
| Shopware blocks the plugin overrides (`page_checkout_cart_product_table`, `page_checkout_confirm_product_table`, `page_checkout_finish_product_table`, `page_checkout_finish_order`, `page_account_order_item_detail_table_footer`, `page_checkout_summary_inner`, the three pending-order blocks) | clarify (in *What is not*) | Topic from extension-surface.md: they are Shopware's; the plugin adds to them with `{{ parent() }}`; themes override them as usual, and which ones the plugin uses can change in minors. `planner-partial.html.twig` (the background-update response) is internal. |
| admin card `mn-multi-delivery-card` and its six blocks | keep + widen | Route name added. `mn-multi-delivery-country-mode-info` and the `sw-order-detail` override are internal. |
| page data `page.extensions.mnMultiDelivery.separateOrders`, `page.extensions.mnSeparateOrders` | keep + widen | Confirm page data: all keys of `describe()` plus `addresses` (the planner reads them); `addressForm` internal. |
| mail templates and variables | keep | |
| storefront form actions and field names, JS plugin `MnMultiDelivery`, `updated` | keep + widen | Selector and option names (README lists them). Form actions are the storefront route names `frontend.mn.multi-delivery.toggle`, `.strategy`, `.group`, `.address`, `.add-group`, `.remove-group`, `.assign`, `.reset` (the planner calls `path()` with them), their paths and field names; the controller behind them and its HTML responses stay internal. |
| snippet keys under `mnMultiDelivery` and `mn-multi-delivery` | keep + widen | `checkout.mn-multi-delivery-*`, `error.MN_MULTI_DELIVERY__*` and the naming conventions added. |

### What is not

| Item | Verdict | Reason |
|---|---|---|
| `@internal` classes list | clarify | Adds the separate-order value classes, `StrategyRegistry`, `MailBlock`, `CustomFieldInstaller`; removes `DeliveryAddressPolicies` (now public). |
| built-in implementations | keep | |
| markup and CSS | keep | |

### Versions, range, How compatibility is checked, known dependencies

| Item | Verdict | Reason |
|---|---|---|
| Patch 1.0.x / Minor 1.x / Major 2.0 | clarify | 2.0.x / 2.x / 3.0; deprecation rule of *The promise*; support period (R14); 1.x unsupported. |
| Shopware range `~6.7.14` | clarify | PHP 8.2 or newer added (composer.json). |
| CI ("lowest and highest", "6.7.14.0, 6.7.16.0 and trunk") | clarify | Q4: outdated. Now the convention wording; jobs as T4 builds them (static, integration with the example plugin installed, admin override check, skip check, builds check, tag check). |
| Known dependencies: three rows | keep | The separate-order context keys row stays "not covered by tests yet" until T6's test exists; T9 updates it (tasks.md T7/T9). |

## B. Classes with the public docblock

Cross-check before the review: `grep -rl "Public API: stable" src` → 24 files; plus `DeliveryPlanService` (other wording). After the review: 24 files with the marker (−2 separate-order value classes, +`DeliveryAddressPolicies`, +`DeliveryPlanService` with the standard wording).

| Class | In compatibility.md | Verdict | Change |
|---|---|---|---|
| `Cart\DeliveryGroupInfo` | PHP, Data | keep + widen | constructor listed (doc) |
| `Cart\DeliveryPlan` | PHP, Data | keep | — |
| `Cart\Error\DeliveryAddressBlockedError` | PHP | keep | — |
| `Cart\Error\DeliveryShippingMethodChangedError` | PHP | keep | — |
| `Event\DeliveryAllocationEvent` | PHP | widen | constructor listed (doc) |
| `Event\DeliveryPlanChangedEvent` | PHP | widen + clarify | constructor listed; docblock: when it is (not) dispatched |
| `Event\SeparateOrdersPlacedEvent` | PHP | widen | constructor listed (doc) |
| `Event\SplitDeliveriesBuiltEvent` | PHP | widen | constructor listed (doc) |
| `Event\SplitOrderConvertedEvent` | PHP | widen | constructor listed (doc) |
| `Exception\MultiDeliveryException` | PHP | keep | — |
| `Policy\DeliveryAddressPolicyInterface` | PHP | keep | interface rule (doc) |
| `Policy\ShippingCostPolicyInterface` | PHP | keep | interface rule (doc) |
| `Policy\SplitBlockerInterface` | PHP | keep | interface rule (doc) |
| `Route\AbstractDeliveryPlanRoute` | PHP | keep | — |
| `Route\DeliveryPlanRouteResponse` | PHP | keep | — |
| `Rule\DeliveryCountRule` | PHP, Data | keep | — |
| `SeparateOrder\SeparateOrderPart` | PHP | narrow | docblock `@internal` |
| `SeparateOrder\SeparateOrderSplit` | PHP | narrow | docblock `@internal` |
| `Service\SplitGuard` | PHP | narrow | docblock: constructor internal |
| `Service\SplitSettings` | PHP | narrow + clarify | docblock: constructor internal; misplaced method docblock moved |
| `Strategy\Allocation` | PHP | keep | — |
| `Strategy\DeliveryGroup` | PHP | keep | — |
| `Strategy\DeliverySplitStrategyInterface` | PHP | keep | interface rule (doc) |
| `Strategy\RootItem` | PHP | keep | — |
| `Service\DeliveryPlanService` (other wording) | PHP | narrow + clarify | docblock: standard marker, constructor internal |
| `Policy\DeliveryAddressPolicies` (was `@internal`) | — | widen | docblock: public marker, constructor internal |

Every class with the marker is in compatibility.md, and every class in compatibility.md's PHP section carries it (checked again after the change).

## C. Known topics from docs/system/modules/extension-surface.md

| Topic | Answer |
|---|---|
| Subclassing of events and services (`DeliveryPlanService`, `SplitGuard`) supported? `@final`/`@api` markers? | Not covered: use events by listening, services by calling (mocking in tests is fine), extension points by implementing interfaces, tagging and decorating. No `@final`/`@api` markers added (code-free; the policy text states it). |
| Interfaces gaining methods | Not in minor versions; a new capability gets a new, optional interface. Same for abstract methods of `AbstractDeliveryPlanRoute`. |
| `DeliveryAddressPolicies::isCountryAllowed()` announced but class `@internal` | Widened: the class is public (see *Result*). |
| `mnSingleDelivery` and `mn_multi_delivery_cart_hint` missing from the policy | `mnSingleDelivery` internal (narrow); `mn_multi_delivery_cart_hint` public (widen). |
| Processor priority −5050 not promised | Promised (widen). |
| Store API `toGroupId` vs storefront `groupId` | Both kept, documented side by side. |
| Silent no-ops | Kept (Open question 4), documented per action; P1 (approved, applied) fixed the one case that contradicted the README. |
| Example's Shopware constraint `~6.7.0` | Done in T1 (`~6.7.14`, `mnaczenski/multi-delivery ^2.0`). |
| Shopware blocks the plugin overrides (pending-order, cart table) | Not public (*What is not*). |
| Why `ShippingCostPolicyInterface` is decorate-only | One pricing service; decorators chain. Stated. |
| Example covers 2 of 5 events, 0 of 2 decoration points | Unchanged (PRD non-goal: no new features); `ExamplePluginTest` now also fails when the example uses a class of this plugin that isn't marked public or isn't listed in compatibility.md. |
| Live project plugins consuming the API | Out of scope for a public review (no other repository examined); the promise applies to everyone equally. |

## D. Store API refusal semantics (Open question 4: keep the silent no-op)

Every action answers `200` with the recalculated cart; a refused input leaves the plan as it was, and `DeliveryPlanChangedEvent` is still dispatched. Without a logged-in customer or guest: `403` `FRAMEWORK__ROUTING_CUSTOMER_NOT_LOGGED_IN` (Shopware; corrected by T9 from `CHECKOUT__CUSTOMER_NOT_LOGGED_IN`, which T2 and T5 found isn't what Shopware answers). An action not in the list doesn't match the route (`404`). While Multi Delivery is switched off for the sales channel every action returns the unchanged cart without the event.

| Action | Refused input → outcome (written into the schema description) |
|---|---|
| `GET` | — (`403` without a customer) |
| `toggle` | `enabled` missing → taken as `false` |
| `strategy` | a rule not in `strategies` → strategy unchanged |
| `group` | a group id the planner doesn't show (not `main`, not added, not in the current split) → nothing stored; a 31st configured group → nothing stored; `addressId`/`shippingMethodId` not 32-character lowercase hex → stored as null (the cart's shipping address or method); an address that can't be used → stored, then the cart error `mn-multi-delivery-address-blocked` (blocks the order); an unavailable shipping method → stored, then the warning `mn-multi-delivery-shipping-method-changed` |
| `add-group` | a sixth added delivery → `manualGroups` unchanged (five) |
| `remove-group` | an id not in `manualGroups` (`main`, an automatic rule's group id, an unknown id) → plan unchanged (since P1) |
| `move` | unknown line item, a `fromGroupId` that doesn't hold the item, `toGroupId` not in `moveTargets` or equal to `fromGroupId`, or a rule that allows neither manual moves nor adjustments → distribution unchanged; `quantity` above what the delivery holds → capped; `quantity` 0 or missing → the whole quantity (the schema allows no negative value; the code treats one like 0) |
| `reset` | with the manual rule (no adjustments) → unchanged; adjustments of other rules are never touched |

Correction to architecture.md *R5*: "`move` … of more than available → unchanged distribution" isn't what the code does: the quantity is capped (the README says so too: "Move quantities are capped at what the delivery holds"). T5 asserts the cap.

## E. Handoff to T8 (README "Extending")

- Store API section: `DeliveryPlanChangedEvent` also after refused inputs; the refusal outcomes per action (link to compatibility.md instead of repeating the table); `move`'s `toGroupId` (Store API) vs the storefront form's `groupId`; `remove-group` with an id that isn't an added delivery changes nothing (P1, applied). README *Store API, Behavior* (line 151, "Input that doesn't fit has no effect") is too broad: `group` stores ids that aren't 32-character lowercase hex as null, `toggle` without `enabled` turns the plan off, `move` quantities are capped; say so or link to compatibility.md's per-action list.
- *Extending* intro: "Everything in this section is public API" → refer to compatibility.md as the binding list; mention the constructor rule for services (call them, don't subclass).
- "How it works" names `SeparateOrderSplitter`, `SeparateOrderCalculator` and `SeparateOrderCartOrderRoute`: fine as explanation, but they are internal (and `SeparateOrderSplit`/`Part` now too).
- *Data*: `mnSingleDelivery` isn't mentioned in the README (good); the data page (T8) lists it as stored data, which is independent of the API promise.
- Add `DeliveryAddressPolicies` (check an address or a country against every policy) to the "You want to …" table.
- Processor priority −5050 is now promised (*How it works* already describes it).

## F. Handoff to T9

- compatibility.md *Known dependencies*: the separate-order context keys row still says "not covered by tests yet"; once T6's placement test exists, T9 changes it to "covered by an integration test" (tasks.md T7/T9).
- docs/system: `extension-surface.md` and `cart-delivery-plan.md` (wherever they describe `removeManualGroup()`/`remove-group`) and the open questions answered in part C.
