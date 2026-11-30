# Learning candidates: FEAT-0001
Raw log written during /build. Reviewed by /retro. Not read by other features.

| When | Task | Source | Observation |
|---|---|---|---|
| 2026-11-30 | T1 | implementer [LEARNING] | `git archive HEAD` reads `.gitattributes` from the commit; check uncommitted export rules with `--worktree-attributes` and repeat plainly after the commit. |
| 2026-11-30 | T1 | implementer surprise | `.drafts/` copies keep the old repository URL (by design, never edited); T9's consistency check must exclude them. |
| 2026-11-30 | T2 | implementer [LEARNING] | Shopware's Kernel::handle() never runs services_resetter: memoized config overrides survive kernel requests in integration tests; any system-config write for the channel clears them. |
| 2026-11-30 | T2 | implementer [LEARNING] | CartCalculator::calculate() persists the cart when rules changed it; CartService::deleteCart() saves a new guest context; one context row per (sales channel, customer). Integration tests must clean cart/context rows via the persister. |
| 2026-11-30 | T2 | implementer surprise | Architecture assumed a 403 code `CHECKOUT__CUSTOMER_NOT_LOGGED_IN`; real code is `FRAMEWORK__ROUTING_CUSTOMER_NOT_LOGGED_IN`. tier-app has the plugin disabled globally; tests must enable it. CLAUDE.md test counts outdated. |
| 2026-11-30 | T7 | implementer surprise | remove-group cleared stored settings for any id (README claimed "no effect", never tested) → P1, escalated, fixed. Architecture assumed move refuses over-quantities; code caps them. Check planning assumptions about refusals against code. |
| 2026-11-30 | T7 | reviewer [LEARNING] | When a doc marks one layer internal (controller/response), check it doesn't also cover identifiers another section promises (route names used in templates). |
| 2026-11-30 | T7 | reviewer [LEARNING] | Put input guards in the public model method itself, not only in the service, and check every caller for behaviour it relied on. |
| 2026-11-30 | T7 | second review round | Round 2 for contradictions in the binding promise (route names, schema minimum) and the import regex; plus P1. |
| 2026-11-30 | T3 | reviewer [LEARNING] | A scope check in a history-rewrite verifier must cover every commit, not only the tip: a rule can rewrite content a later commit removes. (The sibling's finished rewrite was re-checked commit by commit: clean.) |
| 2026-11-30 | T3 | implementer [LEARNING] | Text scanners can't see pixels: screenshots/video from a local test shop named after the live shop carry the name. Screenshot shops should be neutrally named. |
| 2026-11-30 | T3 | second review round | Verifier history-paths gap, R1 image exception, publish-step shell variables, tag objects, Packagist org access. |
| 2026-11-30 | T4 | implementer [LEARNING] | Check the lowest-PHPStan and zend.assertions risks per repository instead of copying the sibling's fix; here none was needed. A byte-identical rebuild proves committed builds match their sources. |
| 2026-11-30 | T4 | reviewer [LEARNING] | A recorded content hash checked in CI must be computed over git-tracked content with normalised paths, not the local disk. Run the integration suite once on the lowest supported core with CI's plugin set before the first public run. |
| 2026-11-30 | T8 | implementer [LEARNING] | Copying from macOS with tar brings AppleDouble `._*` files; tests that scan src/ must only take `^[A-Z]\w*\.php$`; use COPYFILE_DISABLE=1 tar --no-xattrs --exclude='._*'. |
| 2026-11-30 | T8 | implementer surprise | Stored carts contain serialized plugin objects; whether they still load after the plugin is removed from disk is unchecked. compatibility.md names a wrong 403 code (T7 vs T2). |
| 2026-11-30 | T6 | reviewer [LEARNING] | Any context handed to Shopware's order route is persisted by CartOrderEventSubscriber; the persister keeps one row per customer+channel, so ordering with a secondary context that carries the customer moves that customer's session (product bug in separate orders). |
| 2026-11-30 | T6 | reviewer [LEARNING] | A seed that picks a fixture conditionally must also make it the one tests use (default or exported id). |
| 2026-11-30 | T6 | implementer [LEARNING] | SalesChannelContextService isn't public; use SalesChannelContextFactory::create(). FlowExecutor logs flow failures, so order mails can't break placement tests. No dockware 6.7.14.0 image exists. |
| 2026-11-30 | T5 | reviewer [LEARNING] | Verify integration tests locally with the same plugin set as CI: exact-list assertions on extensible registries pass locally and fail in CI (example plugin's always-offered rule). |
| 2026-11-30 | T5 | reviewer [LEARNING] | Schema checks over decoded JSON must keep {} and [] apart (decode objects as stdClass); PHP empty arrays serialise as [] where the schema promises object. Check contract wording against edge cases (unsplit cart, no customer). |
| 2026-11-30 | T5 | second review round | CI blocker (example plugin's rule), strict schema check, schema on every state, real automatic-rule refusal. |
| 2026-11-30 | T6b | reviewer [LEARNING] | When undoing a core side effect with a before-snapshot, re-apply only the intended delta on the success path; keep the exact snapshot for rollback. Restore/cleanup on paths with placed orders or a rethrown exception belong in their own try/catch with logging, unit-tested on both paths. |
| 2026-11-30 | T6b | implementer [LEARNING] | A plan with all items in one group gives one delivery and is never split; an all-separate test needs two groups abroad. A logged-out token still answers GET /store-api/context with a guest context — compare customer and selection, not the status code. |
| 2026-11-30 | T9 | implementer [LEARNING] | Re-run the lowest PHPStan leg (6.7.14.0, PHPStan 2.1.0) after any new test file; core's generic types differ there (a T8 test broke CI's lowest leg). |
| 2026-11-30 | T9 | implementer [LEARNING] | Plugin objects stored in the cart break Store API responses (StructEncoder, __PHP_Incomplete_Class) once the plugin's classes are gone; the storefront hides it → T9c. |
| 2026-11-30 | T9 | implementer [LEARNING] | `plugin:install` writes config.xml defaults over settings for all sales channels; uninstall and composer remove leave public/bundles/<plugin>. The plan's data-page claims were wrong until observed. |
| 2026-11-30 | T9 | implementer [LEARNING] | `git archive` applies export rules (no tests/) — use tar to copy into a test shop; a git-archive zip in a Composer artifact repository is a faithful stand-in for the Packagist package. |
