---
id: ADR-0015
status: accepted
scope: global
created: 2026-11-30
source: FEAT-0001 (Open question 1)
---
# Committed builds until release zips exist; CI checks a recorded source hash

## Context
ADR-0007 decided to move the built storefront JS and administration assets out of git and build them into a release zip with `shopware-cli extension zip`; that was never implemented, and 2.0.0 attaches no zip (PRD non-goal). From 2.0.0 the plugin is installed with Composer. Without committed builds, a Composer install has no Deliveries tab, no rule-condition component and no planner JS unless the merchant builds with Node, and the switch from a copied 1.x install would lose working assets. ADR-0007's reason was drift: nothing checked that the committed builds match the sources.

## Decision
- Keep the builds (`src/Resources/app/storefront/dist`, `src/Resources/public/administration`) in git for 2.x; rebuild them once for 2.0.0.
- `tests/ci/check-builds.php` computes a SHA-256 over the sorted source files of `src/Resources/app/administration/src` and `src/Resources/app/storefront/src` (path and content) and compares it with `src/Resources/app/build-sources.sha256`; `--write` records it after a rebuild. CI fails when sources changed without a recorded rebuild, or when a build output is missing.
- The "no builds in git" part of ADR-0007 waits until release zips exist.

## Alternatives considered
- Remove the builds now (ADR-0007, as the sibling plugin did): Composer users build with Node; rejected because a merchant's Composer install would silently lack the admin tab and planner JS, and no zip fills the gap.
- A CI job that rebuilds and byte-compares the builds: admin builds aren't reproducible across toolchain versions; the source hash catches the real failure (a forgotten rebuild).

## Consequences
- A Composer install works without Node; the README says the builds ship with the package.
- Contributors rebuild and run `check-builds.php --write` after changing JS sources (CONTRIBUTING).
- The hash proves that a rebuild was recorded, not that the committed output came from that source; the rebuild itself stays a manual step.
- ADR-0007 stays accepted for the release-zip part; its "no builds in git" decision is postponed.
