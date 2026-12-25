<?php

declare(strict_types=1);

// Signs a release and publishes it. Runs on the maintainer's own computer,
// never in CI: the private key must not be where the packages are.
//
//   php release-sign.php keygen
//   php release-sign.php sign <folder of the repository> <tag>
//
// The workflows build the package and leave the release as a draft, which
// no installation sees. "sign" downloads that zip, makes sure it holds
// exactly what the tag of the local repository holds, signs it, uploads
// "<zip>.sig" and publishes the draft. It also adds a signature to a release
// that is already public. Needs git, gh and, for the core, composer.

use Modulento\Core\Support\PackageSignature;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

umask(0077);
$keyDir = getenv('MODULENTO_KEY_DIR') ?: getenv('HOME') . '/.config/modulento-release';

function stop(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/** @param string[] $command */
function run(array $command, ?string $dir = null): string
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes, $dir);
    $output = stream_get_contents($pipes[1]);
    if (proc_close($process) !== 0) {
        stop('Failed: ' . implode(' ', $command));
    }

    return trim((string) $output);
}

/** @return array<string, string> file name => SHA-256 of its content */
function contents(string $zipPath): array
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
        stop("Not a zip: {$zipPath}");
    }
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        $zip->getExternalAttributesIndex($i, $system, $attributes);
        $type = ($attributes >> 16) & 0170000;
        if (str_ends_with($name, '/') && ($type === 0040000 || $type === 0)) {
            continue;
        }
        // 0: "git archive" states no type for an ordinary file.
        if (isset($files[$name]) || !in_array($type, [0, 0100000], true)) {
            stop("Refused: \"{$name}\" is there twice or is not a plain file");
        }
        $files[$name] = hash('sha256', (string) $zip->getFromIndex($i));
    }
    ksort($files);

    return $files;
}

if (($argv[1] ?? '') === 'keygen') {
    if (!is_dir($keyDir) && !mkdir($keyDir, 0700, true)) {
        stop("Cannot create {$keyDir}");
    }
    foreach (['active', 'reserve'] as $name) {
        $path = "{$keyDir}/{$name}.key";
        if (file_exists($path)) {
            stop("{$path} exists, nothing was changed");
        }
        $pair = sodium_crypto_sign_keypair();
        file_put_contents($path, base64_encode(sodium_crypto_sign_secretkey($pair)) . "\n");
        chmod($path, 0600);
        echo $name, ' public key: ', base64_encode(sodium_crypto_sign_publickey($pair)), "\n";
    }
    exit(0);
}

[, $action, $folder, $tag] = $argv + [1 => '', 2 => '', 3 => ''];
if ($action !== 'sign' || !is_dir($folder . '/.git') || preg_match('/^v(\d+\.\d+\.\d+)$/', $tag, $match) !== 1) {
    stop("usage: release-sign.php keygen | sign <folder> <tag>");
}
$version = $match[1];
$keyFile = $keyDir . '/' . (getenv('MODULENTO_KEY') ?: 'active') . '.key';
if (!is_file($keyFile)) {
    stop("No key at {$keyFile}");
}

$tmp = sys_get_temp_dir() . '/modulento-sign-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700);
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($tmp)));

// What the tag holds, built here.
run(['git', 'clone', '--quiet', '--no-hardlinks', '--branch', $tag, '--config', 'advice.detachedHead=false', realpath($folder), $tmp . '/source']);
$manifest = [];
if (is_file($tmp . '/source/extension.json') || is_file($tmp . '/source/theme.json')) {
    $kind = is_file($tmp . '/source/extension.json') ? 'extension' : 'theme';
    $manifest = json_decode((string) file_get_contents("{$tmp}/source/{$kind}.json"), true);
    $package = $kind . ':' . $manifest['id'];
    if ($manifest['version'] !== $version) {
        stop("The manifest says {$manifest['version']}, the tag {$version}");
    }
} elseif (is_file($tmp . '/source/core/src/Kernel.php')) {
    $package = PackageSignature::CORE;
} elseif (is_file($tmp . '/source/src/Support/SelfUpdater.php')) {
    $package = 'app:modulento-license-server';
} else {
    stop('Neither the core, an extension, a theme nor the license server');
}
if ($package === PackageSignature::CORE) {
    run(['bash', '.github/scripts/build_release.sh', $version], $tmp . '/source');
    $expected = "{$tmp}/source/dist/modulento-{$version}.zip";
} else {
    $expected = $tmp . '/expected.zip';
    run(['git', 'archive', '--format=zip', '--output=' . $expected, 'HEAD'], $tmp . '/source');
}

// What the release holds.
$repo = preg_replace('#^.*github\.com[^:/]*[:/]|\.git$#', '', run(['git', 'remote', 'get-url', 'origin'], $folder));
$release = json_decode(run(['gh', 'release', 'view', $tag, '--repo', $repo, '--json', 'isDraft,assets']), true);
$zips = array_values(array_filter(array_column($release['assets'], 'name'), static fn (string $name): bool => str_ends_with($name, '.zip')));
if (count($zips) !== 1) {
    stop('Expected exactly one zip in the release');
}
mkdir($tmp . '/release');
run(['gh', 'release', 'download', $tag, '--repo', $repo, '--dir', $tmp . '/release', '--pattern', $zips[0]]);
$zip = $tmp . '/release/' . $zips[0];

[$here, $there] = [contents($expected), contents($zip)];
$different = array_keys(array_diff_assoc($here, $there) + array_diff_assoc($there, $here));
if ($different !== []) {
    stop("NOT signed, the release does not match the local tag in:\n  " . implode("\n  ", array_slice($different, 0, 20)));
}

$sha256 = (string) hash_file('sha256', $zip);
$message = PackageSignature::message($package, $version, $sha256);
$signature = base64_encode(sodium_crypto_sign_detached($message, (string) base64_decode(trim((string) file_get_contents($keyFile)), true)));
// Only what installations out there will accept leaves this computer.
PackageSignature::official()->verify($signature, $package, $version, $sha256);
file_put_contents($zip . '.sig', $signature . "\n");

if (getenv('DRY_RUN')) {
    echo "Matches and could be signed: {$package} {$version} ({$repo})\n";
    exit(0);
}
run(['gh', 'release', 'upload', $tag, $zip . '.sig', '--repo', $repo, '--clobber']);
if ($release['isDraft']) {
    run(['gh', 'release', 'edit', $tag, '--repo', $repo, '--draft=false', '--latest']);
}
echo "Signed: {$package} {$version} ({$repo})\n";
