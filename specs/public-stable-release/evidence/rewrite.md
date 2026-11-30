# T10 evidence: history rewrite, verification, swap

Date: 2026-11-30. Host: macOS, `python3` 3.9, `git` 2.50, `git-filter-repo` 2.47.0 (system install). Procedure: `RELEASING.md` sections 2 and 3, step by step. No term, rule pattern or control token appears in this file: references are named by category only. Scratch paths are written as `<scratch>` (a 0700 directory outside the repository, deleted after this commit).

## Backup (step 2)

**`B=~/Backups/MnMultiDelivery-pre-rewrite-2026-11-30`** (mode 0700; the `$B` of RELEASING.md section 5; keep until three months after publishing, never push).

| File | Content |
|---|---|
| `main.txt` | `4895b98f4dd5096da257057403899d23116bcf60` (old local `main`) |
| `count.txt` | 38 |
| `old-ids.txt` | the 38 old commit ids of `main` |
| `refs.txt` | `git show-ref` before the rewrite: `main`, `history-before-1.0`, two remote-tracking refs, `v1.0.0`, `v1.1.0`, `v1.2.0`, `v1.4.0` |
| `remote-refs.txt` | `git ls-remote origin` (read-only): `HEAD` and `refs/heads/main` at **`f518859acd65a770f7e603cdb9109bab6d2fb3db`** (the id for `--force-with-lease`), `v1.0.0` (tag object `ee5cde0e…`, commit `b7f3b4c5…`), `v1.1.0` (tag object `6e967e66…`, commit `ca3432ab…`), `v1.2.0` (`00bf3d9a…`), `v1.4.0` (`f518859a…`) |
| `old-ids-all.txt` | 40 ids: old commits of `main` plus the two old tag objects |
| `old-ids-replaced.txt` | 37 ids: `old-ids-all.txt` minus the 3 ids that still exist in the rewritten history (see *Unchanged ids*) |
| `tracked.sha256` | SHA-256 of the 225 tracked files |
| `pre-rewrite.bundle` | `git bundle create --all` (all refs incl. the side branch and the remote-tracking refs) |
| `repo/` | `cp -a` of the whole directory (`.git` incl. side branch, reflogs, 3 unreachable commits, 12 blobs, 42 trees) |
| `old/` | `git clone --no-local --single-branch --branch main "$B/repo"`: the old side of every comparison |
| `git-original/` | the repository's original `.git`, moved here by the swap |
| `commit-map.txt`, `ref-map.txt` | filter-repo's maps of the real run |

Verified before anything else: `git bundle verify` exit 0 (complete history, 9 refs incl. `history-before-1.0`); `repo/`: `main` = `main.txt`, count 38 = `count.txt`, `show-ref` equals `refs.txt`, `git fsck --full` exit 0, `shasum -c tracked.sha256` exit 0, working tree clean.

## Inventory of the old side (`check-terms.py inventory` on `$B/old`)

| Scan | Result |
|---|---|
| files (450 scanned) | shop-name 8 hits in 6 locations (ssh-alias the same term): `knowledge/decisions/ADR-0006…` 1 line, `ADR-0007…` 2 lines, `ADR-0008…` 1 line (HEAD and working tree) |
| history (38 commits) | `f518859`: 10 lines in 7 files (`docs/system/modules/{extension-surface (2), separate-orders (1), storefront-store-api (1, also workspace-dir)}.md`, ADR-0006 (1), ADR-0007 (2), ADR-0008 (1), ADR-0011 (2)); `e46cf9f`: the 2 ADR-0007 lines again; commit-host and commit-domain as author and committer of 7 commits (`00bf3d9`, `126ac9e`, `73d957e`, `0f5de34`, `edaf04e`, `715ef81`, `f518859`); no commit message, tag message, tagger, path or ref name |
| objects (897) | the same 7 commits and 9 blobs, plus the clone's own reflog (see *Surprises*) |

No storefront domain, theme name, server host, path, backup path or address; no `ipv4-unlisted`; nothing compressed flagged.

## Rules and mailmap (step 3)

Generated in `<scratch>` (0600) from the term list by a script; deleted after this commit.

- `rules.txt`: 25 rules, all `regex:(?i)…`. **10 contextual rules first**, one per affected line, each the escaped sentence fragment around the term (term inserted with `re.escape`) with a generic sentence; deploy details in the same sentences dropped: the owner's other plugin's name, the Commercial version, warehouse/quote/subscription and order-delivery counts, the plugin's state in the shop and the "live database" markers; the absolute local path became `<workspace>/MnMultiDelivery` as a whole. **Then 15 bare rules**, one per distinct term (17 rows, two pairs share a term: shop-name/ssh-alias, storefront-domain/server-host), exactly `regex:(?i)<re.escape(term)>`, longest first. Generator check: every pattern compiles, no replacement contains a term, a backslash, `==>` or an IPv4 literal.
- `mailmap`: 1 line, the machine-generated address → `m.naczenski@shopware.com` (email only, names unchanged). Derived from the history: exactly one address other than the expected one (14 commit idents = 7 commits × author/committer; 0 taggers).
- SHA-256: `rules.txt` `6f64d3f6410c92ffa67ebad1282b661d8ba608248e194b5920faf4dc763b22d3`, `mailmap` `c96a74f7360035411c9812d82c34e52b9cce6c47f2f767ee26d7f47962a26667`.

## Positive control and break run (step 4)

Control token picked at run time by property (script, written to a 0600 file, not printed): length 10, in 1 commit message of `main` and, across the history of `main`, only in 8 files, all under `specs/`. Rule `regex:(?i)<token>==><token>-control`.

| Run | Rewrite | Verified with | Exit | Result |
|---|---|---|---|---|
| positive control | neutral rule (text and messages), mailmap, `--tag-rename v:`, `--prune-empty never --prune-degenerate never` | neutral rule, `--positive-control` | 0 | `SKIP term-rules`; count/order/parents/names/dates/emails/headers/messages 38 commits, paths and blobs 7354 entries (440 distinct old blobs), refs 5, tags 4 (2 annotated, 2 lightweight), head; `CHANGED` 8 paths under `specs/`; 1 `MESSAGE` (the control's commit); `PASS history-paths`, `PASS control-effect` (8 paths, 1 message); `RESULT PASS` |
| break run | neutral rule + one extra rule changing a phrase in `LICENSE` (the only file with it) | neutral rule, `--positive-control` | 1 | `FAIL blobs` 38 (`LICENSE` in every commit), `FAIL allowed-paths` 1; `RESULT FAIL (39 problem(s))` |

Both as documented. Both clones removed.

## Real rewrite (step 5)

`git clone --no-local --single-branch --branch main "$B/repo" <scratch>/rewrite`, then `git filter-repo --replace-text rules.txt --replace-message rules.txt --mailmap mailmap --tag-rename v: --prune-empty never --prune-degenerate never`. filter-repo removed the clone's remote; refs afterwards: `main`, `1.0.0`, `1.1.0` (tag objects), `1.2.0`, `1.4.0` (commits).

**Rewritten lines read:** every added line of the rewritten history containing a replacement was listed and compared with the same list of the old history: exactly 10 new lines, the 10 contextual replacements; no bare-term replacement fired anywhere. Each reads as a complete, grammatical sentence (no "the live shop <noun>"). Lines by file and category:

| File | Lines | Category | Now says (generic) |
|---|---|---|---|
| `docs/system/modules/extension-surface.md` (old versions only) | 2 | shop-name | other plugins / the owner's other plugins (plugin name dropped) |
| `docs/system/modules/separate-orders.md` (old versions only) | 1 | shop-name | "in the owner's shop" |
| `docs/system/modules/storefront-store-api.md` (old versions only) | 1 | shop-name, workspace-dir | `<workspace>/MnMultiDelivery` |
| `knowledge/decisions/ADR-0006-prebuilt-assets.md` | 1 | shop-name | "the owner's shop server" |
| `knowledge/decisions/ADR-0007-release-zip-builds.md` | 2 | shop-name | shops in general; deploy detail generalised |
| `knowledge/decisions/ADR-0008-commercial-optional-manual-check.md` | 1 | shop-name | counts, version and database marker dropped |
| `knowledge/decisions/ADR-0011-reference-showcase.md` | 2 | shop-name | "one merchant's shop", "the owner's shop"; plugin state and counts dropped |

## Verification on the clone (step 6)

| Check | Exit | Result |
|---|---|---|
| `check-terms.py files` | 0 | 450 files, hits 0, compressed 0 |
| `check-terms.py history` | 0 | 38 commits, hits 0, compressed 0 |
| `check-terms.py objects` | 0 | 897 objects, hits 0, compressed 0 |
| `check-terms.py idents --expect m.naczenski@shopware.com` | 0 | 40 commits/tags, wrong identities 0 |
| `verify-rewrite.py` (rules.txt for blobs and messages, `--tag-rename v:`, no `--positive-control`) | 0 | see below |
| `git fsck --full` | 0 | – |
| `git tag -l` | – | `1.0.0 1.1.0 1.2.0 1.4.0` |

```
INPUT	old commits 38 (main + 4 tags; 0 other old branches ignored), new commits 38, blob rules 25, message rules 25, tag rename v<x> -> <x>
PASS	term-rules	15 distinct terms with an escaped rule
PASS	count	38 commits, all mapped
PASS	order	38 commits in the same order
PASS	parents	38 commits
PASS	names	38 commits
PASS	dates	38 commits
PASS	emails	38 commits
PASS	headers	38 commits
PASS	messages	38 commits
PASS	paths	7354 path entries
PASS	blobs	7354 blob entries (440 distinct old blobs)
PASS	refs	5 branch/tags (0 other old branches ignored)
PASS	tags	4 tags (2 annotated, 2 lightweight)
PASS	head	1 main mapped, HEAD on it
CHANGED	knowledge/decisions/ADR-0006-prebuilt-assets.md	removed 1	added 1	shop-name, ssh-alias
CHANGED	knowledge/decisions/ADR-0007-release-zip-builds.md	removed 2	added 2	shop-name, ssh-alias
CHANGED	knowledge/decisions/ADR-0008-commercial-optional-manual-check.md	removed 1	added 1	shop-name, ssh-alias
PASS	allowed-paths	3 changed paths at HEAD
PASS	history-paths	7 path(s) with a blob changed by the rules in some commit, all under allowed paths; 0 commit message(s) and 0 tag message(s) changed (listed as MESSAGE)
SUMMARY	HEAD changes	shop-name	3 path(s)
SUMMARY	HEAD changes	ssh-alias	3 path(s)
RESULT	PASS
```

**MESSAGE lines:** none. No commit or tag message on `main` contained a term, so the rules changed no message. Also checked directly: all 38 commit messages are byte-equal old vs new (filter-repo's id translation changed nothing either). Images and video (`docs/images/`, `docs/video/`) are untouched (R1 exception, owner decision): `history-paths` lists only the 7 text files above.

## Swap (step 7)

Original `.git` moved to `$B/git-original`, the clone's `.git` copied in, `git config user.email m.naczenski@shopware.com`, `git config user.name "Moritz Naczenski"` (repository-local), `git reset --hard` to `HEAD`; `git status` clean; `git remote -v` empty; refs only `main` and the four tags (no side branch, no `refs/original`, no remote-tracking ref); `.git/filter-repo` removed; `git reflog expire --expire=now --all && git gc --prune=now` (reflogs empty, 897 objects, all packed).

Scanners repeated on the repository: `files` 450 files hits 0, `history` 38 commits hits 0, `objects` 897 objects hits 0 (no old object, reflog or remote-tracking ref survived), `idents` 40 checked, wrong identities 0; `git fsck --full` exit 0.

**Rollback shown:** `git clone "$B/pre-rewrite.bundle"` gives `main` at `4895b98…` with 38 commits, `history-before-1.0` at `02012148…`, tags `v1.0.0 v1.1.0 v1.2.0 v1.4.0`, `fsck` exit 0, the tracked files match `tracked.sha256`; `$B/git-original` resolves `main` and the side branch, `fsck` exit 0. The clone was removed.

## Ids

| | Old | New |
|---|---|---|
| `main` (before this evidence commit) | `4895b98f4dd5096da257057403899d23116bcf60` | `b2423e4e75e4715690dbba1f6062c70e5d3cdfaf` |
| remote `main` (force-with-lease) | `f518859acd65a770f7e603cdb9109bab6d2fb3db` | – |
| commits of `main` | 38 | 38 |

Release commits:

| Release | Old commit | New commit | Tag |
|---|---|---|---|
| 1.0.0 | `b7f3b4c5fd0c546e02ebe2f35ffca4dd518da7b8` | `b7f3b4c5fd0c546e02ebe2f35ffca4dd518da7b8` (unchanged) | `1.0.0`, annotated: tag object `ee5cde0e23f87d44769b1818d51fdd45d74e9cb6` → `0f10ddee0f0bfd766e69a527fa5017657c63ca73` |
| 1.1.0 | `ca3432abcd8db41c409066d42304c55f24d9f4cd` | `ca3432abcd8db41c409066d42304c55f24d9f4cd` (unchanged) | `1.1.0`, annotated: tag object `6e967e66accfc3fe52cc8bb42e714628e2f40df0` → `b01ae6a782c3874c29b92da86778d33b1deff148` |
| 1.2.0 | `00bf3d9afe2cf89c7ff9328f6a1318b260cdbc60` | `0b2af36c42350cc99f84dc86aebe6dddaf8f1b3a` | `1.2.0`, lightweight |
| 1.3.0 | `0f5de344fe7399327e244c1c1a91b0d21c7ca87b` | **`d02f468b4ba39fff8085d5d3c4fb61ca9cc4052e`** | none yet: the owner creates `1.3.0` here (RELEASING.md section 5, step 7) |
| 1.4.0 | `f518859acd65a770f7e603cdb9109bab6d2fb3db` | `d4921434e5cfe86a40e97b591eab2193badc40c3` | `1.4.0`, lightweight |

**Unchanged ids:** 3 commits keep their ids (`5b079cd`, the root, plus the 1.0.0 and 1.1.0 commits): they and their ancestors had the expected identities and no term, so filter-repo rewrote them byte-identically. They are clean (the scans above cover them). Consequence for RELEASING.md section 5, step 8: `git ls-remote origin | awk '{print $1}' | grep -F -x -f "$B/old-ids-all.txt"` will match the peeled `refs/tags/1.0.0^{}` and `refs/tags/1.1.0^{}` lines and print "OLD ID STILL PUBLISHED" although nothing uncleaned is published. Compare against `"$B/old-ids-replaced.txt"` instead (old ids that no longer exist in the cleaned history); it must match nothing. Likewise step 9 deletes the old workflow runs of these 3 commits too (harmless).

## Rule files

`rules.txt`, `mailmap`, the control rule, the token and the generator scripts were deleted from `<scratch>` after this commit; only the hashes above stay.
