<?php

declare(strict_types=1);

// Build the release zip from a git tag (or any ref), never from the working folder.
//
//   php tools/build-release.php                      builds sneeze-v<VERSION>.zip from tag v<VERSION>
//   php tools/build-release.php --tag=v2.1.5         a specific tag
//   php tools/build-release.php --ref=work --tag=v2.1.5   build from another ref but name it for a tag (test builds)
//   php tools/build-release.php --out=/some/dir      where to write the zip (default: current directory)
//   SNEEZE_RELEASE_SECRET_KEY=<hex> php tools/build-release.php   also writes sneeze-<tag>.zip.sig
//
// The zip has one top folder, sneeze/, and leaves out development files (tests, docker, CI, editor and agent
// config). Upload sneeze-<tag>.zip and sneeze-<tag>.zip.sig as assets of the GitHub release (docs/RELEASING.md).

const EXCLUDE = [
    'tests', 'docker', '.github', '.cursor', '.claude', 'phpstan.neon.dist', 'phpstan-baseline.neon',
    'router.php', 'AGENTS.md', 'CLAUDE.md', '.gitignore', '.gitattributes',
];
const REQUIRED = ['sneeze/index.php', 'sneeze/lib/', 'sneeze/VERSION', 'sneeze/cli.php', 'sneeze/views/', 'sneeze/assets/'];

function fail(string $message): never
{
    fwrite(STDERR, "error: {$message}\n");
    exit(1);
}

/** @return array{0: int, 1: string} exit code and stdout */
function run(array $cmd, string $cwd): array
{
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($proc)) {
        fail('could not run ' . $cmd[0]);
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0 && $err !== '') {
        fwrite(STDERR, $err);
    }

    return [$code, $out];
}

$opts = getopt('', ['tag::', 'ref::', 'out::', 'help']);
if (isset($opts['help'])) {
    echo "Usage: php tools/build-release.php [--tag=vX.Y.Z] [--ref=<git ref>] [--out=<dir>]\n";
    exit(0);
}
$root = dirname(__DIR__);
if (!is_dir($root . '/.git')) {
    fail('run this inside a git checkout of Sneeze');
}
if (!class_exists('ZipArchive')) {
    fail('the PHP zip extension is needed to check the finished zip');
}

$version = trim((string) @file_get_contents($root . '/VERSION'));
$tag = (string) ($opts['tag'] ?? 'v' . $version);
if (preg_match('/^v\d+\.\d+\.\d+(-(alpha|beta|rc)\.\d+)?$/', $tag) !== 1) {
    fail("'{$tag}' is not a release tag like v2.1.5 or v2.2.0-rc.1");
}
$ref = (string) ($opts['ref'] ?? $tag);
$explicitRef = isset($opts['ref']);

[$code, $commit] = run(['git', 'rev-parse', '--verify', '--quiet', $ref . '^{commit}'], $root);
$commit = trim($commit);
if ($code !== 0 || $commit === '') {
    fail("'{$ref}' does not exist. Create and push the tag first (git tag {$tag}), or pass --ref=<branch>.");
}
// The tagged VERSION file must agree with the tag, or the updater will show the wrong version.
[, $tagVersion] = run(['git', 'show', $commit . ':VERSION'], $root);
$tagVersion = trim($tagVersion);
if ('v' . $tagVersion !== $tag) {
    fail("VERSION at {$ref} is '{$tagVersion}' but the tag is {$tag}. Fix VERSION, then retag.");
}
if (!$explicitRef) {
    [, $head] = run(['git', 'rev-parse', 'HEAD'], $root);
    [, $dirty] = run(['git', 'status', '--porcelain', '--untracked-files=no'], $root);
    if (trim($dirty) !== '') {
        fwrite(STDERR, "note: the working folder has uncommitted changes. They are not in the zip (it is built from the tag).\n");
    }
    if (trim($head) !== $commit) {
        fwrite(STDERR, "note: HEAD is not at {$tag}. The zip is built from the tag anyway.\n");
    }
}

$outDir = rtrim((string) ($opts['out'] ?? getcwd()), '/\\');
if (!is_dir($outDir) && !mkdir($outDir, 0755, true)) {
    fail("cannot create {$outDir}");
}
$zip = $outDir . '/sneeze-' . $tag . '.zip';
@unlink($zip);

$cmd = ['git', 'archive', '--format=zip', '--prefix=sneeze/', '--output=' . $zip, $commit, '--', '.'];
foreach (EXCLUDE as $path) {
    $cmd[] = ':(exclude)' . $path;
}
[$code] = run($cmd, $root);
if ($code !== 0 || !is_file($zip)) {
    fail('git archive failed');
}

// Check the result.
$za = new ZipArchive();
if ($za->open($zip) !== true) {
    fail('the built zip cannot be opened');
}
$names = [];
for ($i = 0; $i < $za->numFiles; $i++) {
    $names[] = (string) $za->getNameIndex($i);
}
$problems = [];
foreach (REQUIRED as $need) {
    if (!in_array($need, $names, true) && !array_filter($names, static fn (string $n): bool => str_starts_with($n, $need))) {
        $problems[] = "missing {$need}";
    }
}
foreach ($names as $name) {
    if (!str_starts_with($name, 'sneeze/')) {
        $problems[] = "outside the sneeze/ folder: {$name}";
    } elseif (preg_match('#^sneeze/(data|tests|docker|\.git|\.github|\.cursor|\.claude)(/|$)#', $name) === 1) {
        $problems[] = "should not ship: {$name}";
    } elseif (preg_match('#\.(db|sqlite)$|(^|/)config\.json$|(^|/)\.env#', $name) === 1) {
        $problems[] = "looks like local data: {$name}";
    }
}
$zipVersion = trim((string) $za->getFromName('sneeze/VERSION'));
$za->close();
if ($zipVersion !== $tagVersion) {
    $problems[] = "VERSION inside the zip is '{$zipVersion}'";
}
if ($problems !== []) {
    @unlink($zip);
    fail("the zip failed its checks:\n  - " . implode("\n  - ", array_slice($problems, 0, 20)));
}

$sha = hash_file('sha256', $zip);
echo "Built {$zip}\n  from {$ref} ({$commit})\n  " . count($names) . " entries, " . number_format((int) filesize($zip)) . " bytes\n  sha256 {$sha}\n";

// Sign when the secret key is available.
$secret = (string) getenv('SNEEZE_RELEASE_SECRET_KEY');
if ($secret === '') {
    echo "Not signed (SNEEZE_RELEASE_SECRET_KEY is not set). The updater refuses unsigned releases:\n"
        . "  SNEEZE_RELEASE_SECRET_KEY=<hex> php tools/release-sign.php {$zip}\n";
    exit(0);
}
if (!function_exists('sodium_crypto_sign_detached')) {
    fail('the PHP sodium extension is needed to sign');
}
if (preg_match('/^[a-f0-9]{128}$/', $secret) !== 1) {
    fail('SNEEZE_RELEASE_SECRET_KEY must be 128 hex characters');
}
$secretBin = (string) hex2bin($secret);
$bytes = (string) file_get_contents($zip);
$signature = sodium_crypto_sign_detached($bytes, $secretBin);
if (!sodium_crypto_sign_verify_detached($signature, $bytes, sodium_crypto_sign_publickey_from_secretkey($secretBin))) {
    fail('the signature did not verify');
}
file_put_contents($zip . '.sig', base64_encode($signature));
$public = bin2hex(sodium_crypto_sign_publickey_from_secretkey($secretBin));
echo "Signed {$zip}.sig\n  public key {$public}\n";
require_once $root . '/lib/ReleaseSignature.php';
if (ReleaseSignature::key() === '') {
    echo "warning: ReleaseSignature::PUBLIC_KEY is empty in this checkout, so installs cannot verify this release yet.\n";
} elseif (ReleaseSignature::key() !== $public) {
    fail('this secret key does not match ReleaseSignature::PUBLIC_KEY. Installed sites would reject the release.');
}
echo "Upload both files to the GitHub release for {$tag}.\n";
