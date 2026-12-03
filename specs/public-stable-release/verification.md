# Verification: Public stable release 2.0.0 (FEAT-0001), local part

Date: 2026-11-30 (T9). Evidence: `evidence/t9-gate.md` (this task), `evidence/ci-local.md` (T4), `evidence/t2-seed.md`, `evidence/t5-store-api.md`, `evidence/t6-separate-orders.md`, `evidence/t6b-context.md`, `evidence/tooling.md` (T3). Shops: tier-app and throwaway `dockware/shopware:6.7.16.0` containers; static legs in throwaway `php:8.2-cli` containers. Nothing here is the public CI run: R4, R8 (CI part), R10 and R15 are proven only after the owner publishes (T10, T11). The live shop's references are named by category only.

**Open with the owner:** a customer's stored split cart makes the Store API answer 500 once the plugin's code is removed (`evidence/t9-gate.md`, *Stored cart after the plugin is removed*). Not documented or changed yet, by the orchestrator's decision.

| Req | Local result | Evidence |
|---|---|---|
| R1 | **Pending T10 (expected).** `check-terms.py files`: hits only in three `knowledge/decisions/` ADRs (shop-name category), the pre-rewrite lines of `f518859` (one re-touched by T7); docs/system is clean, nothing in this feature's files. `history`/`objects` hits: `f518859`, `e46cf9f` (same ADR line), the local-only side branch, reflogs. Images and video: owner-accepted exception (T3). The rewrite (T10) must bring `files`, `history`, `objects` to 0 | `t9-gate.md` *Term scanner*; `tooling.md` |
| R2 | **Pending T10 (expected).** `idents`: 14 wrong identities = the 7 known old commits (author and committer); every commit of this feature (24 at the check) uses `m.naczenski@shopware.com` | `t9-gate.md` |
| R3 | Pending T10 (`verify-rewrite.py`; tool verified with a positive control and break runs in T3) | `tooling.md` |
| R4 | Pending the owner's publish steps (RELEASING.md section 5, steps 1–9) and T11 | – |
| R5 | `DeliveryPlanRouteTest` (8 tests: state and 7 actions, each with refused inputs) passes in tier-app and in a fresh throwaway shop, APP_ENV dev and test, random order, with the example plugin installed; skip check 0 skips. In CI: after the push | `t5-store-api.md`, `t9-gate.md` |
| R6 | `SeparateOrderPlacementTest` (two countries with their taxes; failure compensation; customer stays logged in) passes in the same runs | `t6-separate-orders.md`, `t6b-context.md`, `t9-gate.md` |
| R7 | README *Known limitations* names every required item; SwagCommercial checked by hand for 2.0.0 (Shopware 6.7.16.0, SwagCommercial 7.16.0: parity test runs and passes, quote and subscription carts not split, integration suite green with Commercial) | `t9-gate.md` *Consistency*, *SwagCommercial check* |
| R8 | Local part green: unit 131 (8 parity skips allowed) and PHPStan without errors on 6.7.14.0 (lowest deps, PHPStan 2.1.0) and 6.7.16.2 (highest), `zend.assertions=1`; integration 21/21 in tier-app and a fresh 6.7.16.0 shop with the example plugin; admin override check; build check; actionlint. One fix made here: a PHPStan error on the lowest leg in `DataPageTest`. No dockware image for 6.7.14.0: its integration run is CI's. The CI part (every job on 6.7.14.0 and the newest 6.7) after the push (T11) | `t9-gate.md`, `ci-local.md` |
| R9 | `api-review.md` covers every compatibility.md section and all 24 public-docblock classes; CHANGELOG 2.0.0 names the review and each change, including the two separate-order robustness fixes; binding promise in compatibility.md; ADR-0011 superseded by ADR-0014 | `api-review.md`, `CHANGELOG.md`, `knowledge/INDEX.md` |
| R10 | Pending: the tag is created by the owner only after green CI (RELEASING.md section 5, step 12; tag-check job verified locally by actionlint) | `ci-local.md` |
| R11 | In a fresh 6.7.16.0 shop, following only the README with the release commit's `git archive` zip (export rules applied, as Packagist users get it): Composer install and `plugin:update` over a copied 1.4.0 install kept settings and order data; activated, configured per sales channel, a cart split on the confirm page through the planner forms with a new address; admin bundle and planner script present. From Packagist: T11 | `t9-gate.md` *README flows* |
| R12 | Data page checked against observed uninstall, once with and once without keeping data (custom field sets, config rows, order and delivery values, addresses, rule condition, delivery note config, public bundles, theme); corrected where the code-derived text was wrong (bundles stay; reinstall resets the settings for all sales channels); `DataPageTest` green | `t9-gate.md` *Uninstall, observed*; `docs/data-and-privacy.md` |
| R13 | SECURITY.md (foundation, no guarantee; Shopware's security reporting form; what to include; what may happen next; supported versions) and CONTRIBUTING.md (setup, tests, test-shop rules, builds, conventions, submitting) | `t9-gate.md` *Consistency* |
| R14 | 2.x: 12 months after 3.0.0, best effort, in README, compatibility.md, CHANGELOG and SECURITY.md | same |
| R15 | Publish steps written (RELEASING.md section 5, steps 1–13, including the security setting and the rulesets after publishing); followed by the owner, confirmed by T11 | `RELEASING.md` |

## After publishing (T11 closing, 2026-12-03)
Checked read-only on 2026-12-03: public CI runs `46446083524` (`main`, green) and `46447583553` (tag `2.0.0`, 9 jobs green: versions, tag check, builds, PHPStan and unit on 6.7.14.0 and 6.7.16.2, integration on 6.7.14.0, 6.7.16.2 and trunk; 21 integration tests per leg, 0 failures, 0 skipped); tag `2.0.0` annotated on `ca7a53d` = remote `main`, created after the `main` run turned green; `git ls-remote origin` equals the local refs (tags `1.0.0`–`1.4.0`, `2.0.0`, no `v*`, no replaced old id). Packagist: `mnaczenski/multi-delivery` not registered; repository rulesets not set. The owner deferred both (RELEASING.md section 5, steps 11 and 13) and closed T11 without the install from Packagist.

| Req | Status | Evidence |
|---|---|---|
| G1: 2.0.0 published on GitHub and Packagist | **partially met** | GitHub: tag `2.0.0` on `ca7a53d`, public repo. Packagist: package `mnaczenski/multi-delivery` doesn't exist (404, 2026-12-03) |
| G2: 3 months after publishing, installs from Packagist with the README; public CI green | not yet measurable (due ~2027-02-28) | CI green today (run 46447583553); the Packagist part is blocked until G1 is complete |
| R1 no live-shop references in files, history, tags | met | `evidence/rewrite.md` step 6/7: `check-terms.py files/history/objects` 0 hits on the rewritten repo; remote refs equal local refs (ls-remote vs show-ref, 2026-12-03). Images/video: owner-accepted exception (PRD decision log). T11's re-check before tagging isn't recorded |
| R2 all identities `m.naczenski@shopware.com` | met | `rewrite.md`: `idents` 40 commits/tags, 0 wrong; `2.0.0` tagger checked 2026-12-03 |
| R3 content kept apart from removed references | met | `rewrite.md`: `verify-rewrite.py` PASS, 38 commits, positive control + break run |
| R4 public repo holds only cleaned history, tags 1.0.0–1.4.0 | met | `git ls-remote origin` 2026-12-03: tags `1.0.0`–`1.4.0`, `2.0.0`, no `v*`, ids equal local, 0 replaced old ids; old workflow runs deleted |
| R5 Store API integration tests in CI | met | run 46447583553 JUnit: `DeliveryPlanRouteTest` 8 cases green on 6.7.14.0 and 6.7.16.2; local table above, R5, `evidence/t5-store-api.md` |
| R6 separate orders integration tests in CI | met | same run: `SeparateOrderPlacementTest` 5 cases green; `evidence/t6-separate-orders.md`, `t6b-context.md` |
| R7 known limitations in README | met | local table above, R7; SwagCommercial 7.16.0 checked by hand (`t9-gate.md`) |
| R8 full suite on 6.7.14 and newest 6.7 in public CI | met | run 46447583553: static and integration jobs on 6.7.14.0 and 6.7.16.2, skip checks green, example plugin installed |
| R9 API review, changes in changelog, binding promise, ADR-0011 superseded | met | `api-review.md`, CHANGELOG 2.0.0, ADR-0014, `knowledge/INDEX.md` |
| R10 tag only after R1–R9 and green CI | met | `main` run 46446083524 green ~15:08:57Z, tag created 15:12:13Z on the same commit; tag run green incl. tag-check job |
| R11 README covers install etc.; works from README alone | **partially met** | README content and flow verified locally with a git-archive zip as Composer artifact (local table above, R11, `t9-gate.md`). The AC's final check (install from Packagist, T11) is impossible: package not on Packagist |
| R12 data page complete and matches observed uninstall | met | local table above, R12 (observed with/without keeping data), `evidence/t9c-carts.md` |
| R13 SECURITY.md, CONTRIBUTING.md | met | local table above, R13 |
| R14 12-month 2.x support stated | met | README, compatibility.md, CHANGELOG, SECURITY.md |
| R15 publish steps written and followed | **partially met** | RELEASING §5 steps 1–10 and 12 followed (force-push, old tags deleted, 1.3.0 tagged, old runs deleted, 2.0.0 tagged after green CI). Step 11 (Packagist) not done → AC "the Packagist package exists" fails; step 13 (rulesets) not done |

**Counts (R1–R15):** met 13, partially met 2 (R11, R15), not met 0. Goals: G1 partially met, G2 not yet measurable.

Open owner steps: RELEASING.md section 5 step 11 (Packagist submit and GitHub hook), step 13 (rulesets); then the README install from Packagist in a throwaway shop (R11 final, R15 Packagist part).
