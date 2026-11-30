---
id: FEAT-0001
status: approved
owner: m.naczenski
created: 2026-11-30
related: []
---
# Public stable release 2.0.0

## Problem (WHY)
Multi Delivery (1.4.0, MIT) is already public on GitHub (`github.com/ShopwareCommunityProjects/MnMultiDelivery`, 11 commits, tags `v1.0.0`, `v1.1.0`, `v1.2.0`, `v1.4.0`; `v1.3.0` exists only locally), but nobody can install it with Composer: it isn't on Packagist, and its package name `mn/multi-delivery` uses a vendor that belongs to another maintainer. Its compatibility promise is a statement of intent only (ADR-0011, "reference / showcase plugin, best effort"), so outsiders can't rely on the API. The repository also contains references to the one live shop it was built for (7 files at HEAD, under `docs/system/` and `knowledge/`), and 7 of the 11 public commits plus two tags carry a machine-generated email address. Several areas have no automated tests (Store API, separate orders beyond unit tests, storefront controller, planner JS, admin Deliveries tab, warehouse rule).

Who is affected: extension developers, agencies and technical merchants who would install it with Composer and build on its API; the owner, who wants to publish the work in the same quality as MnRecommendations.

Evidence: owner decision (2026-11-30), modelled on MnRecommendations FEAT-0010. No external request.

If we do nothing: the plugin stays a showcase nobody can install with Composer, the API promise stays non-binding, and the shop references and machine address stay public.

## Target users and context
- **Extension developer / agency** (primary): installs with Composer, builds own splitting rules, blockers, address and cost policies, or a headless checkout against the documented public API and the Store API, and needs a stable promise.
- **Technical merchant**: installs and configures it from the README without help.
- **Contributor**: reports issues or sends pull requests following the contribution guide.
- **Owner/maintainer**: publishes, answers issues best effort, releases 2.x fixes.

## Goals and success metrics
- 2.0.0 is published on GitHub (owner's personal account, existing repository) and Packagist (`mnaczenski/multi-delivery`).
- Three months after publishing: the package installs from Packagist on a fresh Shopware 6.7 shop using only the README's instructions, and CI on the public repository is green. No install or star targets.

## Non-goals
- Shopware Store listing.
- Support for Shopware 6.6 or 6.8.
- New features; changes after 2.0.0.
- Tests for the storefront controller, the planner JS, the admin Deliveries tab and the warehouse rule (listed as limitations instead).
- A guaranteed support response time.
- Fixes for 1.x (it never had a binding promise).
- Attaching a release zip to GitHub releases (not yet).
- Hiding the internal working material: specs/, knowledge/ and CLAUDE.md are published (cleaned of shop references).
- Keeping the old history available: clones and forks made before the rewrite are outside the owner's control.

## Requirements (WHAT)
**Cleanup before publishing**
- R1: No file in the repository and no commit or tag in its history (contents, messages, author, committer and tagger data) contains a reference to the live shop it was built for: its name, domains, theme names, server name and paths, IP addresses, or deploy and backup details, nor the machine host name of the old commit email. The terms checked are listed in a term list kept in the repository's release checklist, in a form that doesn't reproduce them.
- R2: Every commit's author and committer email, and every tag's tagger email, is `m.naczenski@shopware.com`.
- R3: The cleaned history keeps every commit's content apart from the removed references (same files and changes, new commit IDs), and the code, tests and docs at the last commit are identical to the uncleaned state apart from those references.
- R4: After publishing, the public repository contains only the cleaned history: `main` and every tag point to cleaned commits, no branch or tag on the remote reaches an uncleaned commit, and the earlier releases keep a tag each (1.0.0, 1.1.0, 1.2.0, 1.3.0, 1.4.0, without the `v` prefix).

**Release gate**
- R5: The Store API of the plugin (planner state and every planner action) is covered by integration tests that run in CI, each checking the documented response and at least one refused input.
- R6: Separate orders are covered by integration tests that run in CI: a checkout with deliveries to two countries places one order per country with the correct taxes, and a failure while placing cancels the orders already placed and their open payments.
- R7: Every other known gap is listed as a known limitation in the README (at least: storefront controller, planner JS, admin Deliveries tab and warehouse rule not covered by automated tests; SwagCommercial compatibility checked by hand; verified on the supported versions only), next to the existing functional limitations.
- R8: Supported range: Shopware 6.7.x from 6.7.14. The full test suite (unit, integration including R5 and R6, static analysis, the example plugin, the admin-internals check) passes on 6.7.14 and on the newest released 6.7 version, in CI on the public repository.
- R9: Before 2.0.0, the public API (everything listed as public in docs/compatibility.md) is reviewed once; every change from that review is named in the 2.0.0 changelog entry. From 2.0.0 on, the public API only breaks in a major version; the best-effort wording of ADR-0011 is replaced by this promise.
- R10: The 2.0.0 tag is only created after R1–R9 hold and CI on the public repository is green for the tagged commit.

**Docs for outsiders**
- R11: The README covers installation with Composer (`mnaczenski/multi-delivery`), activation, update (including the switch from a copied or cloned install), uninstall, configuration, the supported range, the support promise ("best effort, no guaranteed response time"), the versioning promise and the known limitations.
- R12: A page lists every piece of data the plugin stores or changes (cart data, configuration, custom fields on orders and deliveries, addresses added to the customer's address book, anything else found), its purpose, retention and consent, and what uninstalling deletes with and without keeping user data.
- R13: `SECURITY.md` names how to report a vulnerability privately and what happens next; `CONTRIBUTING.md` names how to set up, test and submit changes, including the test-shop rules a contributor needs.
- R14: The support period is stated: 2.x receives bug and security fixes for 12 months after 3.0.0 is released.
- R15: The publish steps (force-push the cleaned history and tags, remove the old tags from the remote, register on Packagist, tag 2.0.0) are written down so the owner can publish without further help.

## Acceptance criteria
- R1: Given the cleaned repository, when the files and every commit and tag (contents, messages, author/committer/tagger data, every stored object) are searched case-insensitively for every term in the term list, then nothing is found.
- R2: Given the cleaned history, when author, committer and tagger emails of all commits and tags are listed, then each is `m.naczenski@shopware.com`.
- R3: Given the uncleaned and cleaned repositories, when their trees at the last commit are compared, then the only differences are the removed references (listed), and the commit count is unchanged.
- R4: Given the public repository after publishing, when its branches and tags are listed (`git ls-remote`), then they equal the local cleaned refs, the tags are `1.0.0`–`1.4.0` and `2.0.0`, and none of the old `v*` tags, old tag objects or commit IDs replaced by the rewrite remain (commits the rewrite left byte-identical keep their IDs).
- R5: Given CI, when the integration suite runs, then a test exists and passes for the planner state and for each planner action of the Store API, each with a refused input.
- R6: Given CI, when the integration suite runs, then the two-country separate-orders test and the failure-compensation test exist and pass.
- R7: Given the README, when it is read, then each listed known limitation is present.
- R8: Given CI on the public repository, when it runs for the release commit, then every job passes on Shopware 6.7.14 and on the newest 6.7 version.
- R9: Given docs/compatibility.md and the changelog, when the 2.0.0 entry is read, then it states the API review and lists every change it made; the binding promise is in compatibility.md, and ADR-0011 is marked superseded.
- R10: Given the tag 2.0.0, when its commit's CI run is checked, then it is green.
- R11: Given a fresh Shopware 6.7 shop, when a person follows only the README to install, activate and configure the plugin, then it works without other information.
- R12: Given the data page, when compared with what the plugin stores and changes, then every item is listed with purpose, retention and consent, and the uninstall behaviour matches what uninstalling actually does (checked once with and once without keeping data).
- R13: Given SECURITY.md and CONTRIBUTING.md, when read, then each contains the listed content.
- R14: Given the README or docs/compatibility.md, when read, then the 12-month 2.x support period is stated.
- R15: Given the written publish steps, when the owner follows them, then the remote holds only the cleaned history and tags, the Packagist package exists, and the 2.0.0 tag exists.

## Constraints and dependencies
- Publishing (force-push, tag deletion on the remote, Packagist registration, tagging) is done by the owner; agents prepare everything and never push.
- The repository is already public: the rewrite needs a force-push over `main` and replaces every tag. Clones and forks made before keep the old history.
- Rewriting history changes commit IDs from the first touched commit onward (clean earlier commits keep theirs); the live shop's deploy notes refer to old commit IDs only locally.
- Docs stay generic: no live-shop names; theme-specific fixes stay out of the repository.
- ADR-0011 (best effort) is superseded by R9's promise. ADR-0007 (release zip builds) stays, but no zip is attached to GitHub releases yet.
- Built storefront and admin assets are still committed today (ADR-0007's move to release-zip builds isn't done). A Composer install must end up with working assets; R11's README says what the installer has to do for that.
- SwagCommercial stays optional and is checked by hand (ADR-0008).
- CI on the public repository is needed for R8 and R10; they can only be verified after the owner pushes.
- Reuse what MnRecommendations FEAT-0010 built where it fits (release checklist, term list in hashed form, scanners, rewrite procedure).

## Open questions
None.

## Decision log
- 2026-11-30: Same preparation as MnRecommendations FEAT-0010: Packagist, outsider docs, cleanup of shop references and machine email, API review with a binding promise, CI on 6.7.14 and newest 6.7, release gate, written publish steps, best-effort support, no release zip yet, no Store listing. (owner)
- 2026-11-30: The already public history is rewritten and force-pushed; all tags are replaced (and 1.3.0 added), without the `v` prefix. (owner, proposal accepted)
- 2026-11-30: Next version is 2.0.0; the promise is binding from then on; 1.x gets no fixes; 2.x gets 12 months of fixes after 3.0.0. (owner, proposal accepted)
- 2026-11-30: Integration tests for the Store API and separate orders before release; controller, planner JS, admin tab and warehouse rule are listed as limitations. Package name `mnaczenski/multi-delivery`. (owner, proposal accepted)
- 2026-11-30: The owner moved the repository to the GitHub organisation ShopwareCommunityProjects (`github.com/ShopwareCommunityProjects/MnMultiDelivery`, public, Actions allowed, no branch protection), before the build started. Repository URLs in this PRD, the architecture and the tasks point there; the package name stays `mnaczenski/multi-delivery` unless the owner decides otherwise (same open point as MnRecommendations T9b). (owner)
- 2026-11-30: The screenshots in `docs/images/` and the demo video in `docs/video/` may keep showing the live shop's name and theme (pixels only; no domain, server data or IP visible). They are an accepted exception to R1 and stay unchanged in the history; R1's checks cover text, metadata and identities. (owner, after T3's binary check)
- 2026-11-30: API review P1 is fixed before 2.0.0: `remove-group` ignores ids that aren't deliveries the customer added (no stored settings cleared), with a unit test and a "Fixed" changelog line. (owner)
- 2026-11-30: Separate orders logged the customer out after a checkout where every delivery is a separate order (and on the failure path), because the customer's persisted context moved to a separate order's token. Fixed before 2.0.0 as T6b. (owner)
- 2026-11-30: Security reports go to Shopware's security reporting form (the organisation's guidance), not GitHub private vulnerability reporting. Package name `mnaczenski/multi-delivery` confirmed. (owner)
- 2026-11-30: Protection after publishing: a ruleset on `main` blocking force-pushes and deletion (no required reviews), and a tag ruleset blocking deletion and moving of release tags; set by the owner only after the rewrite's force-push and old-tag deletion. Required CI checks for pull requests optional later. (owner)
- 2026-11-30: SECURITY.md presents the plugin as an Open Foundation, not a production-ready product: reports are welcome via Shopware's form, but assessment, answer, fix and timeline are not guaranteed (best effort). (owner)
- 2026-11-30: Stored carts that hold the plugin's cart extension break Store API cart responses (500) once the plugin's code is removed. Fixed before 2.0.0: uninstall removes the plugin's extensions from stored carts (task T9c); the data page and README say what uninstall does to carts. (owner)
- 2026-11-30: R4's acceptance criterion clarified after T10: the root, 1.0.0 and 1.1.0 commits were already clean and kept their IDs; they are published again under `1.0.0`/`1.1.0`. "No old commit ID" means no ID the rewrite replaced (`old-ids-replaced.txt` in the backup). (orchestrator, from the T10 review; for the owner to note)
