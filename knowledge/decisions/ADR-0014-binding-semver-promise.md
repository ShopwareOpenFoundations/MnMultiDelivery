---
id: ADR-0014
status: accepted
scope: global
created: 2026-11-30
source: FEAT-0001
---
# Binding SemVer promise for the public API from 2.0.0; 2.x supported 12 months after 3.0.0

## Context
2.0.0 is the first release installable with Composer (`mnaczenski/multi-delivery`, FEAT-0001). Extension developers and agencies build splitting rules, blockers, address and cost policies and headless checkouts on the public API and need a promise they can rely on. Until 1.4.0 the policy in docs/compatibility.md was a statement of intent, "followed on a best-effort basis" (ADR-0011). Before the freeze, the whole public API was reviewed once (specs/public-stable-release/api-review.md): it narrowed what couldn't be kept stable (constructors of services, separate-order value classes, `mnSingleDelivery`), listed what was relied on but unlisted, and documented the Store API's answer to refused input (silent no-op, owner decision).

## Decision
- From 2.0.0 on, everything listed in docs/compatibility.md only changes incompatibly in a new major version. Anything a major version removes or changes is first marked `@deprecated` (or named as deprecated in compatibility.md) in an earlier minor version, with the replacement named.
- No new methods on public interfaces and no new abstract methods on `AbstractDeliveryPlanRoute` in minor versions; new constructor arguments of events and value classes only as optional trailing ones; constructors of services are internal.
- 2.x receives bug and security fixes for 12 months after 3.0.0 is released. 1.x receives no fixes.
- Best effort applies only to support response times; no warranty (MIT).
- Every change to the public API is named in the changelog; the example plugin's test fails when the example uses a class that isn't marked public or listed.

## Alternatives considered
- Keep best effort (ADR-0011): outsiders can't rely on the API, which is the point of publishing it on Packagist.
- Promise only the PHP interfaces and events, not templates, snippets and data: too narrow for theme and headless users, who depend on block names, page data and Store API fields.
- Support 2.x for 6 or 24 months after 3.0.0: 12 months matches the sibling plugin and is what one maintainer can keep.

## Consequences
- Supersedes ADR-0011; ADR-0005 (public API marker convention) stays and is now binding.
- Every public change needs a compatibility.md and changelog update and, for removals, a deprecation in a minor version first.
- Fixing the behaviour of a public route after 2.0.0 can count as a break; open behaviour questions (api-review.md, *Needs owner approval*) are settled before the 2.0.0 tag.
