<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Closure;

/**
 * Der Kachel-Katalog des Admin-Dashboards (/admin): jede Kachel (Kern oder
 * Erweiterung) meldet sich einmal mit register() an; Sichtbarkeit und
 * Reihenfolge stellt der Betreiber unter /admin/dashboard-layout ein. Gleiche
 * "fail-open"-Logik wie Modules: alles sichtbar, in Registrierungsreihenfolge,
 * bis jemand etwas anderes einstellt - eine neu aktivierte Erweiterung taucht
 * also von selbst (am Ende ihrer Zone) auf, ohne dass jemand das freischalten
 * müsste.
 *
 * Eine Kachel gehört zu einer von drei Zonen ('charts', die Reihe mit den
 * Diagrammen, und 'main'/'side', die zwei Spalten darunter); die Reihenfolge wird nur innerhalb derselben Zone
 * verändert - eine Kachel kann nicht die Zone wechseln, das feste
 * Layout bleibt so einfach wie es ist.
 */
final class AdminDashboard
{
    private const ORDER_SETTING = 'core.admin_dashboard_order';
    private const HIDDEN_SETTING = 'core.admin_dashboard_hidden';

    /** Kern-Kacheln, die erst jemand einschalten muss - das Dashboard soll von sich aus schlank sein. */
    private const HIDDEN_BY_DEFAULT = ['core.quick_actions'];

    /** @var array<string, array{label_key: string, template: string, data: Closure, zone: string}> */
    private array $widgets = [];

    public function __construct(private Settings $settings)
    {
    }

    public function register(string $id, string $labelKey, string $template, Closure $data, string $zone = 'main'): void
    {
        $this->widgets[$id] = ['label_key' => $labelKey, 'template' => $template, 'data' => $data, 'zone' => $zone];
    }

    /** @return array<string, array{label_key: string, zone: string}> in Registrierungsreihenfolge, für die Einstellungs-Seite */
    public function all(): array
    {
        return array_map(fn (array $w) => ['label_key' => $w['label_key'], 'zone' => $w['zone']], $this->widgets);
    }

    /** @return list<string> jede bekannte Id, gespeicherte Reihenfolge zuerst, Rest in Registrierungsreihenfolge angehängt */
    public function effectiveOrder(): array
    {
        $stored = array_values(array_intersect(
            array_filter(explode(',', $this->settings->get(self::ORDER_SETTING, ''))),
            array_keys($this->widgets)
        ));

        return array_values(array_unique(array_merge($stored, array_keys($this->widgets))));
    }

    /** @return list<string> */
    public function hiddenIds(): array
    {
        return array_values(array_intersect(
            array_filter(explode(',', $this->settings->get(self::HIDDEN_SETTING, implode(',', self::HIDDEN_BY_DEFAULT)))),
            array_keys($this->widgets)
        ));
    }

    /** @return list<array{id: string, label_key: string, template: string, data: Closure, zone: string}> effectiveOrder() minus hiddenIds(), unresolved - der Aufrufer ruft data() auf */
    public function visible(): array
    {
        $hidden = $this->hiddenIds();

        return array_values(array_filter(array_map(
            fn (string $id) => ['id' => $id] + $this->widgets[$id],
            array_diff($this->effectiveOrder(), $hidden)
        )));
    }

    /** @param list<string> $ids jede hier genannte, bekannte Id wird ausgeblendet */
    public function setHidden(array $ids): void
    {
        $this->settings->set(self::HIDDEN_SETTING, implode(',', array_values(array_intersect($ids, array_keys($this->widgets)))));
    }

    public function move(string $id, string $direction): void
    {
        $zone = $this->widgets[$id]['zone'] ?? null;
        if ($zone === null) {
            return;
        }

        $order = $this->effectiveOrder();
        $position = array_search($id, $order, true);
        if ($position === false) {
            return;
        }

        $step = $direction === 'up' ? -1 : 1;
        for ($neighbor = $position + $step; $neighbor >= 0 && $neighbor < count($order); $neighbor += $step) {
            if (($this->widgets[$order[$neighbor]]['zone'] ?? null) === $zone) {
                [$order[$position], $order[$neighbor]] = [$order[$neighbor], $order[$position]];
                break;
            }
        }

        $this->settings->set(self::ORDER_SETTING, implode(',', $order));
    }
}
