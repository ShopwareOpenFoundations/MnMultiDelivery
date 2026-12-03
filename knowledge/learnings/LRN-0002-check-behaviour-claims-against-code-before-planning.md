---
id: LRN-0002
type: mistake
scope: planning
status: accepted
created: 2026-12-03
source: FEAT-0001 (T2, T7, T8)
seen: 1
---
# Check every behaviour claim against code or a test before it goes into the plan or a public doc

## Context
FEAT-0001's architecture and docs stated behaviour nobody had checked: the 403 error code of the Store API (wrong; copied into `docs/compatibility.md`), that `move` refuses over-quantities (the code caps them), that `remove-group` with a foreign id "has no effect" (it cleared stored settings; found by T7, escalated as P1 and fixed before 2.0.0), and why memoized config survives in integration tests. Each cost a task rework or an escalation. Similar: MnRecommendations LRN-0044, LRN-0029.

## Rule
- In architecture.md, every statement about an error code, a refusal, a "no effect" or a side effect carries `[verified: <file:line>]` or `[verified: <test>]`; unverified ones are marked `[assumption]` and the first task touching them confirms them.
- Before a binding API promise, every documented refusal gets a test asserting it (here: one refused input per Store API action).
- Docs copy error codes from a test assertion, not from the plan.

## Example
Wrong: architecture says "no customer → 403 CHECKOUT__CUSTOMER_NOT_LOGGED_IN"; docs repeat it.
Right: T2 asserts the code in `DeliveryPlanRouteTest`; docs quote the asserted value.
