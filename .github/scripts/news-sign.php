<?php

declare(strict_types=1);

// Makes the signed news file for the administrations of all installations.
// Runs on the maintainer's own computer, like release-sign.php and with the
// same key. The texts do not belong in this repository.
//
//   php news-sign.php <folder>          check, sign, write <folder>/news-signiert.json
//   php news-sign.php <folder> --check  only show what would be in it
//
// Every *.txt in the folder is one message, its file name the id under which
// installations remember it: correct a text under the same name, use a new
// name for something new. A file starting with "_" is left out. Expired
// messages are left out as well. Upload the result to the license server
// under Administration -> News.
//
//   Art: Neuheit                (Info, Neuheit or Sicherheit)
//   Datum: 2027-01-10
//   Bis: 2027-03-31             (optional, last day it is shown)
//   Nur für: club               (optional: extension id, "theme:<id>" or "kern")
//   Nur unter: 1.4.0            (optional: only versions below; without "Nur für" of the core)
//   Link: https://example.com   (optional)
//
//   [de] Title
//   Text, may have several lines.
//
//   [en] Title
//   Text

use Modulento\Core\Support\News;
use Modulento\Core\Support\PackageSignature;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

function stop(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/** @return array<string, mixed> */
function message(string $path): array
{
    $id = basename($path, '.txt');
    $fail = static fn (string $why): never => stop("{$id}.txt: {$why}");
    if (preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/', $id) !== 1) {
        $fail('Der Dateiname darf nur Kleinbuchstaben, Ziffern und Bindestriche enthalten.');
    }

    $fields = $title = $text = [];
    $locale = null;
    foreach (preg_split('/\R/u', trim((string) file_get_contents($path), "\u{FEFF} \n\r\t")) ?: [] as $line) {
        if (preg_match('/^\[([a-z]{2})\]\s*(.+)$/u', $line, $match) === 1) {
            [, $locale, $title[$match[1]]] = $match;
            $text[$locale] = '';
        } elseif ($locale !== null) {
            $text[$locale] .= $line . "\n";
        } elseif (preg_match('/^([^:]+):\s*(.*)$/u', $line, $match) === 1) {
            $fields[mb_strtolower(trim($match[1]))] = trim($match[2]);
        } elseif (trim($line) !== '') {
            $fail("Nicht verstanden: {$line}");
        }
    }
    $fields = array_filter($fields, static fn (string $value): bool => $value !== '');
    $unknown = array_diff(array_keys($fields), ['art', 'datum', 'bis', 'nur für', 'nur unter', 'link']);
    if ($unknown !== []) {
        $fail('Unbekannte Angabe: ' . implode(', ', $unknown));
    }

    $type = ['info' => 'info', 'neuheit' => 'feature', 'sicherheit' => 'security'][mb_strtolower($fields['art'] ?? '')] ?? $fail('Art muss Info, Neuheit oder Sicherheit sein.');
    foreach (['datum', 'bis'] as $name) {
        $date = $fields[$name] ?? null;
        if ($date === null ? $name === 'datum' : (DateTimeImmutable::createFromFormat('!Y-m-d', $date) ?: null)?->format('Y-m-d') !== $date) {
            $fail(ucfirst($name) . ' muss wie 2027-01-31 aussehen.');
        }
    }
    foreach (['de', 'en'] as $needed) {
        isset($title[$needed]) || $fail("Es fehlt der Abschnitt [{$needed}] mit einem Titel.");
    }
    if (isset($fields['link']) && preg_match('#^https://[^\s"\'<>]+$#', $fields['link']) !== 1) {
        $fail('Der Link muss mit https:// beginnen.');
    }
    if (isset($fields['nur unter']) && preg_match('/^\d+\.\d+\.\d+$/', $fields['nur unter']) !== 1) {
        $fail('"Nur unter" muss eine Version wie 1.4.0 sein.');
    }

    $audience = null;
    if (isset($fields['nur für']) || isset($fields['nur unter'])) {
        $for = mb_strtolower($fields['nur für'] ?? 'kern');
        $package = $for === 'kern' ? 'core' : (str_contains($for, ':') ? $for : 'extension:' . $for);
        if (preg_match('/^(core|(extension|theme):[a-z0-9_-]+)$/', $package) !== 1) {
            $fail('"Nur für" muss kern, die Kennung einer Erweiterung oder theme:<Kennung> sein.');
        }
        $audience = ['package' => $package] + (isset($fields['nur unter']) ? ['below' => $fields['nur unter']] : []);
    }

    return array_filter([
        'id' => $id, 'type' => $type, 'date' => $fields['datum'], 'until' => $fields['bis'] ?? null, 'audience' => $audience,
        'url' => $fields['link'] ?? null, 'title' => $title, 'text' => array_filter(array_map(trim(...), $text)),
    ], static fn (mixed $value): bool => $value !== null);
}

$folder = rtrim($argv[1] ?? '', '/');
if (!is_dir($folder)) {
    stop('usage: news-sign.php <folder> [--check]');
}
$messages = [];
foreach (glob($folder . '/*.txt') ?: [] as $path) {
    if (str_starts_with(basename($path), '_')) {
        continue;
    }
    $message = message($path);
    $expired = ($message['until'] ?? '9999') < gmdate('Y-m-d');
    printf("%-10s %-9s %s%s%s\n", $message['date'], $message['type'], $message['title']['de'],
        isset($message['audience']) ? ' (nur ' . implode(' unter ', $message['audience']) . ')' : '', $expired ? ' - ABGELAUFEN, bleibt weg' : '');
    if (!$expired) {
        $messages[] = $message;
    }
}
if (count($messages) > 50) {
    stop('Höchstens 50 Nachrichten.');
}
if ($messages === []) {
    echo "Keine gültige Nachricht: Mit dieser Datei verschwinden alle News.\n";
}
if (($argv[2] ?? '') === '--check') {
    exit(0);
}

$keyFile = (getenv('MODULENTO_KEY_DIR') ?: getenv('HOME') . '/.config/modulento-release') . '/' . (getenv('MODULENTO_KEY') ?: 'active') . '.key';
if (!is_file($keyFile)) {
    stop("No key at {$keyFile}");
}
$serial = time();
$payload = json_encode(['format' => 1, 'serial' => $serial, 'messages' => $messages], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$sha256 = hash('sha256', $payload);
$signature = base64_encode(sodium_crypto_sign_detached(
    PackageSignature::message(News::PACKAGE, (string) $serial, $sha256),
    (string) base64_decode(trim((string) file_get_contents($keyFile)), true)
));
// Only what installations out there will accept leaves this computer.
PackageSignature::official()->verify($signature, News::PACKAGE, (string) $serial, $sha256);
file_put_contents($folder . '/news-signiert.json', json_encode(['payload' => base64_encode($payload), 'signature' => $signature], JSON_UNESCAPED_SLASHES) . "\n");
echo "Signiert: {$folder}/news-signiert.json\n";
