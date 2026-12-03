---
id: LRN-0007
type: convention
scope: release
status: accepted
created: 2026-12-03
source: FEAT-0001 (T1, T3, T8, T10)
seen: 1
---
# Verify a public-history rewrite commit by commit and compare the remote by command

## Context
FEAT-0001 rewrote the public history (git-filter-repo, `RELEASING.md` §3, `evidence/rewrite.md`). The first verifier checked the changed paths only at the tip, so a rule that rewrote content in older commits would have passed (T3 review). filter-repo kept the ids of the three commits before the first changed one, so "no old id published" against all old ids would false-alarm (T10 review; `old-ids-replaced.txt`). With no global git identity on the host, scratch clones and filter-repo wrote the machine address into reflogs. Text scanners missed the shop name in screenshots of a test shop named after it. Related: MnSalesChannelScope LRN-0007, LRN-0006.

## Rule
- Rewrite verifiers check scope (allowed paths, changed lines) in every commit, with a positive control and a break run.
- "No old id published" compares remote ids with the replaced ids (commit-map old ≠ new, plus old tag objects); "remote equals local" is `diff <(git ls-remote origin | ...) <(git show-ref -d | ...)`, not a reading.
- Scratch git work outside the repository sets `GIT_AUTHOR_EMAIL`/`GIT_COMMITTER_EMAIL`.
- Screenshot and demo shops use neutral names; binaries are checked by looking.
- Check export rules with `git archive --worktree-attributes` before committing `.gitattributes`; copy into containers with `COPYFILE_DISABLE=1 tar --no-xattrs --exclude='._*'`.

## Example
Wrong: `verify-rewrite.py` compares the tip trees only; publish step greps `old-ids-all.txt`.
Right: per-commit path check; publish step 8 greps `old-ids-replaced.txt`; remote/local diff by command.
