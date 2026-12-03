---
id: LRN-0008
type: mistake
scope: planning
status: accepted
created: 2026-12-03
source: FEAT-0001 (T11, RELEASING.md §5 steps 11 and 13)
seen: 1
---
# A release feature isn't closed until the after-publish task has run; owner-run steps get a dated follow-up

## Context
FEAT-0001's plan ended with owner steps (force-push, tags, Packagist, rulesets) and T11 (public CI, tag gate, install from Packagist). The owner tagged 2.0.0 on 2026-11-30 after green CI, but Packagist registration and the rulesets weren't done and T11 never ran; on 2026-12-03 the package didn't exist on Packagist, so the README's `composer require` failed for everyone. The build had stopped after T10, so nobody was prompted. MnRecommendations FEAT-0010 and MnSalesChannelScope FEAT-0001 show the same open tail.

## Rule
- The plan's last task (here T11) is a checklist with one verifiable line per owner step (`curl` Packagist JSON for the version, `gh api .../rulesets`, `git ls-remote`), run right after the owner says "published".
- /build hands over with an explicit "waiting for owner: steps N–M; then run T<last>" line, and the feature stays `in-progress` until that task is done.
- A README install command is checked against the real registry before the release is announced.

## Example
Wrong: tag pushed, feature considered done, Packagist step never confirmed.
Right: T11 runs `curl -sf https://repo.packagist.org/p2/<vendor>/<name>.json` and fails the closing until 2.0.0 is listed.
