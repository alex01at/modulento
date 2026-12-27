<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Modulento\Core\App;

/**
 * News from the makers of Modulento for the administration. Nothing is
 * pushed: once a day, when somebody who looks after updates opens the
 * dashboard, the signed news file of the license server is fetched. Which of
 * its messages are for this installation is decided here, so the request
 * says nothing about it.
 *
 * Each message is reported as received once, by its id alone - the makers
 * see how many installations a message reached, not which.
 *
 * Module "news" is for news, "news_security" for security notices. With both
 * off nothing is asked at all.
 */
final class News
{
    /** What PackageSignature calls the news file; its serial takes the place of a version. */
    public const PACKAGE = 'news:modulento';
    private const FORMAT = 1;
    /** Message type => the module that shows it. A type unknown here is left out. */
    private const MODULES = ['info' => 'news', 'feature' => 'news', 'security' => 'news_security'];
    private const MAX_SHOWN = 3;
    private const MAX_BYTES = 400 * 1024;

    private const SETTING = 'core.news';
    /** account id => ids of the messages it closed */
    private const SETTING_CLOSED = 'core.news_closed';
    private const STALE_AFTER_SECONDS = 86400;

    public function __construct(private App $app, private ?PackageSignature $signatures = null)
    {
    }

    /** Nobody waits long for this, and never twice on the same day: a server that does not answer is asked again tomorrow. */
    public function refreshIfStale(): void
    {
        $server = (string) ($this->app->config['update']['license_server'] ?? '');
        $state = $this->state();
        if ($server === '' || !$this->mayRead() || $this->types() === [] || $state['checked_at'] > time() - self::STALE_AFTER_SECONDS) {
            return;
        }
        $state['checked_at'] = time();
        $this->save($state);

        $http = $this->app->config['update']['license_http'] ?? new CurlHttpClient(4, 2);
        $answer = $http->request('GET', $server . '/v1/news', ['Accept' => 'application/json']);
        if ($answer['status'] !== 200) {
            return;
        }
        $feed = $this->verified($answer['body']);
        // An older file, even a genuine one, would bring back what was withdrawn.
        if ($feed === null || $feed['serial'] < $state['serial']) {
            return;
        }
        $state['serial'] = $feed['serial'];
        $state['messages'] = $feed['messages'];
        $state['reported'] = array_values(array_intersect($state['reported'], array_column($feed['messages'], 'id')));
        $this->save($state);

        $new = array_values(array_diff(array_column($this->relevant($state['messages']), 'id'), $state['reported']));
        if ($new === []) {
            return;
        }
        $answer = $http->request('POST', $server . '/v1/news/received', ['Content-Type' => 'application/json'], (string) json_encode(['ids' => $new]));
        if ($answer['status'] === 200) {
            $state['reported'] = array_merge($state['reported'], $new);
            $this->save($state);
        }
    }

    /** @return list<array{id: string, type: string, date: string, title: string, text: string, url: ?string}> security notices this account has not closed */
    public function security(): array
    {
        return $this->visible(['security']);
    }

    /** @return array{messages?: list<array<string, mixed>>} the dashboard tile; empty without news */
    public function tile(): array
    {
        $messages = array_slice($this->visible(['info', 'feature']), 0, self::MAX_SHOWN);

        return $messages !== [] ? ['messages' => $messages] : [];
    }

    public function close(int $accountId, string $id): void
    {
        $known = array_column($this->state()['messages'], 'id');
        if (!in_array($id, $known, true)) {
            return;
        }
        $closed = $this->closed();
        $closed[$accountId] = array_values(array_unique([...($closed[$accountId] ?? []), $id]));
        // Only what is still in the file has to be remembered.
        $closed = array_filter(array_map(static fn (array $ids): array => array_values(array_intersect($ids, $known)), $closed));
        $this->app->settings->set(self::SETTING_CLOSED, (string) json_encode($closed));
    }

    /** @param list<string> $types */
    private function visible(array $types): array
    {
        if (!$this->mayRead()) {
            return [];
        }
        $closed = $this->closed()[(int) ($this->app->auth->account()['id'] ?? 0)] ?? [];
        $locale = $this->app->translator->locale();

        $visible = [];
        foreach ($this->relevant($this->state()['messages']) as $message) {
            if (in_array($message['type'], $types, true) && !in_array($message['id'], $closed, true)) {
                $visible[] = [
                    'id' => $message['id'], 'type' => $message['type'], 'date' => $message['date'], 'url' => $message['url'],
                    'title' => self::inLanguage($message['title'], $locale), 'text' => self::inLanguage($message['text'], $locale),
                ];
            }
        }
        usort($visible, static fn (array $a, array $b): int => $b['date'] <=> $a['date']);

        return $visible;
    }

    private function mayRead(): bool
    {
        return $this->app->site->isMain() && $this->app->auth->can('core.update.manage');
    }

    /** @return list<string> */
    private function types(): array
    {
        return array_keys(array_filter(self::MODULES, fn (string $module): bool => $this->app->modules->enabled($module)));
    }

    /** What is meant for this installation as it is right now: after an update a notice about the old version is gone. */
    private function relevant(array $messages): array
    {
        $types = $this->types();
        $today = gmdate('Y-m-d');

        return array_values(array_filter($messages, fn (array $message): bool => in_array($message['type'], $types, true)
            && ($message['until'] === null || $message['until'] >= $today)
            && $this->isMeant($message['audience'])));
    }

    /** @param array{package: string, below: ?string}|null $audience null is everybody */
    private function isMeant(?array $audience): bool
    {
        if ($audience === null) {
            return true;
        }
        $installed = $this->installedVersion($audience['package']);

        return $installed !== null && ($audience['below'] === null || version_compare($installed, $audience['below'], '<'));
    }

    private function installedVersion(string $package): ?string
    {
        if ($package === 'core') {
            $version = $this->app->coreVersion();

            // 0.0.0 is a development checkout, not an ancient release.
            return $version !== '0.0.0' ? $version : null;
        }
        [$kind, $id] = explode(':', $package, 2);
        $manifests = $kind === 'extension' ? $this->app->extensions->discover() : [];
        // Files without an entry were copied there by hand.
        return $this->app->packages->find($kind, $id)['version'] ?? (isset($manifests[$id]) ? $manifests[$id]->version : null);
    }

    /** @return array{serial: int, messages: list<array<string, mixed>>}|null null for anything that is not signed news */
    private function verified(string $body): ?array
    {
        $file = strlen($body) <= self::MAX_BYTES ? json_decode($body, true) : null;
        $payload = is_string($file['payload'] ?? null) ? base64_decode($file['payload'], true) : false;
        $feed = is_string($payload) ? json_decode($payload, true) : null;
        if (!is_array($feed) || !is_int($feed['serial'] ?? null) || ($feed['format'] ?? null) !== self::FORMAT
            || !is_array($feed['messages'] ?? null) || !is_string($file['signature'] ?? null)) {
            return null;
        }
        try {
            ($this->signatures ?? $this->app->packageSignature)->verify($file['signature'], self::PACKAGE, (string) $feed['serial'], hash('sha256', $payload));
        } catch (UpdateException) {
            return null;
        }

        return ['serial' => $feed['serial'], 'messages' => array_values(array_filter(array_map(self::message(...), $feed['messages'])))];
    }

    /**
     * One message in the form it is kept in, or null for one this version
     * does not understand - it may have been written for a later one, and
     * showing it to the wrong people is worse than leaving it out.
     */
    private static function message(mixed $raw): ?array
    {
        if (!is_array($raw) || !is_string($raw['id'] ?? null) || !isset(self::MODULES[is_string($raw['type'] ?? null) ? $raw['type'] : ''])) {
            return null;
        }
        $texts = static fn (mixed $value): array => is_array($value) ? array_filter($value, static fn (mixed $text): bool => is_string($text) && $text !== '') : [];
        $title = $texts($raw['title'] ?? null);
        $until = $raw['until'] ?? null;
        $audience = $raw['audience'] ?? null;
        if ($audience !== null) {
            if (!is_array($audience) || array_diff_key($audience, ['package' => 1, 'below' => 1]) !== [] || !is_string($audience['below'] ?? '')
                || !is_string($audience['package'] ?? null) || preg_match('/^(core|(extension|theme):[a-z0-9_-]+)$/', $audience['package']) !== 1) {
                return null;
            }
            $audience = ['package' => $audience['package'], 'below' => $audience['below'] ?? null];
        }
        if ($title === [] || !($until === null || is_string($until))) {
            return null;
        }
        $url = $raw['url'] ?? null;

        return [
            'id' => $raw['id'], 'type' => $raw['type'], 'date' => is_string($raw['date'] ?? null) ? $raw['date'] : '', 'until' => $until,
            'title' => $title, 'text' => $texts($raw['text'] ?? null), 'audience' => $audience,
            'url' => is_string($url) && preg_match('#^https://[^\s"\'<>]+$#', $url) === 1 ? $url : null,
        ];
    }

    /** @param array<string, string> $texts */
    private static function inLanguage(array $texts, string $locale): string
    {
        return $texts[$locale] ?? $texts['en'] ?? $texts['de'] ?? (string) reset($texts);
    }

    /** @return array{checked_at: int, serial: int, messages: list<array<string, mixed>>, reported: list<string>} */
    private function state(): array
    {
        $stored = json_decode($this->app->settings->get(self::SETTING), true);

        return (is_array($stored) ? $stored : []) + ['checked_at' => 0, 'serial' => 0, 'messages' => [], 'reported' => []];
    }

    private function save(array $state): void
    {
        $this->app->settings->set(self::SETTING, json_encode($state, JSON_THROW_ON_ERROR));
    }

    /** @return array<int, list<string>> */
    private function closed(): array
    {
        $stored = json_decode($this->app->settings->get(self::SETTING_CLOSED), true);

        return is_array($stored) ? $stored : [];
    }
}
