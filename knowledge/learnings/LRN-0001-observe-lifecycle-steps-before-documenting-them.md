---
id: LRN-0001
type: mistake
scope: planning
status: accepted
created: 2026-12-03
source: FEAT-0001 (T8, T9, T9c)
seen: 1
---
# Observe install, uninstall and code removal in a throwaway shop before planning or documenting them

## Context
FEAT-0001 R12: T8 wrote `docs/data-and-privacy.md` from the code. T9 ran the lifecycle in a throwaway 6.7.16.0 shop and found three wrong claims: `public/bundles/<plugin>` stays after uninstall and `composer remove`, `plugin:install` writes config.xml defaults over the settings of every sales channel, and a stored cart holding the plugin's `mnDeliveryPlan` makes `GET /store-api/checkout/cart` answer 500 once the plugin's code is removed (`StructEncoder`, `__PHP_Incomplete_Class`). The last one became a product fix (T9c, `evidence/t9c-carts.md`). Same lesson in MnSalesChannelScope LRN-0011.

## Rule
- The architecture lists every lifecycle path the docs will describe (install, update, deactivate, uninstall with and without keeping data, code removed with data left behind) and assigns one task to run each in a throwaway shop before the docs task writes about it.
- Include "code gone, data stays": stored carts, serialized objects, custom fields, rule conditions, document configs that reference plugin classes or keys; call the Store API and the admin once after removal.
- Docs name the version observed ("observed on Shopware 6.7.16.0").

## Example
Wrong: "Uninstall removes the plugin's data" derived from `uninstall()`.
Right: a gate step that installs, splits a cart, uninstalls (both variants), removes the code, calls `GET /store-api/checkout/cart`, and lists what stays.
