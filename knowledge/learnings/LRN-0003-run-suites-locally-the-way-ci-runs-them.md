---
id: LRN-0003
type: gotcha
scope: tests-ci
status: accepted
created: 2026-12-03
source: FEAT-0001 (T4, T5, T9)
seen: 1
---
# Run the suites locally the way CI runs them: CI's plugin set, the lowest core and the lowest PHPStan leg

## Context
FEAT-0001: an integration test asserting the exact list of splitting rules passed in tier-app and failed in CI, where the example plugin adds an always-offered rule (T5). A new test file from T8 passed PHPStan on 6.7.16 and failed on CI's lowest leg (Shopware 6.7.14.0, PHPStan 2.1.0) because core's generic types differ there (T9). Doing both locally before the push made the first public CI run green (run 46446083524).

## Rule
- Integration runs before a push use CI's plugin set (`examples/MnMultiDeliveryExample` installed and active).
- Assertions on extensible registries (strategies, blockers, policies) check containment, never an exact list.
- After adding or changing any PHP test or source file, run PHPStan on the lowest leg (6.7.14.0 with PHPStan 2.1.0) as well as the highest.
- Content hashes checked in CI are computed over `git ls-files` content with normalised paths, never the local disk.

## Example
Wrong: `assertSame(['country', 'warehouse'], $strategies)`.
Right: `assertContains('country', $strategies)` and a run with the example plugin active.
