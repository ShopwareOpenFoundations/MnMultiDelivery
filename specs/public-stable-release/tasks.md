# Tasks: Public stable release 2.0.0

> Published with the repository: name the live shop's references **only by category**, never the terms, in this file, in commit messages, evidence and handoffs. Agents never push, never tag, never add, remove or change remotes.

Shared rules for every task that touches tier-app: take the shop lock (`docker exec tier-app mkdir /tmp/mn-shop-lock`; if it exists, wait: MnRecommendations work uses the same lock; release with `rmdir` only if you took it); one integration run at a time; sync the plugin into `custom/plugins/MnMultiDelivery` (it replaces the installed 1.3.0; `plugin:refresh`, `plugin:update MnMultiDelivery`), delete the compiled container after service changes, build the administration only with `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1`; tests own their data and clean up; raw evidence on the host in `specs/public-stable-release/evidence/`, copy, verify, then clean. No PHP on the host: PHP runs in tier-app or in throwaway containers (Open question 2: one at a time, no published ports, removed by the task). Never print a term; scanner output is category, location and line only.

Agent sizing: one implementer per task. A reviewer only where the risk justifies it: T3 (term leaks, verifier correctness), T4 (first public CI run), T5 and T6 (tests writing real data, release gate), T7 (public API promise), T10 (history rewrite). No reviewer for T1, T2, T8, T9, T11 (small, or checked by the tasks after them; the orchestrator reads the diff).

Owner answers needed before start (architecture.md, Open questions): 8, 11 (T1); 6 (T3); 1, 2 (T4); 4 is a checkpoint inside T7 and blocks T5; 1, 3, 12 (T8); 2, 3 (T9); 5, 7 (T10); 9, 10 are publish-step details (T3 writes them as decided).

| ID | Title | Depends on | Requirements | Status |
|---|---|---|---|---|
| T1 | Foundation: git identity, package metadata, version 2.0.0, example, export rules, changelog stub | owner OQ 8, 11 | R2, R8, R11 | done |
| T2 | Integration-test foundation: idempotent seed, Store API and order helpers | – | R5, R6 | done |
| T3 | Release tooling: term list, scanner, rewrite verifier, binary check, RELEASING.md | owner OQ 6 | R1, R2, R3, R4, R10, R15 | done |
| T4 | CI for the public repository and builds in sync | T1, owner OQ 1, 2 | R8, R10, R11 | done |
| T5 | Store API integration tests | T2, T7 | R5 | done |
| T6 | Separate-order placement integration tests | T2 | R6 | done |
| T6b | Separate orders keep the customer logged in (persisted context restored) | T6, owner decision | R6 | done |
| T7 | Public API review and the 2.0.0 promise | T1 | R9, R14 | done |
| T8 | Docs for outsiders: README, data page, SECURITY, CONTRIBUTING | T1, T7, owner OQ 1, 3, 12 | R7, R11, R12, R13, R14 | done |
| T9 | Local release gate, consistency, docs/system and CLAUDE.md | T1–T8, T6b, owner OQ 2, 3 | R1 (files), R5–R9, R11–R14 (local part) | done (stored-cart issue → T9c) |
| T9c | Uninstall removes the plugin's extensions from stored carts | T9, owner decision | R12 | done |
| T10 | History rewrite, verification, swap | T9, T9c, owner OQ 5, 7 | R1, R2, R3, R4 (local refs) | done |
| T11 | After the owner's force-push: public CI, tag gate, install from Packagist | T10 + owner publish steps | R1 (re-check), R4, R8, R10, R11, R15 | done (public CI green, tag 2.0.0 run 46447583553; Packagist and protection rules deferred by the owner) |

Waves: **W1** T1, T2, T3 (T2 holds the shop lock for its runs) · **W2** T4 (after T1; shop lock for the rebuild), T6, T7 · **W3** T5, T8 · **W4** T9 (exclusive shop slot) · **W5** T10 (exclusive repository: no other agent working) · **W6** T11 (owner pushes first).

Cross-task conventions: **package name, version and repository URLs** owned by T1, verified by T9 (no stale `mn/multi-delivery` outside the old changelog entries, specs and knowledge history). **Seed variable names** (`MN_MULTI_DELIVERY_SALES_CHANNEL_ID`, `_CUSTOMER_ID`, `_PRODUCT_ID`, `_ABROAD_ADDRESS_ID`, `_PAYMENT_METHOD_ID`) fixed in architecture.md, produced by T2, used by T4 (workflow), T5, T6. **Tag naming** (`1.0.0` style) owned by T3 (RELEASING.md), used by T4 (trigger, tag check) and T10. **CI and supported-range wording** ("Shopware 6.7.14 and newer 6.7 releases; CI on 6.7.14.0 and the newest released 6.7, resolved on every run; trunk as an early warning") fixed in architecture.md, built by T4, written by T7 (compatibility.md) and T8 (README); T9 verifies they agree. **12-month 2.x support sentence** owned by T7, repeated by T8. **Store API refusal semantics** decided in T7 (Open question 4), documented in the schema by T7, tested by T5. **README "Extending" changes** handed from T7 to T8.

## T1: Foundation: git identity, package metadata, version 2.0.0, example, export rules, changelog stub
- Goal: Every shared hotspot change made once before the parallel tasks, and no further commit with the machine address.
- Owns files: `.git/config` (`user.email`, `user.name` only, repository-local); `composer.json` (all but `require-dev`); `examples/MnMultiDeliveryExample/composer.json`; `.gitattributes` (new); `CHANGELOG.md` (only the new `## 2.0.0` heading with a placeholder line).
- Depends on: owner answers to Open questions 8 (export rules) and 11 (authors, example name).
- Requirements: R2 (identity), R8 (example installable in CI), R11 (installable package metadata).
- Done when:
  - `git config --local user.email` is `m.naczenski@shopware.com` and `user.name` `Moritz Naczenski`; every commit since `f518859` (incl. the planning commit) has that author and committer email; if not, the handoff lists the commits for T10's mailmap.
  - `composer.json`: `name` `mnaczenski/multi-delivery`, `version` `2.0.0`, `authors` as decided, `homepage`, `support.issues`, `support.source`, `support.security` pointing to `https://github.com/ShopwareCommunityProjects/MnMultiDelivery`; nothing else changed (diff reviewed).
  - Example: name as decided, `require` `mnaczenski/multi-delivery ^2.0` and `shopware/core ~6.7.14`.
  - `.gitattributes` export rules as decided; `git archive HEAD | tar -t` shows the excluded paths missing and `src/`, built assets, `composer.json`, `README.md`, `LICENSE`, `CHANGELOG.md` present.
  - `composer validate --strict --no-check-lock --no-check-version` passes for both `composer.json` files in a throwaway `composer:2` container (files piped in, not mounted from the scratch dir).
  - Handoff: list of every remaining `mn/multi-delivery` occurrence (README, compatibility.md, docs/system, CLAUDE.md, CI) for T7, T8, T9.

## T2: Integration-test foundation: idempotent seed, Store API and order helpers
- Goal: T5 and T6 can write tests that run identically in tier-app and in a fresh CI shop, depending only on seeded data.
- Owns files: `tests/ci/seed.php`; `tests/Integration/IntegrationTestCase.php`; `specs/public-stable-release/evidence/t2-seed.md`.
- Depends on: none (shop lock for runs).
- Requirements: R5, R6 (foundation).
- Done when:
  - The seed is idempotent and, in the first storefront sales channel, ensures: the abroad country (preference list `AT`, `NL`, `FR`, `BE`, first active one other than the home country) assigned; own tax `MD CI standard` with a tax rule for the abroad country at a different rate, used by the seeded products; an active offline payment method (invoice, else prepayment) and an active shipping method valid for both countries assigned; a third customer address in the abroad country. It prints the five variables named in architecture.md and exits non-zero with a message when a fixture can't be created.
  - In tier-app the seed runs twice: same variable values, no error, no duplicate rows (row counts recorded in the evidence).
  - Additionally the seed runs in a fresh throwaway `dockware/shopware:6.7.16.0` shop with the plugin installed (stands in for the CI shop; Open question 2) and prints all five variables.
  - `IntegrationTestCase` has `env()`, `storeApi()`, `loggedInToken()`, `setSetting()` (persisted, restored in tearDown), order cleanup in tearDown; docblock updated. Whether a second kernel request drops the memoized `configure()` override is checked and recorded; helpers documented accordingly.
  - A throwaway local check (not committed) proves `storeApi()` returns 403 without a context token and 200 with `loggedInToken()` for `GET /store-api/checkout/multi-delivery`.
  - Existing unit tests, PHPStan (tier-app) and the 7 integration tests pass in tier-app.

## T3: Release tooling: term list, scanner, rewrite verifier, binary check, RELEASING.md
- Goal: R1–R4 checkable without ever writing a term into the repository; the owner's force-push publish steps and the tag gate written down.
- Owns files: `RELEASING.md` (new); `tests/release/check-terms.py` (new, from the sibling); `tests/release/verify-rewrite.py` (new, adapted); `specs/public-stable-release/evidence/tooling.md`; outside the repository: the per-repository term list and key (Open question 6, 0700/0600).
- Depends on: owner answer to Open question 6.
- Requirements: R1, R2, R3, R4, R10, R15.
- Done when:
  - Term list created as decided and reviewed against this repository (history of `main`, the side branch, docs, images metadata) for terms the shared list lacks; additions only by category in the evidence; `RELEASING.md` table generated with `check-terms.py table` (category, length, HMAC; no plaintext).
  - `check-terms.py` copied; only the default term location and the feature id changed; all sibling refusals still work (term file inside a work tree, readable by others, empty list, table mismatch).
  - `verify-rewrite.py` adapted: old side = single-branch clone of `main` + tags; tag-name mapping `v<x>` → `<x>`; annotated tags compared (message, tagger name/date, email, mapped target), lightweight stay lightweight; allowed changed paths `specs/`, `knowledge/`, `docs/system/`, `CLAUDE.md`, `README.md`; positive control described by property and picked at run time.
  - Binary check: every image in `docs/images/` viewed and frames of the demo video sampled (throwaway ffmpeg container, frames in the scratch area, deleted after); result by category in the evidence; a hit stops for an owner decision.
  - `RELEASING.md`: gate table R1–R10 with commands; term list and limits; rewrite procedure as in architecture.md (backup, single-branch clone, contextual rules per affected line before the bare rule, grammar scan of rewritten lines, positive control, tag rename, verification, swap without remote, identity re-set, rollback); the manual SwagCommercial check; the owner's publish steps 1–12 as in architecture.md (remote unchanged check, `--force-with-lease` with the full old id, old tag deletion, 1.3.0 creation, `ls-remote` check, old run deletion, Packagist, R10 gate, 2.0.0).
  - Evidence: `inventory` on the current repository reproduces the known categories (7 files at HEAD, one commit's added lines, 7 commit identities, the side branch, reflogs) and nothing unexpected; break runs: a planted term in a scratch clone fails `files`, `history`, `objects`; a wrong email fails `idents` (commit and tagger); a tampered blob and a wrongly renamed tag fail `verify-rewrite.py`; refusals shown.
  - A trial run of filter-repo + `verify-rewrite.py` on a scratch single-branch clone with a neutral run-time token and the tag rename passes (positive control against the real tool), and fails with one extra rule (break run). Scratch clones removed.
  - `check-terms.py files` reports 0 hits in `RELEASING.md`, `tests/release/` and `specs/public-stable-release/**`.

## T4: CI for the public repository and builds in sync
- Goal: A workflow that, on the public repository, runs every R8 job on 6.7.14.0 and the newest released 6.7, can't be green without having tested, checks tags, and committed builds that provably match their sources.
- Owns files: `.github/workflows/tests.yml`; `tests/ci/resolve-shopware-versions.py` (new); `tests/ci/check-skips.php` (new); `tests/ci/check-builds.php` (new); `src/Resources/app/build-sources.sha256` (new); `src/Resources/app/storefront/dist/**`; `src/Resources/public/administration/**`; `composer.json` (`require-dev` only); unit tests under `tests/Unit/**` that fail with `zend.assertions=1`, except `tests/Unit/Example/ExamplePluginTest.php` (T7: hand over); `specs/public-stable-release/evidence/ci-local.md`.
- Depends on: T1 (composer.json, example name); owner answers to Open questions 1 (builds) and 2 (throwaway containers). Shop lock for the rebuild.
- Requirements: R8, R10, R11 (working assets).
- Done when:
  - `versions` job resolves the newest stable `v6.7.*` and fails on any error or empty result; `static` (lowest asserts `6.7.14.*`, highest asserts the resolved newest) and `integration` (resolved versions + `trunk` with `continue-on-error`) use it; names show the version.
  - `static`: PHPStan, unit tests with JUnit, `check-skips.php` allowing only `WarehouseStrategyParityTest::*`, `--min-tests` floor. `integration`: version assertion, example plugin installed and activated, admin override check, seed (T2's variables into `$GITHUB_ENV`), integration suite with JUnit, skip check with no allowed skips and a floor, JUnit artifact. `builds` job runs `check-builds.php`. `tag-check` on tags. Trigger `[0-9]+.[0-9]+.[0-9]+`, `permissions: contents: read`, every action pinned by SHA with the release in a comment, nested floating calls noted.
  - Builds rebuilt once in tier-app (lock; extension-only admin build; storefront build), committed with the recorded hash; `check-builds.php` passes, and fails after a one-byte change to a source file (break run, reverted).
  - Throwaway `php:8.2-cli` + `composer:2`: `--prefer-lowest` installs `shopware/core 6.7.14.*` and PHPStan reports 0 errors (raise `phpstan/phpstan` to the first version that does); highest installs the newest 6.7; unit tests pass on both with `zend.assertions=1` (fixes in the tests, not an ini pin).
  - `actionlint` (container) clean; the resolver run on the host prints `v6.7.14.0` and the current newest and fails with an unreachable URL; `check-skips.php` fails on a JUnit fixture with an unexpected skip and passes with only allowed skips (fixtures in the scratch area).
  - Handoff to T7/T8: CI wording as built (must equal the convention), any unit test changed.

## T5: Store API integration tests
- Goal: The Store API (planner state and every planner action) is covered in CI, each with the documented response and a refused input.
- Owns files: `tests/Integration/StoreApi/DeliveryPlanRouteTest.php` (new); a schema-check helper under `tests/Integration/StoreApi/` if needed; `specs/public-stable-release/evidence/t5-store-api.md`.
- Depends on: T2 (helpers, seed), T7 (refusal semantics and schema descriptions, Open question 4).
- Requirements: R5.
- Done when:
  - 8 tests (GET state, `toggle`, `strategy`, `group`, `add-group`, `remove-group`, `move`, `reset`), each through `storeApi()` with a logged-in seed customer and the seed product, each asserting the documented response (GET: every `required` property of `MnMultiDelivery.json` with its type; actions: deliveries carry `extensions.mnDeliveryGroup.groupId` and the documented effect) and at least one refused input with the outcome T7 documented; the 403 without a customer once.
  - Every setting the tests rely on is set with `setSetting()` (none taken from the shop); no dependency on tier-app's catalogue, domains or languages.
  - Break runs recorded: with one action's `match` arm changed to a no-op (scratch edit, reverted) its test fails; with a required schema property renamed (scratch) the GET test fails.
  - Full integration suite passes in tier-app (lock) with no skips; the seed's carts and contexts are cleaned up.

## T6: Separate-order placement integration tests
- Goal: Separate orders are proven for real: two countries with correct taxes, and failure compensation.
- Owns files: `tests/Integration/SeparateOrder/SeparateOrderPlacementTest.php` (new); `specs/public-stable-release/evidence/t6-separate-orders.md`.
- Depends on: T2.
- Requirements: R6.
- Done when:
  - Two-country test as in architecture.md: one order per country, home and abroad tax rates as seeded, link custom field on both, `SeparateOrdersPlacedEvent` once with the main order last, response = main order.
  - Failure test: a listener throws on the main cart's conversion; the route rethrows; the separate order is `cancelled` and its payment transaction `cancelled`; no main order exists.
  - Settings via `setSetting()`; all orders the tests create are deleted in tearDown; order counts of the test customer before and after recorded in the evidence (equal).
  - If order mails or flows throw in the shop, handled as in architecture.md and documented.
  - Break runs recorded: compensation call removed (scratch edit, reverted) fails the failure test; abroad tax rule removed (scratch data, restored) fails the tax assertion.
  - Full integration suite passes in tier-app (lock), no skips; `docs/compatibility.md` note on separate-order context keys handed to T7.

## T7: Public API review and the 2.0.0 promise
- Goal: One recorded review of the whole public API before the freeze, the binding promise and support period, and the 2.0.0 changelog naming every change.
- Owns files: `specs/public-stable-release/api-review.md` (new); `docs/compatibility.md`; `CHANGELOG.md` (the `## 2.0.0` content); `knowledge/decisions/ADR-0005…`, `ADR-0007…`, `ADR-0011…`, new `ADR-0014…`, new `ADR-0015…` (if Open question 1 is accepted); `knowledge/INDEX.md`; public-docblock classes under `src/` the review changes; `src/Resources/Schema/StoreApi/**`; `examples/MnMultiDeliveryExample/**` (not its `composer.json`); `tests/Unit/Example/ExamplePluginTest.php`.
- Depends on: T1 (changelog stub, example name). Checkpoint: Open question 4.
- Requirements: R9, R14.
- Done when:
  - `api-review.md` has one row per item of every compatibility.md section and per public-docblock class (cross-checked with `grep -rl "Public API: stable" src`), verdict and reason; the known topics from docs/system/modules/extension-surface.md are each answered.
  - Breaking proposals listed and applied only after owner approval; doc-only changes applied; Store API refusal semantics decided and written into the schema descriptions (handoff to T5).
  - compatibility.md: binding promise, deprecation rule, 1.x unsupported, 12-month 2.x period, best effort only for response times, supported range and CI wording per convention, package name, separate-order context keys covered (after T6, else "covered by T6's test" added by T9).
  - ADR-0011 `superseded by ADR-0014`; ADR-0014 written; ADR-0015 and the ADR-0007 note if Open question 1 is accepted; ADR-0005 points to ADR-0014; INDEX updated. No term written in any knowledge file touched (lines with a term that are edited anyway get generic wording).
  - CHANGELOG `## 2.0.0`: rename and switch, review and every change (or "no public API changed" explicitly), promise, support period, range, CI, new tests, upgrade note; earlier entries untouched.
  - Unit tests incl. `ExamplePluginTest` and PHPStan pass (tier-app or throwaway); if the example changed, it installs and activates in tier-app (lock). Handoff to T8: README "Extending" changes.

## T8: Docs for outsiders: README, data page, SECURITY, CONTRIBUTING
- Goal: Someone outside can install, update, configure, uninstall, contribute and report vulnerabilities from the repository alone, and knows what data the plugin keeps.
- Owns files: `README.md`; `docs/data-and-privacy.md` (new); `SECURITY.md` (new); `CONTRIBUTING.md` (new); `tests/Unit/Docs/DataPageTest.php` (new).
- Depends on: T1 (name, URLs), T7 (promise wording, Extending changes); owner answers to Open questions 1 (builds), 3 (Commercial wording), 12 (security contact).
- Requirements: R7, R11, R12, R13, R14.
- Done when:
  - README covers every R11 topic as in architecture.md (Composer install, activation, update, switch from a copied install, uninstall, configuration, supported range, support promise, versioning promise with link, 12-month period) and R7's known limitations (storefront controller, planner JS, admin Deliveries tab, warehouse rule untested; Commercial checked by hand with version; verified on the supported versions only) next to the existing ones; Extending updated per T7; Development rewritten; no release-zip path; generic shop only.
  - Data page lists every item in architecture.md with purpose, retention, consent, and uninstall with/without keeping data (marked "derived from code" until T9 observes it).
  - `DataPageTest` (setting keys from `config.xml`, custom field names, cart extension constants), one case per noun, break run documented in the PR/handoff.
  - SECURITY.md and CONTRIBUTING.md contain the R13 items; nothing about the owner's machine or the live shop.
  - Unit tests and PHPStan pass; `check-terms.py files` (T3) reports no hit in the five files.

## T9: Local release gate, consistency, docs/system and CLAUDE.md
- Goal: Everything provable before the push is proven on the final content, with evidence; project docs match the release.
- Owns files: `specs/public-stable-release/verification.md` (new); `specs/public-stable-release/evidence/**` (except files of T2–T6); `CLAUDE.md`; `docs/system/**`; after T7/T8, corrections that the checks require in `README.md`, `docs/compatibility.md`, `docs/data-and-privacy.md`, `SECURITY.md`, `CONTRIBUTING.md`.
- Depends on: T1–T8; owner answers to Open questions 2, 3. Exclusive tier-app slot (lock held for the shop part).
- Requirements: local part of R1, R5–R9, R11–R14.
- Done when:
  - tier-app (6.7.16.0, 2.0.0 synced, example installed): unit, PHPStan, admin override check, `check-builds.php`, seed, full integration suite (default and random order), no unexpected skips; counts recorded.
  - Fresh throwaway `dockware/shopware:6.7.16.0`: seed + full integration suite pass (stands in for the CI shop); then, following only the README: Composer install from a local VCS copy of the release commit aliased to 2.0.0, activate, configure, split a cart on the confirm page, admin bundle and storefront JS present (R11); a copied 1.4.0 install (from `git archive` of the 1.4.0 commit) switched to Composer 2.0.0 per README keeps settings and order data; uninstall once without and once with keep-user-data, observed custom field sets, config rows, order custom-field values and addresses compared with the data page, page corrected to "observed" (R12); container removed.
  - SwagCommercial check per Open question 3 (parity test + quote/subscription cart), or the README wording the owner chose.
  - Consistency: package name and URLs everywhere; tag naming in RELEASING.md and workflow; supported range and CI wording in README, compatibility.md, CHANGELOG, `tests.yml`; 12-month period in README and compatibility.md; each R7 limitation, R11 topic and R13 item present (checklist in verification.md); `api-review.md` covers every public item.
  - docs/system corrections from architecture.md applied; CLAUDE.md Commands (tests, seed variables, CI matrix, builds and hash, release tools) and the convention "never write the live shop's references; check with `tests/release/check-terms.py`".
  - `check-terms.py files` finds only the known pre-rewrite lines (7 files from `f518859`, no new file, nothing in this feature's files); `inventory` saved for T10 (categories only).
  - Handoffs added by the orchestrator from the T4 and T7 reviews: raise the integration `--min-tests` floor in `.github/workflows/tests.yml` to the final count once T5/T6/T6b landed (21 after T6b) and fix its comment; run `php tests/ci/check-builds.php` in the final gate (any change under `src/Resources/app/{administration,storefront}/src` needs a rebuild and `--write`); run the seed and the full integration suite with `APP_ENV=test` and the example plugin active in a throwaway shop on the lowest supported version 6.7.14.0, or record why no image exists; update compatibility.md's separate-order context-keys row after T6 and the docs/system descriptions of `remove-group` (P1, api-review.md part F). From T8: fix the Store API 403 code in compatibility.md (`FRAMEWORK__ROUTING_CUSTOMER_NOT_LOGGED_IN`, per T2); observe uninstall with and without keeping data in a shop and remove the "derived from the code" note in docs/data-and-privacy.md; check whether a stored cart with the plugin's serialized extensions still loads after the plugin is removed from disk (report to the orchestrator if not — possible bug, owner decision); fill the README's "SwagCommercial … Last checked" line from the Commercial check or keep the fallback; the stale-name check allows `mn/multi-delivery` in the README's switch step and the CHANGELOG upgrade note; security channel: Shopware's security reporting form (owner 2026-11-30) — update SECURITY.md to MnRecommendations' final SECURITY.md text (owner: "a foundation rather than a project-ready solution; they can report, but not guaranteed" — no guaranteed assessment, answer, fix or timeline; best effort), and align README/compatibility.md security-fix wording to best effort and RELEASING.md §5 step 2 (private vulnerability reporting not used). Add a last owner step to RELEASING.md §5 (T9 may edit RELEASING.md §5 for these two points): after 2.0.0 is published and CI is green, create rulesets — `main`: block force pushes, restrict deletions, no required reviews; tags matching `[0-9]*.[0-9]*.[0-9]*`: restrict deletions and updates — only after the rewrite's force-push and old-tag deletion; read-only `gh api repos/ShopwareCommunityProjects/MnMultiDelivery/rulesets` to verify; same wording as MnRecommendations' RELEASING.md §4. From the T6b review: add CHANGELOG 2.0.0 "Fixed" lines for the two robustness fixes in SeparateOrderCartOrderRoute (a failing main-cart discard or cart delete no longer cancels placed orders); add the separate-order row to compatibility.md's "Known dependencies on Shopware internals" (persister one row per customer+channel, save() moves it; CartOrderEventSubscriber saves each order's context); correct docs/system/modules/separate-orders.md ("not persisted"). From the T5 review: the Store API 403 code also in the schema GET description (`paths/multi-delivery.json`) and api-review.md part D; `mnDeliveryGroup` is only on deliveries of a split cart (two or more deliveries) — fix "each delivery carries" in every 200 description of `paths/multi-delivery.json`, compatibility.md (:73, :86), README.md (Store API behaviour and Extending), data-and-privacy.md (:22); document in `MnMultiDelivery.json` and compatibility.md that empty maps serialise as `[]` (T5 observed `plan.groups`, `plan.adjustments`, `plan.assignments`, `plan.assignments.<line item id>`; possibly also `groupNumbers`, `plan.adjustments.<rule>.<item>`, `separateOrders.orders[].lineItems`).

## T10: History rewrite, verification, swap
- Goal: `main` and its tags are free of the live shop's references and the machine address, identical otherwise, tags renamed, with a restorable backup.
- Owns files: the repository's `.git` (exclusively; no other agent in the repository); outside the repository: backup folder, rules, mailmap, scratch clones; after the swap `specs/public-stable-release/evidence/rewrite.md` (new commit).
- Depends on: T9; owner answers to Open questions 5 (side branch), 7 (tags). Working tree clean, every task committed.
- Requirements: R1, R2, R3, R4 (local refs).
- Done when:
  - Backup verified (bundle verify, directory copy HEAD/counts/fsck, old refs recorded incl. full `main` id for the force-with-lease) before anything else.
  - Rules cover every `inventory` hit with a contextual rule per affected line before the bare rule; rewritten lines scanned for ungrammatical results; mailmap maps the machine address only.
  - Positive control (run-time token by property) passes and its break run fails, on scratch clones.
  - On a single-branch `--no-local` clone: filter-repo with rules, mailmap and `--tag-rename v:`; `check-terms.py files|history|objects` 0 hits; `idents` all `m.naczenski@shopware.com` (commits and taggers); `verify-rewrite.py` PASS (commit count of `main` unchanged, content equal apart from listed replacements, tags `1.0.0 1.1.0 1.2.0 1.4.0` on mapped commits, no changed path outside the allowed set); `git fsck --full` clean.
  - Swap in place; no remote, no side branch, no `refs/original`, reflogs expired; scanners repeated with the same result; repository-local identity set again.
  - `evidence/rewrite.md` (categories only): counts, old and new ids, mapping of the five release commits (incl. the 1.3.0 commit for the owner's tag), scanner/verifier summaries, changed lines per category; committed; scanners still pass.

## T11: After the owner's force-push: public CI, tag gate, install from Packagist
- Goal: Close R4, R8, R10, R11 and R15 on the public repository; agents only read CI and prepare fix commits locally.
- Owns files: `specs/public-stable-release/verification.md` (append); any file a CI fix requires (each fix a normal local commit scoped to the failing job, handed to the owner); `RELEASING.md` corrections if a publish step was wrong.
- Depends on: T10 and the owner's publish steps up to the push of `main` and the 1.x tags.
- Requirements: R1 (re-check before the tag), R4, R8, R10, R11, R15.
- Done when:
  - `git ls-remote origin` equals the local refs: `main`, `1.0.0`–`1.4.0`, no `v*`, no old id (R4).
  - CI run for the release commit: every job green on 6.7.14.0 and the resolved newest 6.7 (trunk may fail), skip checks green; resolved versions and job list recorded (`gh run view`, read-only).
  - Before the owner tags: `check-terms.py files history objects idents` pass on the local repository equal to the pushed `main`; RELEASING.md gate ticked for R1–R9.
  - After the owner tags 2.0.0: the tag's commit = the green commit, tag-check job green (R10); Packagist shows `mnaczenski/multi-delivery` 2.0.0 (R15).
  - Throwaway `dockware/shopware` shop: install from Packagist following only the README works (R11 final); container removed.
  - verification.md lists every AC R1–R15 with result and evidence.

## T6b: Separate orders keep the customer logged in (added during build, owner decision 2026-11-30)
- Goal: Placing separate orders must not move the customer's persisted sales-channel context. Today Shopware's `CartOrderEventSubscriber` re-saves each placed order's context; the persister keeps one row per customer and sales channel and upserts the token, so the customer's row ends up under a separate order's random token. When a main order follows it moves the row back; when **every delivery is a separate order** (normal checkout) or **placing fails** (compensation path), the customer's own token resolves to an empty context — they are logged out and redirected to the register page instead of the finish page. Guests likewise. Found in T6, confirmed by the T6 review from the 6.7.16 sources (same code in 6.7.14).
- Owns files: `src/SeparateOrder/**` (the order route decorator, context factory and their docblocks); `tests/Integration/SeparateOrder/SeparateOrderPlacementTest.php`; unit tests under `tests/Unit/SeparateOrder/**` if needed; `CHANGELOG.md` (one "Fixed" line in `## 2.0.0`); `specs/public-stable-release/evidence/t6b-context.md` (new). Not docs/system (T9 corrects separate-orders.md "not persisted").
- Depends on: T6 (done).
- Requirements: R6.
- Done when:
  - After an all-separate checkout, after a mixed checkout and after the failure path, the customer's own context token still resolves to the customer (and guests to their guest customer) with the same payment/shipping selection as before; asserted in integration tests (a new all-abroad test plus assertions in the two existing tests); T6's tearDown workaround for orphan context rows becomes an assertion that none exist.
  - Each new assertion fails with the fix removed (break run).
  - No other behaviour change; no public API change (or named in the changelog if unavoidable).
  - Full integration suite (with the example plugin active, as CI), unit suite and PHPStan level 8 green under APP_ENV=dev and test.
  - Changelog "Fixed" line; evidence written.

## T9c: Uninstall removes the plugin's extensions from stored carts (added during build, owner decision 2026-11-30)
- Goal: After the plugin is uninstalled and its code removed, no stored cart breaks Store API cart responses. Today a stored cart holding `mnDeliveryPlan` (class `Mn\MultiDelivery\Cart\DeliveryPlan`, any other plugin class found too) makes `GET /store-api/checkout/cart` and `POST …/cart/line-item` answer 500 (`StructEncoder::encodeExtensions()` → `__PHP_Incomplete_Class`) until the cart is ordered, deleted or expires (T9 evidence `t9-gate.md`).
- Owns files: `src/MnMultiDelivery.php` (uninstall), a new internal cleaner class under `src/` and its service wiring if needed, unit/integration tests for it, `docs/data-and-privacy.md` and `README.md` (uninstall paragraphs only), `CHANGELOG.md` (one "Fixed" line in 2.0.0), `specs/public-stable-release/evidence/t9c-carts.md`.
- Depends on: T9 (its doc edits must be committed first).
- Requirements: R12.
- Done when:
  - Uninstall (with and without keeping data) removes the plugin's cart extensions from every stored cart in batches (compressed and uncompressed payloads; carts of every sales channel), leaving the rest of each cart intact; carts that can't be read are skipped and logged, never fail the uninstall.
  - Observed in a throwaway shop: split cart → uninstall (both variants) → `composer remove` / plugin removed → Store API cart for that customer answers 200 and still holds its line items; break run without the cleanup reproduces the 500.
  - Whether deactivation alone of a copied install (custom/plugins) also breaks is checked and documented (fix only if within the same mechanism; otherwise documented as a limitation).
  - Data page and README state what uninstall does to carts (planned split removed, items kept).
  - Unit, integration (with the example plugin), PHPStan both legs green; no public API change.

