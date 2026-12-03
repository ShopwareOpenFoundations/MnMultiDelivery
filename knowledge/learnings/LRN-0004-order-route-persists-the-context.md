---
id: LRN-0004
type: gotcha
scope: separate-orders
status: accepted
created: 2026-12-03
source: FEAT-0001 (T6, T6b)
seen: 1
---
# Shopware persists every context handed to the order route; a secondary context carrying the customer moves the customer's session

## Context
`CartOrderEventSubscriber` saves the context of every placed order. The context persister keeps one row per (sales channel, customer) and upserts the token, so placing a separate order with a secondary context that carries the customer moved the customer's row to that random token. When every delivery was a separate order, or placing failed, the customer's own token resolved to an empty context: logged out, redirected to register (FEAT-0001 T6, fixed in T6b, `src/SeparateOrder/SeparateOrderContextFactory.php`).

## Rule
- Any code that places orders or recalculates carts with a context other than the shopper's snapshots the shopper's stored context first and restores it afterwards.
- Success path: re-apply only the intended delta (what core's own order does); failure path: restore the exact snapshot. Restore code on paths with placed orders or a rethrown exception has its own try/catch with logging and unit tests for both paths.
- Test "still logged in" by comparing customer and selection from `GET /store-api/context`, not by status code: a logged-out token still answers 200 with a guest context.
- An "everything separate" test needs two delivery groups abroad: one group gives one delivery and is never split.

## Example
Wrong: `$route->order($cart, $secondaryContext, $data)` and nothing else.
Right: `$stored = $factory->stored($context)` before placing; `$factory->restore(...)` on both paths; integration test asserts the customer id behind the original token.
