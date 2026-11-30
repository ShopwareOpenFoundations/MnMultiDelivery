# Run metrics: FEAT-0001
Written during the flow. Read by /retro and /evolve.

## Gate edits (how much the human changed agent drafts)
| Artifact | Lines changed | Sections changed | Main reason |
|---|---|---|---|
| prd.md | 1 (status only) | front matter | approved unchanged |
| architecture.md | 9 added, 5 removed | Open questions (owner answers), repository move note, status | owner accepted all 12 proposals (Q3: package token provided); repository moved to ShopwareCommunityProjects before the build |
| tasks.md | 1 | T1 done-when (repository URL) | repository move |

## Build
| Task | Review rounds | Escalated | Plan deviation | Owned-file violation |
|---|---|---|---|---|
| T1 | 0 (no reviewer by plan; orchestrator read the diff) | no | no (identity set by the orchestrator before the plan commit) | no |
| T2 | 0 (no reviewer by plan; orchestrator read the diff) | no | minor: architecture's reason for memoized config was wrong (Shopware's Kernel::handle never resets services); 403 code is FRAMEWORK__ROUTING_CUSTOMER_NOT_LOGGED_IN | no |
| T3 | 2 (round 1: verifier passed rewrites changing code in older commits; R1 image exception wording; undefined shell vars; old tag objects; Packagist org access; deletion loop stdin) | 1 (owner decision: screenshots/video showing the shop name accepted) | yes: binary check found the shop name in 4 screenshots and the video → owner exception | no |
| T4 | 1 (APPROVED; follow-up applied: integration count 8/18, portable build hash) | no | minor: no PHPStan raise or zend.assertions fixes needed (unlike the sibling); --min-tests 15 set ahead of T5/T6, T9 raises it | no |
| T5 | 2 (round 1: exact strategy list failed with CI's example plugin; lenient object check; schema only on empty state; remove-group now not a real automatic delivery) | no | minor: no separate schema helper file; 403 code and mnDeliveryGroup wording mismatches handed to T9 | no |
| T6 | 1 (APPROVED; follow-up: clearer failure message, safer tearDown) | pending (product bug found: separate orders move the customer's persisted context → logout after an all-abroad checkout) | minor: main cart has a throwaway token, failure keyed on the context token | no |
| T6b | 1 (APPROVED; follow-up: delta-only restore on success, catch-path unit test, two pre-existing robustness fixes) | no (added on owner decision) | added during build | no |
| T9 | 0 (no reviewer by plan) | 1 (stored carts break the Store API after the plugin is removed → owner: fix, T9c) | yes: CI blocker in a T8 test file on the lowest PHPStan leg fixed (ownership extended); git-archive zip as Composer artifact instead of VCS copy for R11 | yes (approved: DataPageTest.php for the PHPStan fix) |
| T9c | 1 (APPROVED; follow-up: time limit, doc limits, compressor test, enum pattern, unit floor 141, null-container log) | no (added on owner decision) | added during build | yes (approved: CLAUDE.md commands table, tests.yml unit floor) |
| T8 | 0 (no reviewer by plan; orchestrator read the diff stats and open items) | no | minor: security channel pending owner decision; uninstall derived from code, observation left to T9 | no |
| T7 | 2 (round 1: route names marked internal contradicted public form actions; schema minimum vs "negative"; example-import regex) | 1 (owner decision P1: remove-group for non-manual ids fixed before 2.0.0) | yes: P1 code fix added on owner approval; architecture's move-refusal assumption wrong (code caps) | no |
| T10 | 1 (APPROVED; follow-up by the orchestrator: RELEASING §5 steps 8/9 use old-ids-replaced.txt, §3 records it; "all ids change" wording corrected; R4 AC clarified) | no | minor: 3 commits keep their ids (root, 1.0.0, 1.1.0), so RELEASING §5 step 8's old-id grep would false-alarm on the peeled 1.0.0/1.1.0 lines; `old-ids-replaced.txt` added to the backup | no |

## Outcome
- Acceptance criteria met first time:
- Acceptance criteria needing rework:
- Total escalations to user:
- agent-stack plugin version: 1.0.0
