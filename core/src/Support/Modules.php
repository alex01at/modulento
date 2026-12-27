<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

/**
 * Functions of the core an operator can switch off without losing their
 * data: a switched-off module has no routes, no menu entries and no links,
 * and its tables stay as they are. A module is on until switched off - except
 * those in OFF_BY_DEFAULT, which wait to be switched on.
 */
final class Modules
{
    /** id => language key stem for name and description in the administration */
    public const ALL = [
        'reviews' => 'core.module.reviews',
        'contact' => 'core.module.contact',
        'withdrawal' => 'core.module.withdrawal',
        'reports' => 'core.module.reports',
        'avatars' => 'core.module.avatars',
        'remember_login' => 'core.module.remember_login',
        'inbox' => 'core.module.inbox',
        'notifications' => 'core.module.notifications',
        'requests' => 'core.module.requests',
        'identity' => 'core.module.identity',
        'news' => 'core.module.news',
        'news_security' => 'core.module.news_security',
    ];

    /** Only for some sites, so off until an operator wants them. */
    public const OFF_BY_DEFAULT = ['identity'];

    /** Only of use where something is offered - left out of the list elsewhere, see App::hasMarketplace(). */
    public const MARKETPLACE = ['reviews', 'contact', 'withdrawal', 'requests'];

    private const SETTING = 'core.modules_disabled';
    /** Those of OFF_BY_DEFAULT that were switched on. */
    private const SETTING_ON = 'core.modules_enabled';

    /** @var array<string, string> id => language key stem, modules an extension brought along */
    private array $extra = [];
    /** @var string[]|null */
    private ?array $disabled = null;

    public function __construct(private Settings $settings)
    {
    }

    /**
     * An optional feature of an extension, switched off and on the same way
     * as a core module. Only exists while that extension is active - called
     * from its Extension::register(), nothing calls it otherwise.
     */
    public function register(string $id, string $labelKey): void
    {
        $this->extra[$id] = $labelKey;
        // A module registered after disabled() was already read (core's own
        // modules are checked during Kernel::registerCore(), before
        // extensions load) must not be judged against a stale, narrower
        // list of known ids.
        $this->disabled = null;
    }

    /** @return array<string, string> id => language key stem, core modules first */
    public function all(): array
    {
        return self::ALL + $this->extra;
    }

    public function enabled(string $id): bool
    {
        return isset($this->all()[$id]) && !in_array($id, $this->disabled(), true);
    }

    /** @return string[] */
    public function disabled(): array
    {
        return $this->disabled ??= array_values(array_intersect(
            array_keys($this->all()),
            array_merge($this->stored(self::SETTING), array_diff(self::OFF_BY_DEFAULT, $this->stored(self::SETTING_ON)))
        ));
    }

    /** @param string[] $enabledIds every module not named here is switched off */
    public function save(array $enabledIds): void
    {
        $this->disabled = array_values(array_diff(array_keys($this->all()), $enabledIds));
        $this->settings->set(self::SETTING, implode(',', array_diff($this->disabled, self::OFF_BY_DEFAULT)));
        $this->settings->set(self::SETTING_ON, implode(',', array_intersect(self::OFF_BY_DEFAULT, $enabledIds)));
    }

    /** @return string[] */
    private function stored(string $setting): array
    {
        return array_filter(explode(',', $this->settings->get($setting, '')));
    }
}
