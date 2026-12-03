---
id: LRN-0005
type: gotcha
scope: tests-ci
status: accepted
created: 2026-12-03
source: FEAT-0001 (T2, T6)
seen: 1
---
# Know the integration test kernel's config and cart-persistence quirks

## Context
FEAT-0001 integration tests (`tests/Integration/IntegrationTestCase.php`, `tests/ci/seed.php`) ran into: memoized system-config overrides surviving kernel requests (Shopware's `Kernel::handle()` never runs `services_resetter`; any system-config write for the channel clears them); `CartCalculator::calculate()` persisting the cart when rules changed it; `CartService::deleteCart()` saving a new guest context; one context row per (sales channel, customer); `SalesChannelContextService` not public; flow failures (order mails) logged by `FlowExecutor`, never thrown. MnRecommendations LRN-0034 lists related kernel quirks.

## Rule
- Tests clean cart and context rows through the persister/connection by the tokens they created, in `finally`/`tearDown`, and assert that no orphan rows remain.
- Build contexts with `SalesChannelContextFactory::create()`.
- Don't rely on config overrides surviving or being reset between requests: write settings through `SystemConfigService` and restore them.
- A seed that picks a fixture conditionally also exports it (env variable) so tests use exactly that fixture.

## Example
Wrong: overriding config in the memoized store and expecting the next request to see the default again.
Right: write the setting, run the request, restore the old value in `tearDown`.
