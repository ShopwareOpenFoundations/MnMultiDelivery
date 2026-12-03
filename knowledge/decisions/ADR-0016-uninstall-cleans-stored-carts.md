---
id: ADR-0016
status: accepted
scope: global
created: 2026-12-03
source: FEAT-0001 (T9c, owner decision 2026-11-30)
---
# Uninstall strips the plugin's extensions from stored carts with a direct, batched pass

## Context
The plan lives in the cart extension `mnDeliveryPlan` (ADR-0003), serialized into the `cart` table. Once the plugin's code is removed, a stored cart holding it makes `GET /store-api/checkout/cart` and adding items answer 500 (`StructEncoder::encodeExtensions()`, `__PHP_Incomplete_Class`) until the cart is ordered, deleted or expires (T9 evidence). `uninstall()` runs on a container rebuilt without the plugin: no plugin services, core cart services and loggers private; no core hook touches carts at rest.

## Decision
`MnMultiDelivery::uninstall()` (with and without keeping user data) runs `Service\StoredCartCleaner`, built from `Connection` and container parameters only: keyset batches of 100 over `cart`, pre-filtered by payload; removes the plugin's extensions and errors (also incomplete plugin objects recognised by class name), keeps line items, deliveries and foreign extensions; writes with a guarded `UPDATE` on token and `created_at`; skips and logs unreadable rows without tokens; bounded runtime. Deactivation doesn't clean (classes stay loadable; the plan is wanted on re-activation).

## Alternatives considered
- Document only (carts break until they expire): rejected by the owner, it breaks headless shops after a normal uninstall.
- Clean on deactivate: rejected, deactivation doesn't break carts and a `DeactivateContext` doesn't say whether an uninstall follows.
- `CartPersister::save()`: rejected, private on that container, resets the expiry, needs a context.

## Consequences
Uninstall in a large shop can take long inside an admin request (time limit; docs recommend the CLI). Removing the code without uninstalling still breaks stored carts: documented with the remedy (put the code back, uninstall, remove). Shopware's cart storage format is a dependency: a core change to compression or serialization needs a test update (`tests/Unit/Service/StoredCartCleanerTest.php`).
