<?php declare(strict_types=1);

/*
 * The storefront and administration builds are committed (a Composer install
 * needs no Node). This check fails when their sources changed without a
 * rebuild being recorded, or when a build output is missing.
 *
 *   php tests/ci/check-builds.php            check (CI job `builds`)
 *   php tests/ci/check-builds.php --write    record the hash after a rebuild
 *   php tests/ci/check-builds.php [--write] --root <plugin dir>
 *
 * The hash is SHA-256 over the source files, sorted by path, as
 * "<relative path with />\0<SHA-256 of the content>\n" lines; it's stored in
 * src/Resources/app/build-sources.sha256. The files are the git-tracked ones
 * when the plugin directory is in a git work tree (CI checkout, a clone), else
 * every file below the source directories; editor and OS leftovers (._*,
 * .DS_Store, *.orig, *.rej, swap and backup files) never count. --write needs a
 * git work tree and refuses while untracked files sit in the source
 * directories (commit or delete them first). After changing a file there, rebuild
 * in a shop (bin/build-storefront.sh, SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1
 * bin/build-administration.sh), copy the builds into the plugin, then --write.
 * Builds aren't compared byte by byte: admin builds differ between toolchains.
 *
 * Exit codes: 0 pass (or written), 1 hash differs or a build output is missing,
 * 2 usage or unreadable files.
 */

const MN_CHECK_BUILDS_SOURCES = [
    'src/Resources/app/administration/src',
    'src/Resources/app/storefront/src',
];
const MN_CHECK_BUILDS_HASH_FILE = 'src/Resources/app/build-sources.sha256';
const MN_CHECK_BUILDS_STOREFRONT = 'src/Resources/app/storefront/dist/storefront/js/mn-multi-delivery/mn-multi-delivery.js';
const MN_CHECK_BUILDS_ADMIN_DIR = 'src/Resources/public/administration';
// OS and editor leftovers; never part of the hash in either mode.
const MN_CHECK_BUILDS_JUNK = ['._*', '.DS_Store', '*.orig', '*.rej', '*.swp', '*.swo', '*~', '.#*'];

/**
 * @param list<string> $arguments
 *
 * @return array{write: bool, root: string}
 */
function mnCheckBuildsArguments(array $arguments): array
{
    $write = false;
    $root = dirname(__DIR__, 2);
    for ($i = 0, $count = \count($arguments); $i < $count; ++$i) {
        $argument = $arguments[$i];
        if ($argument === '--write') {
            $write = true;
        } elseif ($argument === '--root') {
            $value = $arguments[++$i] ?? '';
            if ($value === '' || !is_dir($value)) {
                throw new InvalidArgumentException('--root needs an existing directory');
            }
            $root = rtrim($value, '/');
        } else {
            throw new InvalidArgumentException('unexpected argument ' . $argument);
        }
    }

    return ['write' => $write, 'root' => $root];
}

function mnCheckBuildsIsJunk(string $path): bool
{
    $name = basename($path);
    foreach (MN_CHECK_BUILDS_JUNK as $pattern) {
        if (fnmatch($pattern, $name, \FNM_NOESCAPE)) {
            return true;
        }
    }

    return false;
}

/**
 * Runs git without a shell; null when git is missing or fails.
 *
 * @param list<string> $arguments
 */
function mnCheckBuildsGit(string $root, array $arguments): ?string
{
    $process = @proc_open(['git', '-C', $root, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!\is_resource($process)) {
        return null;
    }
    $output = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return proc_close($process) === 0 && $output !== false ? $output : null;
}

/**
 * NUL-separated git output as paths relative to $root ("/" separators), junk removed.
 *
 * @return list<string>
 */
function mnCheckBuildsGitPaths(string $output): array
{
    return array_values(array_filter(
        explode("\0", $output),
        static fn (string $path): bool => $path !== '' && !mnCheckBuildsIsJunk($path)
    ));
}

function mnCheckBuildsInWorkTree(string $root): bool
{
    return trim((string) mnCheckBuildsGit($root, ['rev-parse', '--is-inside-work-tree'])) === 'true';
}

/**
 * Untracked, not ignored files in the source directories (git work tree only).
 *
 * @return list<string>
 */
function mnCheckBuildsUntracked(string $root): array
{
    $output = mnCheckBuildsGit($root, ['ls-files', '-z', '--others', '--exclude-standard', '--', ...MN_CHECK_BUILDS_SOURCES]);
    if ($output === null) {
        throw new RuntimeException('git ls-files failed in ' . $root);
    }

    return mnCheckBuildsGitPaths($output);
}

/**
 * @return list<string> paths relative to $root with "/" separators, sorted
 */
function mnCheckBuildsSourceFiles(string $root, bool $git): array
{
    $files = [];
    foreach (MN_CHECK_BUILDS_SOURCES as $directory) {
        if (!is_dir($root . '/' . $directory)) {
            throw new RuntimeException('source directory missing: ' . $directory);
        }
    }
    if ($git) {
        // paths relative to $root even when the repository root is above it
        $output = mnCheckBuildsGit($root, ['ls-files', '-z', '--full-name', '--', ...MN_CHECK_BUILDS_SOURCES]);
        $prefix = trim((string) mnCheckBuildsGit($root, ['rev-parse', '--show-prefix']));
        if ($output === null) {
            throw new RuntimeException('git ls-files failed in ' . $root);
        }
        foreach (mnCheckBuildsGitPaths($output) as $path) {
            $files[] = $prefix !== '' && str_starts_with($path, $prefix) ? substr($path, \strlen($prefix)) : $path;
        }
    } else {
        foreach (MN_CHECK_BUILDS_SOURCES as $directory) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file instanceof SplFileInfo || !$file->isFile() || mnCheckBuildsIsJunk($file->getFilename())) {
                    continue;
                }
                $files[] = str_replace(\DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), \strlen($root) + 1));
            }
        }
    }
    if ($files === []) {
        throw new RuntimeException('no source files found');
    }
    sort($files, \SORT_STRING);

    return $files;
}

/**
 * @param list<string> $files
 */
function mnCheckBuildsHash(string $root, array $files): string
{
    $lines = '';
    foreach ($files as $file) {
        $content = hash_file('sha256', $root . '/' . $file);
        if ($content === false) {
            throw new RuntimeException('unreadable: ' . $file);
        }
        $lines .= $file . "\0" . $content . "\n";
    }

    return hash('sha256', $lines);
}

/**
 * The storefront bundle, the admin build's manifest and every file the manifest names.
 *
 * @return list<string> problems
 */
function mnCheckBuildsOutputs(string $root): array
{
    $problems = [];
    if (!is_file($root . '/' . MN_CHECK_BUILDS_STOREFRONT) || filesize($root . '/' . MN_CHECK_BUILDS_STOREFRONT) === 0) {
        $problems[] = 'storefront build missing or empty: ' . MN_CHECK_BUILDS_STOREFRONT;
    }

    $manifestFile = MN_CHECK_BUILDS_ADMIN_DIR . '/.vite/manifest.json';
    $json = is_file($root . '/' . $manifestFile) ? file_get_contents($root . '/' . $manifestFile) : false;
    $manifest = $json === false ? null : json_decode($json, true);
    if (!\is_array($manifest) || $manifest === []) {
        return [...$problems, 'administration build manifest missing or unreadable: ' . $manifestFile];
    }
    foreach ($manifest as $chunk) {
        $referenced = \is_array($chunk) ? [$chunk['file'] ?? null, ...(\is_array($chunk['css'] ?? null) ? $chunk['css'] : [])] : [null];
        foreach ($referenced as $file) {
            if (!\is_string($file) || $file === '') {
                $problems[] = 'administration build manifest has an entry without a file: ' . $manifestFile;
            } elseif (!is_file($root . '/' . MN_CHECK_BUILDS_ADMIN_DIR . '/' . $file) || filesize($root . '/' . MN_CHECK_BUILDS_ADMIN_DIR . '/' . $file) === 0) {
                $problems[] = 'administration build file missing or empty: ' . MN_CHECK_BUILDS_ADMIN_DIR . '/' . $file;
            }
        }
    }

    return $problems;
}

try {
    $options = mnCheckBuildsArguments(array_values(array_slice($argv, 1)));
    $git = mnCheckBuildsInWorkTree($options['root']);
    if ($options['write']) {
        if (!$git) {
            throw new RuntimeException('--write needs a git work tree (the hash covers the tracked files)');
        }
        $untracked = mnCheckBuildsUntracked($options['root']);
        if ($untracked !== []) {
            throw new RuntimeException("untracked files in the source directories; commit or delete them first:\n  " . implode("\n  ", $untracked));
        }
    }
    $files = mnCheckBuildsSourceFiles($options['root'], $git);
    $hash = mnCheckBuildsHash($options['root'], $files);
} catch (InvalidArgumentException|RuntimeException $error) {
    fwrite(\STDERR, $error->getMessage() . "\n");
    fwrite(\STDERR, "usage: php tests/ci/check-builds.php [--write] [--root <plugin dir>]\n");
    exit(2);
}

$hashFile = $options['root'] . '/' . MN_CHECK_BUILDS_HASH_FILE;
echo \sprintf("%d source files (%s), hash %s\n", \count($files), $git ? 'git-tracked' : 'file system', $hash);

if ($options['write']) {
    file_put_contents($hashFile, $hash . "\n");
    echo 'recorded in ' . MN_CHECK_BUILDS_HASH_FILE . "\n";
    exit(0);
}

$failed = false;
$recorded = is_file($hashFile) ? trim((string) file_get_contents($hashFile)) : '';
if ($recorded === '') {
    fwrite(\STDERR, 'No recorded hash in ' . MN_CHECK_BUILDS_HASH_FILE . " (run with --write after a rebuild).\n");
    $failed = true;
} elseif (!hash_equals($recorded, $hash)) {
    fwrite(\STDERR, \sprintf("Sources changed since the last recorded build (recorded %s). Rebuild the storefront and administration, copy the builds into the plugin, then run with --write.\n", $recorded));
    $failed = true;
}
foreach (mnCheckBuildsOutputs($options['root']) as $problem) {
    fwrite(\STDERR, $problem . "\n");
    $failed = true;
}
if (!$failed) {
    echo "builds recorded for these sources, outputs present\n";
}

exit($failed ? 1 : 0);
