# T3 evidence: release tooling (term list, scanner, rewrite verifier, binary check)

Recorded 2026-11-30 on the host (macOS, `python3` 3.9, `git` 2.50, `git-filter-repo` 2.47.0 system install). Repository at `21af794` (T1 committed; T3's files uncommitted; T2 working in parallel). No term appears in this file: references are named by category only. Scratch paths are written as `<scratch>`; the control token is described by its property only.

## Term list (Open question 6)

`~/.config/mn-release-terms/multi-delivery/{terms.tsv,key}` (directory 0700, files 0600), byte-identical copies of the shared list and key; the shared files are untouched. 17 rows, 16 distinct terms, 11 categories (shop-name 1, workspace-dir 1, storefront-domain 4, theme-name 2, server-host 1, ssh-alias 1, server-path 3, backup-path 1, server-ip 1, client-ip 0, commit-host 1, commit-domain 1). `check-terms.py table` output equals the sibling's table row for row; `RELEASING.md` carries it.

**Review against this repository for terms the shared list lacks.** Every text object in the object database (`main`, its tags, the local-only side branch, unreachable objects, commit messages) was searched for domains, absolute paths, e-mail addresses, SSH/rsync commands, plugin-like names, container names, IPv6-like strings and deploy wording, with every known term redacted before printing; the images' PNG chunks and the video's container metadata were read.

| Looked for | Found | Decision |
|---|---|---|
| domains | only public ones (Shopware, GitHub, Packagist, Anthropic, W3C, semver, example.com) | nothing to add |
| absolute paths | the test-shop lock and dockware paths, the term-list and backup locations of this feature, one local path containing the workspace directory (already a term) | nothing to add |
| e-mail addresses | the expected address, the machine-generated address (covered by commit-host/commit-domain), the stash placeholder, action references, the seed's example address | nothing to add |
| IPv4 / IPv6 | no unlisted IPv4 (`ipv4-unlisted` 0), no IPv6 | nothing to add |
| other plugin names | the owner's own plugins (one of them named once, in a line that already contains the shop name) and SwagCommercial | not added: they don't identify the shop and there is no category for them; T10's contextual rule for that line should drop the name |
| deploy wording | sentences about the live shop's database, order counts, plugin state and deploy method, each in a line that already contains the shop name | no term; rewritten by T10's contextual rules |
| storefront domains, theme names, server host, paths, backup path, server address | none in any object | – |
| PNG text chunks (6 images) | none (only `IHDR`, `IDAT`, `IEND`) | – |
| video metadata | container brand and encoder tags only | – |

Result: **no addition** to the term list; the table stays equal to the sibling's.

## Inventory of the current repository

`python3 -I tests/release/check-terms.py inventory` (exit 0, informational; the side branch and the old remote-tracking refs are still present):

```
TERMS	17 terms in 11 categories (plaintext list outside the repository, hashes match RELEASING.md)
SUMMARY	files	files scanned 396	hits 42	compressed (not scanned, flagged) 0
SUMMARY	files	shop-name	hits 20	locations 14
SUMMARY	files	ssh-alias	hits 20	locations 14
SUMMARY	files	workspace-dir	hits 2	locations 2
SUMMARY	history	commits scanned 19	hits 1953	compressed (not scanned, flagged) 0
SUMMARY	history	commit-domain	hits 14	commits 7
SUMMARY	history	commit-host	hits 14	commits 7
SUMMARY	history	shop-name	hits 962	commits 8
SUMMARY	history	ssh-alias	hits 962	commits 8
SUMMARY	history	workspace-dir	hits 1	commits 1
SUMMARY	objects	objects scanned 1018	hits 1939	compressed (not scanned, flagged) 0
SUMMARY	objects	commit-domain	hits 36	locations 11
SUMMARY	objects	commit-host	hits 42	locations 12
SUMMARY	objects	shop-name	hits 930	locations 222
SUMMARY	objects	ssh-alias	hits 930	locations 222
SUMMARY	objects	workspace-dir	hits 1	locations 1
SUMMARY	inventory	total hits 3934 (informational; files/history/objects fail on any hit)
```

shop-name and ssh-alias are the same term (same hash), so each of those hits is counted in both categories.

Against the architecture's known categories:

- **Files at HEAD: 7 files** (each as `HEAD:` and `worktree:`, 14 locations): `docs/system/modules/{extension-surface,separate-orders,storefront-store-api}.md`, `knowledge/decisions/ADR-0006…`, `ADR-0007…`, `ADR-0008…`, `ADR-0011…`; shop name in 10 lines, workspace directory in 1 line. As known.
- **History of `main` (13 commits): one commit's added lines** (`f518859`: the same 10 + 1 lines); **7 commit identities** (`00bf3d9`, `126ac9e`, `73d957e`, `0f5de34`, `edaf04e`, `715ef81`, `f518859`, author and committer each); no commit message, path or tag object on `main` contains a term. As known.
- **Side branch** (7 commits, separate root): the rest of the history hits: shop name in content and paths of 7 commits and in the messages of 3 commits (4 message lines; the architecture's "4 commit messages" counted lines). Not published (Open question 5).
- **Object database:** 227 objects with hits: 14 reachable from `main`/tags (7 commits, 7 blobs), 212 only from the side branch, 1 unreachable commit (a dropped stash from 2026-11-05 with the machine address). Local metadata: reflogs of `HEAD`, `main`, the side branch and the remote-tracking refs (machine address; shop name in the side branch's reflog). All local only; a single-branch `--no-local` clone carries none of them (see the trial run: 584 objects, no machine address, no side-branch content).
- **Nothing unexpected:** no storefront domain, theme name, server host, path, backup path or address; no `ipv4-unlisted`; no compressed content flagged.

## check-terms.py (copied)

Diff to the sibling's file: the docstring's feature id (`FEAT-0001`) and the default term location (`~/.config/mn-release-terms/multi-delivery/`, also in the docstring). Nothing else changed.

Break runs on a synthetic repository (`git archive HEAD` of `src/`, `README.md`, `LICENSE`, `composer.json`, plus a file with the allowed IPv4 shapes; commits as `m.naczenski@shopware.com`). Terms were read from the term file by the driver, never printed; the driver asserted that no term appeared in any tool output (`<scratch>/tools/break_terms.py`, no terms in it).

| Run | Mode | Exit | Result |
|---|---|---|---|
| clean base | files / history / objects / idents | 0 / 0 / 0 / 0 | `hits 0` each (allowed addresses not reported), `wrong identities 0` |
| theme name in upper case in the working tree, uncommitted | files | 1 | theme-name (+ shop-name, ssh-alias: the theme name contains the shop name) |
| same | history | 0 | not committed |
| shop name committed in a file, file deleted in the next commit | files | 0 | not at HEAD |
| same | history | 1 | shop-name, ssh-alias |
| same | objects | 1 | the blob |
| shop name in a commit message | history | 1 | `commit …:message` |
| those three commits dropped (`reset --hard`, reflog expired) | history | 0 | unreachable |
| same | objects | 1 | the unreachable blob and commits, plus `gitdir:COMMIT_EDITMSG` |
| after `gc --prune=now` | objects | 1 | only `gitdir:COMMIT_EDITMSG` (the last commit message stays in the git directory) |
| after removing `.git/COMMIT_EDITMSG` | objects | 0 | – |
| author email `someone@example.org` | idents | 1 | `wrong identities 1` (commit) |
| + annotated tag with tagger `other@example.org` | idents | 1 | `wrong identities 2` (commit and tagger) |
| term file inside the scanned work tree | files | 2 | `REFUSED term file lies inside the scanned repository` |
| term file mode 0644 | files | 2 | `REFUSED term file is accessible by group or others (mode 644)` |
| term list with comments only | files | 2 | `REFUSED term list is empty` |
| `RELEASING.md` with one hash row removed | files | 2 | `REFUSED term list and RELEASING.md differ` |
| `RELEASING.md` with an extra hash row | files | 2 | refused, same |
| different key | files | 2 | refused, same |

On the real history (single-branch clone of `main`): `idents --expect m.naczenski@shopware.com` exit 1, `wrong identities 14` (7 commits × author/committer), the address printed as `M.Naczenski@<commit-host>.<commit-domain>`.

The synthetic repository was deleted by the driver.

## verify-rewrite.py (adapted)

Changes against the sibling's verifier:

- **Old side = `main` + tags:** only `refs/heads/<branch>` (default `main`) and `refs/tags/*` of `--old` are compared; other old branches are ignored and counted (`INPUT … other old branches ignored`). The intended old side is a `--single-branch` clone of the backup.
- **Tag-name mapping** `--tag-rename old:new` with filter-repo's semantics (default `v:`, `v1.0.0` → `1.0.0`); every old tag must exist under the new name on the mapped commit, no other ref may exist; **annotated tags** compared (target = mapped commit, name header = new name, tagger name and date unchanged, tagger email = expected, message = message rules(old message), no id translation, as filter-repo does); **lightweight stay lightweight** (a type change fails `tags`).
- **Allowed changed paths** `specs/`, `knowledge/`, `docs/system/`, `CLAUDE.md`, `README.md` (narrower than the sibling's `docs/`).
- **HEAD check** on the branch: the new `main` is the mapped old `main` and `HEAD` points at it.
- **Positive control by property:** no literal token in the tool or in `RELEASING.md`. With `--positive-control` the new `control-effect` check requires that the neutral rule changed at least one blob and at least one commit message and no blob outside the allowed paths in any commit (so a control that changes nothing, or a token that also sits in code or tools, fails). An `INFO history changes` line reports the same counts in every run.
- **History paths and messages (review round 2):** `history-paths` fails in every run (not only with `--positive-control`) for any path whose blob the rules changed in any commit outside the allowed paths, also content a later commit removed, so a too-broad contextual rule that rewrote code in an old release no longer passes because the code is gone at `main`. Every commit message the rules changed is listed as `MESSAGE commit <old> -> <new> … <categories>`, every annotated-tag message as `MESSAGE tag <old name> -> <new name> … <categories>` (follow-up after approval) (no message on `main` contains a term today, so each listed message must be explained in T10's evidence). `control-effect` keeps only the "changed at least one blob and one message" part.

### Trial run against the real filter-repo (positive control)

Re-run in review round 2 on the repository at `68f7802` (15 commits on `main`). Old side: `git clone --no-local --single-branch --branch main <repository>` (tags `v1.0.0`, `v1.1.0` annotated, `v1.2.0`, `v1.4.0` lightweight). Control token picked at run time by a script (`<scratch>/tools/pick_token.py`, written to a 0600 file, not printed): occurs in one commit message of `main` and, across the history of `main`, only in 14 files under `docs/system/`, `knowledge/`, `specs/` and `CLAUDE.md` (round 1 at `21af794`: 13 files; T2's new evidence file also contains it, so the token choice drifts as expected and is never written down). Mailmap generated from the history (1 line: machine address → expected address). Then on a second single-branch clone:

```sh
git filter-repo --replace-text neutral.txt --replace-message neutral.txt --mailmap mailmap \
  --tag-rename v: --prune-empty never --prune-degenerate never
```

filter-repo removed the clone's remote and its remote-tracking ref; refs afterwards: `main`, `1.0.0` and `1.1.0` (tag objects), `1.2.0` and `1.4.0` (commits).

`verify-rewrite.py --old <old> --new <control> --commit-map … --rules neutral.txt --message-rules neutral.txt --expect-email m.naczenski@shopware.com --tag-rename v: --positive-control`: exit 0.

```
INPUT	old commits 15 (main + 4 tags; 0 other old branches ignored), new commits 15, blob rules 1, message rules 1, tag rename v<x> -> <x>
SKIP	term-rules	positive control: term rules not required (informational, not a pass)
PASS	count	15 commits, all mapped
PASS	order	15 commits in the same order
PASS	parents	15 commits
PASS	names	15 commits
PASS	dates	15 commits
PASS	emails	15 commits
PASS	headers	15 commits
PASS	messages	15 commits
PASS	paths	2367 path entries
PASS	blobs	2367 blob entries (316 distinct old blobs)
PASS	refs	5 branch/tags (0 other old branches ignored)
PASS	tags	4 tags (2 annotated, 2 lightweight)
PASS	head	1 main mapped, HEAD on it
CHANGED	… 14 paths under docs/system/, knowledge/, specs/ and CLAUDE.md, 1–2 lines each, rule (no listed term)
PASS	allowed-paths	14 changed paths at HEAD
MESSAGE	commit f518859acd65 -> 05b1cd6c786d	message changed by the rules	rule (no listed term)
PASS	history-paths	14 path(s) with a blob changed by the rules in some commit, all under allowed paths; 1 commit message(s) changed (listed as MESSAGE)
PASS	control-effect	14 path(s) and 1 message(s) changed by the control
RESULT	PASS
```

This confirms against the real tool: regex rules with inline `(?i)`, the mailmap on authors and committers, `--tag-rename v:` on annotated (ref and name header) and lightweight tags, taggers kept, extra headers kept, count unchanged with `--prune-empty never --prune-degenerate never`. On the control clone of round 1 `check-terms.py idents` reported `wrong identities 0` (15 commits/tags) and `objects` scanned 584 objects with only the known 7 files' lines left (the neutral rule doesn't remove terms; no machine address, no side-branch content).

### Break runs of the verifier

| Run | Rewrite | Verified with | Exit | Result |
|---|---|---|---|---|
| one extra rule (tampered blob) | neutral rule + one rule changing a value in `composer.json` | neutral rule, `--positive-control` | 1 | `FAIL blobs` 30 (both `composer.json` files in 15 commits), `FAIL allowed-paths` 2 |
| too-broad rule rewriting code in an old release only | neutral rule + one rule changing a sentence of the Store API schema in `src/` that the 1.0.0 commit added and the 1.1.0 commit removed (so it's gone at `main`) | the same two rules (the verifier is given exactly the rules used), with and without `--positive-control` | 1 / 1 | blobs, allowed-paths and all other checks PASS; `FAIL history-paths`: `src/Resources/Schema/StoreApi/components/schemas/MnMultiDelivery.json changed by the rules in commit b7f3b4c5fd0c … outside specs/, knowledge/, docs/system/, CLAUDE.md, README.md`. Before round 2 this run would have passed (only an `INFO` line) |
| too-broad message rule (follow-up after approval, repository at `7eadd37`, 18 commits) | neutral rule + a message rule matching the 1.0.0 release title, so it also changes the annotated `v1.0.0` tag message | the same rules, `--positive-control` | 0 | `RESULT PASS` (the rules are what was applied), and the change is visible: `MESSAGE tag v1.0.0 -> 1.0.0 … rule (no listed term)` next to the two changed commit messages; `history-paths` summary `2 commit message(s) and 1 tag message(s) changed`. Before this follow-up a changed tag message was compared but not listed. The positive control on the same state still passes with `0 tag message(s) changed` |
| wrongly renamed tags | `--tag-rename v:x` | `--tag-rename v:` | 1 | `FAIL refs` 8: `1.0.0`–`1.4.0` missing, `x1.0.0`… extra |
| tags not renamed | no `--tag-rename` | `--tag-rename v:` | 1 | `FAIL refs` 8: new names missing, `v*` extra |
| tag objects changed | control clone; `1.0.0` re-created with tagger `other@example.org`, `1.2.0` re-created annotated | `--tag-rename v:` | 1 | `FAIL tags`: tagger email of `1.0.0`; `1.2.0` commit in the old repository, tag in the new one |
| control changes nothing | rule that matches nothing | `--positive-control` | 1 | `FAIL control-effect`: no blob, no message changed |
| neutral rule as a real run | control clone | without `--positive-control` | 1 | `FAIL term-rules` (every term lacks its rule) |
| rules file inside the new repository | – | – | 2 | `REFUSED rules file lies inside the new repository` |
| malformed `--tag-rename` | – | – | 2 | `REFUSED --tag-rename needs <old prefix>:<new prefix>` |

`idents` on the tag-object break-run clone: exit 1, `IDENT tag … tagger other@example.org`, `wrong identities 1`.

All scratch clones, the mailmap, the token file and the rule files were deleted after the runs. All break runs above were re-run in review round 2 with the changed verifier, each with the same result (counts at 15 commits). The `check-terms.py` break runs were re-run too (`check-terms.py` unchanged): 22 rows as expected, no term in any output. Nothing was pushed; no remote was added, removed or changed in the repository.

## Binary check (images and demo video)

Every image in `docs/images/` was viewed (each path has one blob in the whole history of `main`, so HEAD covers the history). The demo video (51 s) was sampled at one frame every 3 seconds (17 frames) with `ffmpeg` in a throwaway `alpine` container (`--rm`, no published ports, video piped in, frames piped out as tar into the scratch area); the frames were viewed and deleted.

| File | Result (by category) |
|---|---|
| `admin-order-deliveries.png` | **hit: shop-name** (administration header; a sales channel named after the shop in the sidebar) |
| `admin-rule-builder-debug.png` | **hit: shop-name** (same places) |
| `admin-rule-builder.png` | **hit: shop-name** (same places) |
| `admin-settings.png` | **hit: shop-name** (same places) |
| `demo-video.png` | no reference (planner and cart detail with a play button; no header) |
| `planner-manual.png` | no reference (planner only) |
| `multi-delivery-demo.mp4` | **hit: shop-name** in the storefront logo in the header of the cart and checkout frames (about the first 12 s); the storefront also uses the live shop's furniture theme look and its product numbers use a prefix tied to one of the shop's storefronts (no term matches it). Remaining frames: planner, cart and summary without header |

The test storefront these were recorded in is the owner's local test shop, which carries the live shop's name and theme. No storefront domain, server data or IP address is visible in any frame or image.

**Owner decision (2026-11-30, `specs/public-stable-release/prd.md` decision log, architecture commit `68f7802`):** the four `docs/images/admin-*.png` screenshots and `docs/video/multi-delivery-demo.mp4` are accepted as they are (shop-name category in pixels only). The rewrite doesn't touch `docs/images/` or `docs/video/`; `RELEASING.md` R1 states the exception, and the visual check applies to images and videos added or changed after the decision.

## This feature's own files

`python3 -I tests/release/check-terms.py files RELEASING.md tests/release specs/public-stable-release` after writing this file (review round 2): exit 0.

```
TERMS	17 terms in 11 categories (plaintext list outside the repository, hashes match RELEASING.md)
SUMMARY	files	files scanned 15	hits 0	compressed (not scanned, flagged) 0
```
