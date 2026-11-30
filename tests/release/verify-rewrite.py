#!/usr/bin/env python3
"""Rewrite verifier (FEAT-0001 R3, R4 local refs).

Compares the uncleaned repository (old side: a ``--single-branch`` clone of
the backup, i.e. ``main`` and the tags reachable from it) with the history
rewritten by ``git filter-repo --replace-text <rules> --replace-message
<rules> --mailmap <mailmap> --tag-rename v:`` and proves that the rewrite
changed nothing but the rule matches, the commit and tagger emails and the tag
names. filter-repo itself is not needed: the rules are re-applied with
filter-repo's semantics (all literal rules first, then the regex rules, in file
order; binary blobs, i.e. a NUL byte in the first 8 KiB, stay unchanged;
commit ids in commit messages translated through the commit map; tag messages
get the message rules but no id translation).

    python3 -I tests/release/verify-rewrite.py --old <single-branch clone> --new <rewritten repo> \
        --commit-map <new>/.git/filter-repo/commit-map --rules <rules.txt> \
        [--message-rules <rules.txt>] --expect-email <email> \
        [--branch main] [--tag-rename v:] [--positive-control] \
        [--terms FILE --key FILE --releasing FILE]

Only ``refs/heads/<branch>`` and ``refs/tags/*`` of the old side are compared
(other branches of the old side are ignored and counted). Checks: commit
count, order and parents (through the commit map); per commit author/committer
names and dates, both emails = expected, message = rules(old message); per
commit the same paths and modes and every blob = rules(old blob); the branch
points at the mapped commit; every old tag ``<old><x>`` exists as
``<new><x>`` (``--tag-rename old:new`` as in filter-repo; ``v:`` turns
``v1.0.0`` into ``1.0.0``) and no other tag exists; an annotated tag stays
annotated (tag name header = new name, target = mapped commit, tagger name and
date unchanged, tagger email = expected, message = message rules(old
message)) and a lightweight tag stays lightweight. Lists the HEAD differences
per path by category (term list, see check-terms.py) and fails when a changed
path lies outside specs/, knowledge/, docs/system/, CLAUDE.md, README.md
("re-run the suite"). ``history-paths`` fails, in every run, for any path
whose blob the rules changed in any commit (also content removed later)
outside those paths; every commit and annotated-tag message the rules changed
is listed (``MESSAGE``, by category).

``--positive-control`` (neutral-rule run with a token picked at run time, see
RELEASING.md): the term-rule check is skipped (SKIP) and ``control-effect``
requires that the control changed at least one blob and one commit message
(``history-paths`` keeps it under the allowed paths), so a control that
changes nothing can't pass.

Exit codes: 0 = all checks pass, 1 = a check failed, 2 = refused.
Never prints a term or a rule; term occurrences in printed paths become
``<category>``.
"""

import collections
import difflib
import hashlib
import importlib.util
import os
import re
import subprocess
import sys

ALLOWED_PREFIXES = ('specs/', 'knowledge/', 'docs/system/')
ALLOWED_TEXT = 'specs/, knowledge/, docs/system/, CLAUDE.md, README.md'
ALLOWED_FILES = ('CLAUDE.md', 'README.md')
HASH_RE = re.compile(rb'(\b[0-9a-f]{7,40}\b)')
MAX_DETAILS = 20


def load_check_terms():
    path = os.path.join(os.path.dirname(os.path.realpath(__file__)), 'check-terms.py')
    spec = importlib.util.spec_from_file_location('check_terms', path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


ct = load_check_terms()
Refused = ct.Refused


def git(repo, *args):
    return ct.git(repo, *args)


def parse_rules(path):
    """Parse a filter-repo --replace-text/--replace-message file."""
    literals, regexes = [], []
    with open(path, 'rb') as handle:
        for line in handle:
            line = line.rstrip(b'\r\n')
            replacement = b'***REMOVED***'
            if b'==>' in line:
                line, replacement = line.rsplit(b'==>', 1)
            if line.startswith(b'regex:'):
                regexes.append((re.compile(line[6:]), replacement))
            elif line.startswith(b'glob:'):
                raise Refused('rules file: glob rules are not supported by the verifier; use regex:')
            else:
                if line.startswith(b'literal:'):
                    line = line[8:]
                if not line:
                    continue
                literals.append((line, replacement))
    if not literals and not regexes:
        raise Refused('rules file %s has no rules' % os.path.basename(path))
    return literals, regexes


def apply_rules(rules, data):
    literals, regexes = rules
    for literal, replacement in literals:
        data = data.replace(literal, replacement)
    for regex, replacement in regexes:
        data = regex.sub(replacement, data)
    return data


def blob_sha(data):
    return hashlib.sha1(b'blob %d\0' % len(data) + data).hexdigest()


def read_commit_map(path, old_commits):
    mapping = {}
    with open(path) as handle:
        for line in handle:
            parts = line.split()
            if len(parts) != 2 or parts[0] == 'old':
                continue
            mapping[parts[0]] = parts[1]
    if not mapping:
        raise Refused('commit map is empty')
    return mapping


IDENT_RE = re.compile(rb'^(.*) <(.*)> (\d+ [+-]\d{4})$')


def parse_commit(data):
    header, _sep, message = data.partition(b'\n\n')
    fields = collections.OrderedDict()
    parents = []
    other = []
    lines = header.split(b'\n')
    index = 0
    while index < len(lines):
        line = lines[index]
        key, _sp, value = line.partition(b' ')
        # continuation lines (gpgsig, mergetag) start with a space
        while index + 1 < len(lines) and lines[index + 1].startswith(b' '):
            index += 1
            value += b'\n' + lines[index]
        if key == b'parent':
            parents.append(value.decode())
        elif key in (b'tree', b'author', b'committer'):
            fields[key] = value
        else:
            other.append((key, value))
        index += 1
    author = IDENT_RE.match(fields[b'author'])
    committer = IDENT_RE.match(fields[b'committer'])
    return {
        'tree': fields[b'tree'].decode(),
        'parents': parents,
        'author': (author.group(1), author.group(2), author.group(3)),
        'committer': (committer.group(1), committer.group(2), committer.group(3)),
        'other': other,
        'message': message,
    }


def parse_tag(data):
    header, _sep, message = data.partition(b'\n\n')
    fields = {}
    for line in header.split(b'\n'):
        key, _sp, value = line.partition(b' ')
        fields[key] = value
    tagger = IDENT_RE.match(fields.get(b'tagger', b''))
    return {
        'object': fields.get(b'object', b'').decode(),
        'type': fields.get(b'type', b''),
        'tag': fields.get(b'tag', b''),
        'tagger': (tagger.group(1), tagger.group(2), tagger.group(3)) if tagger else None,
        'message': message,
    }


def parse_rename(value):
    if value is None or value == '':
        return None
    if ':' not in value:
        raise Refused('--tag-rename needs <old prefix>:<new prefix> (as filter-repo)')
    return tuple(value.split(':', 1))


def renamed_tag(name, rename):
    """filter-repo's _do_tag_rename on a full ref name."""
    if rename is None:
        return name
    old = 'refs/tags/' + rename[0]
    if name.startswith(old):
        return name.replace(old, 'refs/tags/' + rename[1], 1)
    return name


def refs_of(repo, *patterns):
    """{refname: (objectname, objecttype, peeled commit)} of the given patterns."""
    out = git(repo, 'for-each-ref', '--format=%(refname) %(objectname) %(objecttype) %(*objectname)',
              *patterns).decode()
    result = {}
    for line in out.splitlines():
        parts = line.split()
        result[parts[0]] = (parts[1], parts[2], parts[3] if len(parts) > 3 else parts[1])
    return result


class Verifier:
    def __init__(self, args, scanner):
        self.args = args
        self.scanner = scanner
        self.failures = collections.Counter()
        self.details = collections.Counter()

    def fail(self, check, detail):
        self.failures[check] += 1
        self.details[check] += 1
        if self.details[check] <= MAX_DETAILS:
            print('FAIL\t%s\t%s' % (check, self.scanner.redact(detail)))

    def result(self, check, passed_count, unit):
        if self.failures[check]:
            print('FAIL\t%s\t%d problem(s)%s' % (check, self.failures[check],
                  ' (first %d shown)' % MAX_DETAILS if self.failures[check] > MAX_DETAILS else ''))
        else:
            print('PASS\t%s\t%d %s' % (check, passed_count, unit))


def ls_tree(repo, tree, cache):
    if tree not in cache:
        entries = {}
        for mode, kind, sha, path in ct.ls_tree(repo, tree):
            entries[path] = (mode, kind, sha)
        cache[tree] = entries
    return cache[tree]


def translate_hashes(message, seen_short, mapping):
    def repl(match):
        old = match.group(1)
        text = old.decode()
        # like filter-repo: only commits processed before this one are known
        if text in mapping and text in seen_short.get(text[:7], ()):
            return mapping[text][:len(text)].encode()
        candidates = [c for c in seen_short.get(text[:7], ()) if c.startswith(text)]
        if len(candidates) != 1:
            return old
        return mapping[candidates[0]][:len(text)].encode()
    return HASH_RE.sub(repl, message)


def allowed(path):
    return path.startswith(ALLOWED_PREFIXES) or path in ALLOWED_FILES


def term_rule_pattern(term):
    """The one accepted form of a term rule: regex:(?i)<re.escape(term)>."""
    return b'(?i)' + re.escape(term.text).encode('ascii')


def check_term_rules(v, terms, rules, label):
    patterns = [regex.pattern for regex, _replacement in rules[1]]
    literals = [literal.lower() for literal, _replacement in rules[0]]
    seen = set()
    for term in terms:
        low = term.text.lower()
        if low in seen:
            continue
        seen.add(low)
        expected = term_rule_pattern(term)
        if expected not in patterns:
            v.fail(label, 'term (category %s, length %d) has no rule regex:(?i)<re.escape(term)>'
                   % (term.category, len(term.text)))
        for pattern in patterns:
            bare = pattern[4:] if pattern.startswith(b'(?i)') else pattern
            if pattern != expected and bare.lower() == low.encode('ascii'):
                v.fail(label, 'term (category %s, length %d) has an unescaped or case-sensitive rule'
                       % (term.category, len(term.text)))
        if low.encode('ascii') in literals:
            v.fail(label, 'term (category %s, length %d) has a case-sensitive literal rule'
                   % (term.category, len(term.text)))


def main(argv):
    try:
        return run(argv)
    except Refused as error:
        print('REFUSED\t%s' % ct.safe(error), file=sys.stderr)
        return 2
    except Exception as error:  # never print a traceback: it would show paths
        print('ERROR\t%s: %s' % (type(error).__name__, ct.safe(error)), file=sys.stderr)
        return 2


def run(argv):
    parser = ct.SafeArgumentParser(description=__doc__.split('\n\n')[0])
    parser.add_argument('--old', required=True)
    parser.add_argument('--new', required=True)
    parser.add_argument('--commit-map', required=True)
    parser.add_argument('--rules', required=True)
    parser.add_argument('--message-rules', default=None)
    parser.add_argument('--expect-email', required=True)
    parser.add_argument('--terms', default=os.environ.get('MN_RELEASE_TERMS', os.path.join(ct.DEFAULT_DIR, 'terms.tsv')))
    parser.add_argument('--key', default=os.environ.get('MN_RELEASE_KEY', os.path.join(ct.DEFAULT_DIR, 'key')))
    parser.add_argument('--releasing', default=None)
    parser.add_argument('--branch', default='main')
    parser.add_argument('--tag-rename', default='v:',
                        help='old:new tag-name prefix as given to filter-repo (default v:); empty: no rename')
    parser.add_argument('--positive-control', action='store_true',
                        help='neutral-rule run: skip the check that every term has its rule (reported as SKIP) '
                             'and require that the control changed a blob and a message, only under allowed paths')
    args = parser.parse_args(argv)

    old = ct.toplevel(args.old) or (args.old if os.path.isdir(args.old) else None)
    new = ct.toplevel(args.new)
    if not old or not new:
        raise Refused('--old and --new must be git repositories')
    old, new = os.path.realpath(old), os.path.realpath(new)
    if old == new:
        raise Refused('--old and --new are the same repository')
    expect = args.expect_email.encode()
    if not expect or b'@' not in expect:
        raise Refused('--expect-email needs an email address')
    script_repo = ct.toplevel(os.path.dirname(os.path.realpath(__file__)))
    forbidden = [(old, 'the old repository'), (new, 'the new repository'),
                 (script_repo, 'the repository of this script')]
    ct.check_private_file(args.terms, 'term file', forbidden)
    ct.check_private_file(args.key, 'key file', forbidden)
    for path, what in ((args.rules, 'rules file'), (args.message_rules, 'message rules file')):
        if path is None:
            continue
        if not os.path.isfile(path):
            raise Refused('%s not found' % what)
        for directory, label in forbidden:
            if directory and ct.inside(path, directory):
                raise Refused('%s lies inside %s; it contains plaintext terms' % (what, label))
    key = ct.load_key(args.key)
    terms = ct.load_terms(args.terms, key)
    scanner = ct.Scanner(terms)
    ct.REDACTOR = scanner
    ct.check_releasing(args.releasing or os.path.join(script_repo or new, 'RELEASING.md'), terms)
    blob_rules = parse_rules(args.rules)
    message_rules = parse_rules(args.message_rules) if args.message_rules else None

    rename = parse_rename(args.tag_rename)
    branch_ref = 'refs/heads/' + args.branch
    old_refs = refs_of(old, branch_ref, 'refs/tags')
    if branch_ref not in old_refs:
        raise Refused('old repository has no branch %s' % args.branch)
    ignored = [r for r in refs_of(old, 'refs/heads') if r != branch_ref]
    old_commits = git(old, 'rev-list', '--reverse', '--topo-order', *sorted(old_refs)).decode().split()
    new_commits = git(new, 'rev-list', '--all', '--reverse', '--topo-order').decode().split()
    if not old_commits:
        raise Refused('old repository has no commits')
    mapping = read_commit_map(args.commit_map, old_commits)

    v = Verifier(args, scanner)
    print('INPUT\told commits %d (%s + %d tags; %d other old branches ignored), new commits %d, '
          'blob rules %d, message rules %d, tag rename %s' % (
              len(old_commits), args.branch, len(old_refs) - 1, len(ignored), len(new_commits),
              sum(len(r) for r in blob_rules), sum(len(r) for r in message_rules) if message_rules else 0,
              '%s<x> -> %s<x>' % rename if rename else 'none'))

    # 0. every term has its escaped, case-insensitive rule
    if args.positive_control:
        print('SKIP\tterm-rules\tpositive control: term rules not required (informational, not a pass)')
    else:
        check_term_rules(v, terms, blob_rules, 'term-rules')
        if message_rules:
            check_term_rules(v, terms, message_rules, 'term-rules')
        else:
            v.fail('term-rules', 'no --message-rules given: commit messages would keep their terms')
        v.result('term-rules', len(set(t.text.lower() for t in terms)), 'distinct terms with an escaped rule')

    # 1. count, mapping, order
    if len(old_commits) != len(new_commits):
        v.fail('count', 'old %d commits, new %d commits' % (len(old_commits), len(new_commits)))
    new_set = set(new_commits)
    for commit in old_commits:
        target = mapping.get(commit)
        if not target or set(target) == {'0'}:
            v.fail('count', 'old commit %s has no new commit in the commit map' % commit)
        elif target not in new_set:
            v.fail('count', 'mapped commit %s (from %s) is not in the new history' % (target, commit))
    if len(set(mapping.get(c) for c in old_commits)) != len(old_commits):
        v.fail('count', 'commit map is not one-to-one')
    v.result('count', len(old_commits), 'commits, all mapped')
    if [mapping.get(c) for c in old_commits] != new_commits:
        v.fail('order', 'new history order differs from the mapped old order')
    v.result('order', len(old_commits), 'commits in the same order')

    # 2. per commit
    old_batch, new_batch = ct.Batch(old), ct.Batch(new)
    old_trees, new_trees = {}, {}
    expected_blob = {}
    seen_short = collections.defaultdict(set)
    paths_checked = blobs_checked = 0
    changed_messages = []  # (old commit, categories) of messages the rules changed
    changed_blob_paths = {}  # path -> first old commit whose blob the rules changed
    try:
        for commit in old_commits:
            target = mapping.get(commit)
            if not target or target not in new_set:
                seen_short[commit[:7]].add(commit)
                continue
            o = parse_commit(old_batch.read(commit)[1])
            n = parse_commit(new_batch.read(target)[1])
            where = 'commit %s -> %s' % (commit[:12], target[:12])
            if [mapping.get(p) for p in o['parents']] != n['parents']:
                v.fail('parents', where)
            for role in ('author', 'committer'):
                if o[role][0] != n[role][0]:
                    v.fail('names', '%s: %s name differs' % (where, role))
                if o[role][2] != n[role][2]:
                    v.fail('dates', '%s: %s date differs' % (where, role))
                if n[role][1] != expect:
                    v.fail('emails', '%s: %s email is %s' % (where, role, n[role][1].decode('utf-8', 'replace')))
            old_other = [x for x in o['other'] if x[0] != b'gpgsig']
            if old_other != n['other']:
                v.fail('headers', '%s: extra commit headers differ' % where)
            expected_message = o['message']
            if message_rules:
                expected_message = apply_rules(message_rules, expected_message)
            if expected_message != o['message']:
                # by the rules, not by commit id translation
                categories = sorted(set(c for _l, c in scanner.scan(o['message']))) or ['rule (no listed term)']
                changed_messages.append((commit, categories))
            expected_message = translate_hashes(expected_message, seen_short, mapping)
            if expected_message != n['message']:
                v.fail('messages', '%s: message differs from rules(old message)' % where)
            seen_short[commit[:7]].add(commit)

            old_tree = ls_tree(old, o['tree'], old_trees)
            new_tree = ls_tree(new, n['tree'], new_trees)
            if set(old_tree) != set(new_tree):
                for path in sorted(set(old_tree) ^ set(new_tree))[:5]:
                    v.fail('paths', '%s: %s only in %s' % (where, path.decode('utf-8', 'replace'),
                                                           'old' if path in old_tree else 'new'))
            for path, (mode, kind, sha) in old_tree.items():
                if path not in new_tree:
                    continue
                paths_checked += 1
                n_mode, n_kind, n_sha = new_tree[path]
                name = path.decode('utf-8', 'replace')
                if mode != n_mode or kind != n_kind:
                    v.fail('paths', '%s: %s mode/type differs' % (where, name))
                    continue
                if kind != 'blob':
                    if sha != n_sha:
                        v.fail('blobs', '%s: %s (%s) differs' % (where, name, kind))
                    continue
                if sha not in expected_blob:
                    data = old_batch.read(sha)[1]
                    if b'\0' not in data[:8192]:
                        data = apply_rules(blob_rules, data)
                    expected_blob[sha] = blob_sha(data)
                blobs_checked += 1
                if expected_blob[sha] != sha:
                    changed_blob_paths.setdefault(name, commit)
                if expected_blob[sha] != n_sha:
                    v.fail('blobs', '%s: %s differs from rules(old blob)' % (where, name))
    finally:
        old_batch.close()
        new_batch.close()
    for check in ('parents', 'names', 'dates', 'emails', 'headers', 'messages'):
        v.result(check, len(old_commits), 'commits')
    v.result('paths', paths_checked, 'path entries')
    v.result('blobs', blobs_checked, 'blob entries (%d distinct old blobs)' % len(expected_blob))

    # 3. refs: the branch, tags renamed, annotated stay annotated, lightweight stay lightweight
    new_refs = refs_of(new, 'refs/heads', 'refs/tags')
    expected_refs = {}
    for name in sorted(old_refs):
        expected_refs[renamed_tag(name, rename) if name.startswith('refs/tags/') else name] = name
    if len(expected_refs) != len(old_refs):
        v.fail('refs', 'tag rename maps two old tags to the same name')
    tag_batch_old, tag_batch_new = ct.Batch(old), ct.Batch(new)
    annotated = lightweight = 0
    changed_tag_messages = []  # (old name, new name, categories) of tag messages the rules changed
    try:
        for new_name, old_name in sorted(expected_refs.items()):
            o_sha, o_type, o_peeled = old_refs[old_name]
            if new_name not in new_refs:
                v.fail('refs', '%s (from %s) is missing in the new repository' % (new_name, old_name))
                continue
            n_sha, n_type, n_peeled = new_refs[new_name]
            if n_peeled != mapping.get(o_peeled):
                v.fail('refs', '%s does not point at the mapped commit' % new_name)
            if o_type != n_type:
                v.fail('tags', '%s: %s in the old repository, %s in the new one' % (new_name, o_type, n_type))
                continue
            if o_type != 'tag':
                lightweight += old_name.startswith('refs/tags/')
                continue
            annotated += 1
            o = parse_tag(tag_batch_old.read(o_sha)[1])
            n = parse_tag(tag_batch_new.read(n_sha)[1])
            where = 'tag %s' % new_name[len('refs/tags/'):]
            if n['object'] != mapping.get(o['object']) or n['type'] != o['type']:
                v.fail('tags', '%s: target is not the mapped object' % where)
            if n['tag'].decode('utf-8', 'replace') != new_name[len('refs/tags/'):]:
                v.fail('tags', '%s: tag name header is not the new name' % where)
            if o['tagger'] is None or n['tagger'] is None:
                v.fail('tags', '%s: tagger missing' % where)
            else:
                if o['tagger'][0] != n['tagger'][0]:
                    v.fail('tags', '%s: tagger name differs' % where)
                if o['tagger'][2] != n['tagger'][2]:
                    v.fail('tags', '%s: tagger date differs' % where)
                if n['tagger'][1] != expect:
                    v.fail('tags', '%s: tagger email is %s' % (where, n['tagger'][1].decode('utf-8', 'replace')))
            expected_message = apply_rules(message_rules, o['message']) if message_rules else o['message']
            if expected_message != o['message']:
                categories = sorted(set(c for _l, c in scanner.scan(o['message']))) or ['rule (no listed term)']
                changed_tag_messages.append((old_name[len('refs/tags/'):], new_name[len('refs/tags/'):], categories))
            if expected_message != n['message']:
                v.fail('tags', '%s: message differs from rules(old message)' % where)
    finally:
        tag_batch_old.close()
        tag_batch_new.close()
    for name in sorted(set(new_refs) - set(expected_refs)):
        v.fail('refs', 'new repository has an extra ref %s' % name)
    v.result('refs', len(expected_refs), 'branch/tags (%d other old branches ignored)' % len(ignored))
    v.result('tags', annotated + lightweight, 'tags (%d annotated, %d lightweight)' % (annotated, lightweight))

    # 4. HEAD differences by category
    old_head = old_refs[branch_ref][0]
    new_head = new_refs.get(branch_ref, (None,))[0]
    if mapping.get(old_head) != new_head:
        v.fail('head', 'new %s is not the mapped old %s' % (args.branch, args.branch))
    if git(new, 'rev-parse', 'HEAD').decode().strip() != new_head:
        v.fail('head', 'new HEAD is not %s' % args.branch)
    v.result('head', 1, '%s mapped, HEAD on it' % args.branch)
    old_tree = ls_tree(old, old_head + '^{tree}', {})
    new_tree = ls_tree(new, new_head + '^{tree}', {})
    changed = 0
    totals = collections.Counter()
    for path in sorted(set(old_tree) | set(new_tree)):
        a, b = old_tree.get(path), new_tree.get(path)
        if a == b:
            continue
        changed += 1
        name = path.decode('utf-8', 'replace')
        removed, added = [], []
        if a and b and a[1] == 'blob' and b[1] == 'blob':
            old_lines = git(old, 'cat-file', 'blob', a[2]).split(b'\n')
            new_lines = git(new, 'cat-file', 'blob', b[2]).split(b'\n')
            for line in difflib.diff_bytes(difflib.unified_diff, old_lines, new_lines, lineterm=b'', n=0):
                if line.startswith(b'---') or line.startswith(b'+++'):
                    continue
                if line.startswith(b'-'):
                    removed.append(line[1:])
                elif line.startswith(b'+'):
                    added.append(line[1:])
        categories = sorted(set(c for _l, c in scanner.scan(b'\n'.join(removed)))) or ['rule (no listed term)']
        for category in categories:
            totals[category] += 1
        print('CHANGED\t%s\tremoved %d\tadded %d\t%s' % (scanner.redact(name), len(removed), len(added),
                                                           ', '.join(categories)))
        if not allowed(name):
            v.fail('allowed-paths', '%s changed outside %s: '
                   're-run the suite on the rewritten content' % (name, ALLOWED_TEXT))
    v.result('allowed-paths', changed, 'changed paths at HEAD')
    # 5. history: every path whose blob the rules changed in any commit, every changed message
    for commit, categories in changed_messages:
        print('MESSAGE\tcommit %s -> %s\tmessage changed by the rules\t%s' % (
            commit[:12], (mapping.get(commit) or '?')[:12], ', '.join(categories)))
    for old_tag, new_tag, categories in changed_tag_messages:
        print('MESSAGE\ttag %s -> %s\tmessage changed by the rules\t%s' % (
            scanner.redact(old_tag), scanner.redact(new_tag), ', '.join(categories)))
    outside = sorted(p for p in changed_blob_paths if not allowed(p))
    for name in outside:
        v.fail('history-paths', '%s changed by the rules in commit %s (and maybe later) outside %s: '
               'narrow the rule or re-run the suite on that content' % (name, changed_blob_paths[name][:12], ALLOWED_TEXT))
    v.result('history-paths', len(changed_blob_paths), 'path(s) with a blob changed by the rules in some commit, '
             'all under allowed paths; %d commit message(s) and %d tag message(s) changed (listed as MESSAGE)'
             % (len(changed_messages), len(changed_tag_messages)))
    if args.positive_control:
        if not changed_blob_paths:
            v.fail('control-effect', 'the control rule changed no blob')
        if not changed_messages:
            v.fail('control-effect', 'the control rule changed no commit message')
        v.result('control-effect', len(changed_blob_paths), 'path(s) and %d message(s) changed by the control'
                 % len(changed_messages))
    for category in sorted(totals):
        print('SUMMARY\tHEAD changes\t%s\t%d path(s)' % (category, totals[category]))

    failed = sum(v.failures.values())
    print('RESULT\t%s' % ('PASS' if not failed else 'FAIL (%d problem(s))' % failed))
    return 0 if not failed else 1


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
