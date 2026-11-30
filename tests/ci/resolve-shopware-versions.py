"""Shopware versions the CI workflow tests against (.github/workflows/tests.yml, job `versions`).

    python3 -I tests/ci/resolve-shopware-versions.py [--url <packagist p2 url>] [--github-output <file>]

Reads shopware/core's release list from Packagist and picks the newest stable
v6.7.* tag. The minimum stays pinned (MINIMUM, the lowest version composer.json
allows: ~6.7.14) and must exist in the list.

Fails without fallback (exit 1) when the request fails, the answer can't be
read, no stable 6.7 release is found or the minimum is missing. Prints
KEY=value lines (and appends them to --github-output):

    lowest       v6.7.14.0
    newest       the newest stable v6.7.* tag
    static       JSON matrix include list for the PHPStan/unit job
    integration  JSON matrix include list (+ trunk, allowed to fail)

Standard library only.
"""

import argparse
import json
import re
import sys
import urllib.request

PACKAGIST_URL = "https://repo.packagist.org/p2/shopware/core.json"
MINIMUM = "v6.7.14.0"
LINE = (6, 7)
STABLE = re.compile(r"^(\d+)\.(\d+)\.(\d+)\.(\d+)$")


class ResolveError(Exception):
    pass


def fetch_versions(url):
    try:
        with urllib.request.urlopen(url, timeout=30) as response:
            data = json.load(response)
    except Exception as error:  # any network or JSON error: no fallback
        raise ResolveError("could not read {}: {}".format(url, error))
    try:
        entries = data["packages"]["shopware/core"]
    except (KeyError, TypeError):
        raise ResolveError("no shopware/core packages in {}".format(url))
    if not isinstance(entries, list):
        raise ResolveError("unexpected format in {}".format(url))
    versions = {}
    for entry in entries:
        if not isinstance(entry, dict):
            continue
        tag = entry.get("version")
        normalized = entry.get("version_normalized")
        if not isinstance(tag, str) or not isinstance(normalized, str):
            continue
        match = STABLE.match(normalized)
        if match is None:
            continue  # dev, RC, beta
        numbers = tuple(int(part) for part in match.groups())
        if numbers[:2] == LINE:
            versions[tag] = numbers
    return versions


def resolve(url):
    versions = fetch_versions(url)
    if not versions:
        raise ResolveError("no stable Shopware {}.{} release found in {}".format(LINE[0], LINE[1], url))
    if MINIMUM not in versions:
        raise ResolveError("the minimum {} is not in {}".format(MINIMUM, url))
    newest = max(versions, key=lambda tag: versions[tag])

    resolved = [MINIMUM] if newest == MINIMUM else [MINIMUM, newest]
    integration = [{"shopware": tag, "trunk": False} for tag in resolved]
    integration.append({"shopware": "trunk", "trunk": True})

    return {
        "lowest": MINIMUM,
        "newest": newest,
        "static": json.dumps([
            {"php": "8.2", "dependencies": "lowest", "shopware": MINIMUM},
            {"php": "8.3", "dependencies": "highest", "shopware": newest},
            {"php": "8.4", "dependencies": "highest", "shopware": newest},
        ], separators=(",", ":")),
        "integration": json.dumps(integration, separators=(",", ":")),
    }


def main():
    parser = argparse.ArgumentParser(description="Resolve the Shopware versions CI tests against.")
    parser.add_argument("--url", default=PACKAGIST_URL)
    parser.add_argument("--github-output", help="file to append the outputs to ($GITHUB_OUTPUT)")
    arguments = parser.parse_args()

    try:
        outputs = resolve(arguments.url)
    except ResolveError as error:
        print("error: {}".format(error), file=sys.stderr)
        return 1

    lines = ["{}={}".format(key, value) for key, value in outputs.items()]
    print("\n".join(lines))
    if arguments.github_output:
        with open(arguments.github_output, "a", encoding="utf-8") as handle:
            handle.write("\n".join(lines) + "\n")
    return 0


if __name__ == "__main__":
    sys.exit(main())
