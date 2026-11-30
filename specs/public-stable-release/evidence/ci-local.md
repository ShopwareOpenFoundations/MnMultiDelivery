# T4: CI for the public repository, local verification (2026-11-30)

CI on the public repository can only be checked after the owner pushes (T11). Everything below was checked locally on the workflow as written (`.github/workflows/tests.yml`), the version resolver (`tests/ci/resolve-shopware-versions.py`), the skip check (`tests/ci/check-skips.php`) and the build check (`tests/ci/check-builds.php`). Every check was also broken once and seen to fail. Fixtures, JUnit reports and broken copies stayed in the task's scratch area or inside the throwaway container and are not committed.

## Job matrix (as resolved on 2026-11-30)

| Job | Legs | Steps |
|---|---|---|
| `versions` | 1 | `python3 -I tests/ci/resolve-shopware-versions.py --github-output "$GITHUB_OUTPUT"`; no fallback |
| `static` | `v6.7.14.0` lowest deps / PHP 8.2; `v6.7.16.2` highest / PHP 8.3; `v6.7.16.2` highest / PHP 8.4 | asserts installed `shopware/core` (lowest `6.7.14.*`, highest = resolved newest); PHPStan; unit tests with JUnit; skip check (only `WarehouseStrategyParityTest::*` allowed, at least 115 tests) |
| `builds` | 1 | `php tests/ci/check-builds.php` (no Shopware needed) |
| `integration` | `v6.7.14.0`; `v6.7.16.2`; `trunk` (continue-on-error, no version assertion) | setup-extension with `install-storefront: true`; asserts `bin/console --version`; example plugin copied, installed and activated; admin override check; seed (T2's five variables into `$GITHUB_ENV`); integration suite with `--display-skipped --display-incomplete --log-junit`; skip check (nothing allowed, at least 15 tests); JUnit artifact (7 days) |
| `tag-check` | tag runs only | tag (`1.0.0` style, trigger `[0-9]+.[0-9]+.[0-9]+`) = `composer.json` `version`, `CHANGELOG.md` has `## <version>` |

Kept from the 1.4.0 workflow (green on GitHub): PHP legs, the `composer update` line, the admin override check path, the seed into `$GITHUB_ENV`, the integration working directory. Added: `versions`, version assertions, skip checks, example plugin, `install-storefront`, `builds`, `tag-check`, `permissions: contents: read`, tag trigger without `v`, SHA pins.

Pinned actions (SHAs read with `git ls-remote` on 2026-11-30): `actions/checkout` v6.1.0 `d23441a…`, `shivammathur/setup-php` 2.37.2 `f3e473d…`, `actions/upload-artifact` v6.0.0 `b7c566a…`, `shopware/github-actions/setup-extension` `main` = `8e9ec53…` (no tags in that repository). These are the releases already proven green on GitHub by the sibling's public CI; newer ones exist (checkout v7.0.1, upload-artifact v7.0.2, setup-php 2.40.0) and are a follow-up after the first green public run. Still floating, stated in the workflow: setup-extension's nested `shopware/setup-shopware@main` and `shopware/github-actions/shopware-version@main`.

Test-count floors: unit 115 (121 tests on 2026-11-30); integration 15 (8 tests today: 7 in `SplitCartTest`, 1 in `OrderConversionTest`; T5 adds 8 and T6 adds 2, so 18 at 2.0.0; T9 raises the floor to the final count). The integration floor is set for the 2.0.0 content: on a commit without T5/T6 the integration skip check would fail with "Too few tests".

No German-domain step: no test of this plugin checks German texts through a storefront domain.

## Static legs in a throwaway container

A single `php:8.2-cli` container (PHP 8.2.36, image default `zend.assertions => 1`, no ini change), Composer 2.11.1 copied out of `composer:2`, extensions `intl gd zip pdo_mysql bcmath` added with `docker-php-ext-install`, no published ports, removed afterwards. The plugin was copied in with tar (no `.git`, `specs/`, `knowledge/`, `vendor/`, `docs/images`, `docs/video`). `vendor/` and `composer.lock` deleted between the legs.

| Leg | Installed | PHPStan (`composer phpstan -- --no-progress`) | Unit (`composer test`, `zend.assertions=1`) | Skip check |
|---|---|---|---|---|
| `composer update --prefer-lowest` | `shopware/core` 6.7.14.0, PHPStan **2.1.0**, PHPUnit 11.5.50 | `[OK] No errors` (before and after adding the new `tests/ci/*.php`) | OK, 121 tests, 250 assertions, 8 skipped (parity) | exit 0, 8 allowed, 0 unexpected |
| `composer update` (highest) | `shopware/core`, `shopware/storefront` 6.7.16.2, PHPStan 2.3.7, PHPUnit 11.5.58 | `[OK] No errors` (before and after the new scripts) | OK, 121 tests, 250 assertions, 8 skipped | exit 0 |

Result: unlike the sibling, PHPStan's lowest version (2.1.0) already reports 0 errors here, so `require-dev` stays `^2.1` (no `composer.json` change); no unit test depends on `zend.assertions=-1` (the two `EntitySearchResult` stubs, in `SplitDeliveryProcessorTest` and `ConfirmPageSubscriberTest`, use empty or matching collections, so core's entity-name assertion holds), so no test changed. The workflow's version assertion (`Composer\InstalledVersions::getVersion("shopware/core")`) printed `6.7.14.0` on the lowest leg.

## actionlint

`rhysd/actionlint:latest` 1.7.12 (runs shellcheck on every `run:`), `--network none`, workflow piped in with tar:

| Run | Result |
|---|---|
| `.github/workflows/tests.yml` | exit 0, no findings |
| Break: scratch copy with `needs.versions.outputs.integraton` and unquoted `[ $TAG = $version ]` | exit 1: `property "integraton" is not defined in object type {integration: string; lowest: string; newest: string; static: string}`, shellcheck SC2086 twice |

## Version resolver (host, `python3 -I`, Python 3.9)

| Run | Result |
|---|---|
| Packagist (live) | exit 0: `lowest=v6.7.14.0`, `newest=v6.7.16.2`; static legs 14.0/16.2/16.2; integration `v6.7.14.0`, `v6.7.16.2`, `trunk` (`trunk: true`) |
| `--github-output <file>` | exit 0, the same 4 lines appended |
| Unreachable URL (`https://repo.packagist.invalid/…`) | exit 1: `could not read …: nodename nor servname provided` |
| Answer with only 6.6, 6.8 and a 6.7 RC | exit 1: `no stable Shopware 6.7 release found` |
| Answer without `shopware/core` | exit 1: `no shopware/core packages` |
| Answer without `v6.7.14.0` | exit 1: `the minimum v6.7.14.0 is not in …` |
| Answer with `v6.7.17.0` (and `6.7.17.1-RC1`) | exit 0: newest `v6.7.17.0`, RC ignored |
| Answer with only `v6.7.14.0` | exit 0: one integration leg plus trunk (no duplicate leg) |

## Skip check (in the throwaway container)

Source: the real unit JUnit reports of both legs above (121 tests, 8 skipped, all `WarehouseStrategyParityTest`, data sets in the `name` attribute). Derived fixture: one `DeliveryPlanTest` case marked skipped.

| Run | Allow list | Result |
|---|---|---|
| A: real report | `WarehouseStrategyParityTest::*`, `--min-tests 115` | exit 0: 121 tests, 8 skipped, 8 allowed |
| B: one extra skip | same | exit 1: `DeliveryPlanTest::testManualGroupsGetUniqueIds` listed |
| C: real report | none (as the integration job) | exit 1: 8 unexpected |
| D: real report | allowed, `--min-tests 200` | exit 1: `Too few tests: 121, expected at least 200` |
| E: missing file | – | exit 2 |

`check-skips.php` is the sibling's file; only the docblock examples name this plugin's tests (body identical, `diff` checked).

## Builds rebuilt and recorded (tier-app, shop lock held 13:27–13:28)

Before the build, the 16 source files under `src/Resources/app/{administration,storefront}/src` in tier-app's `custom/plugins/MnMultiDelivery` (2.0.0, synced by T2) had the same SHA-256 as the working tree.

| Step | Result |
|---|---|
| `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 bin/build-administration.sh` | exit 0; `public/administration/.vite/{entrypoints,manifest}.json`, `assets/mn-multi-delivery-gLkdwNJs.js`, `assets/mn-multi-delivery-gLReHJxI.css` rewritten |
| `bin/build-storefront.sh` | exit 0, `MnMultiDelivery: Compiled successfully`; `dist/storefront/js/mn-multi-delivery/mn-multi-delivery.js` rewritten |
| Outputs copied into the repository | byte-identical to the committed builds (`git diff` empty): the committed 1.3.0/1.4.0 builds already matched their sources (no JS source changed since 1.3.0) |
| Storefront after the build | 200 |

## Build check (`tests/ci/check-builds.php`, throwaway container)

| Run | Result |
|---|---|
| No hash recorded yet | exit 1: `No recorded hash in src/Resources/app/build-sources.sha256` |
| `--write` | 16 source files, hash `45b961a7…72dc` recorded |
| Check | exit 0: `builds recorded for these sources, outputs present` |
| Break: one byte appended to `mn-multi-delivery.plugin.js` | exit 1: `Sources changed since the last recorded build` |
| Break: one byte changed in the admin `en-GB.json` snippet | exit 1 (same message) |
| Break: a new empty source file | exit 1 (same message, 17 files) |
| Break: admin asset named in the manifest missing | exit 1: `administration build file missing or empty: …gLkdwNJs.js` |
| Break: storefront bundle missing | exit 1: `storefront build missing or empty: …` |
| All breaks reverted | exit 0 |
| Unknown argument | exit 2 with usage |
| Fresh copy of the working tree with the recorded file | exit 0 |

**Portability (review follow-up).** The file set is the git-tracked files of the source directories when the plugin directory is in a git work tree (CI checkout, clones; `git ls-files -z --full-name`, the repository prefix removed), else a file system walk. Paths always use `/`. OS and editor leftovers (`._*`, `.DS_Store`, `*.orig`, `*.rej`, `*.swp`, `*.swo`, `*~`, `.#*`) never count. `--write` needs a git work tree and refuses while untracked files are in the source directories. Checked in a second throwaway `php:8.2-cli` container with git 2.47.3 and a copy of the repository including `.git`:

| Run | Result |
|---|---|
| Git mode, current tree | exit 0, 16 files, same hash `45b961a7…72dc` |
| Git mode with `._x.js`, `main.js.orig`, `.main.js.swp` present | exit 0, same hash |
| `--write` with only those leftovers untracked | exit 0, hash file byte-identical |
| `--write` with an untracked `new.js` | exit 2, file listed, hash file unchanged |
| Check, git mode, untracked `new.js` | exit 0 (tracked set only) |
| One byte appended to `mn-multi-delivery.plugin.js`, git mode | exit 1 |
| No `.git` (file system walk), leftovers present | exit 0, same hash |
| One byte appended, no `.git` | exit 1 |
| `--write` without `.git` | exit 2 |
| Untracked `new.js`, no `.git` | exit 1 (17 files) |
| `--root` from another directory | exit 0, same hash |
| Plugin as a subdirectory of an outer repository | exit 0, same hash |

PHPStan level 8 (`treatPhpDocTypesAsCertain: false`) on `tests/ci/*.php`, standalone, with 2.1.0 (lowest leg) and 2.3.7 (newest): no errors. Break: a copy where `mnCheckBuildsInWorkTree()` returns `?string` gives `should return bool`. actionlint again: exit 0.

The hash covers what the builds are made from (JS, Twig, SCSS, snippets); SCSS of the storefront is compiled by `theme:compile` in the shop, so a SCSS-only change needs `--write` without a functional rebuild. PHPStan (both legs) covers the new `tests/ci/*.php` with no errors.

## Last run on the shared working tree

After the other tasks' in-progress changes (T2, T7) were in the working tree: lowest leg PHPStan no errors; unit 122 tests, 8 skipped, skip check exit 0 (floor 115).

## Not verifiable before the push (T11)

Every job on GitHub Actions: setup-extension with `install-storefront: true` on 6.7.14.0 and the newest 6.7, the example plugin's install in the CI shop (Shopware checks its `mnaczenski/multi-delivery ^2.0` requirement against the plugin's composer name and version), the integration skip check in the CI shop (the existing tests still pick products with `IntegrationTestCase::product()` and skip when none matches), `APP_ENV=test` in the CI shop (tier-app runs `dev`), the tag trigger and tag check.
