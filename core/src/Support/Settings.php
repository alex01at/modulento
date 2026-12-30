<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use PDO;
use PDOException;

/**
 * Settings an administrator changes in the browser (active theme, later
 * currency, fees, legal texts ...). .env only holds what is needed before
 * the database is reachable. Names are prefixed like language keys:
 * "core." or the extension id.
 */
final class Settings
{
    /** @var array<string, string>|null */
    private ?array $values = null;

    public function __construct(private PDO $db)
    {
    }

    public function get(string $name, string $default = ''): string
    {
        return $this->all()[$name] ?? $default;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->all());
    }

    /** Removes a setting, so its default applies again. */
    public function forget(string $name): void
    {
        $this->db->prepare('DELETE FROM setting WHERE name = :name')->execute(['name' => $name]);
        $this->values = null;
    }

    public function set(string $name, string $value): void
    {
        $exists = $this->db->prepare('SELECT COUNT(*) FROM setting WHERE name = :name');
        $exists->execute(['name' => $name]);
        $update = $this->db->prepare('UPDATE setting SET value = :value WHERE name = :name');
        $values = ['name' => $name, 'value' => $value];

        if ((int) $exists->fetchColumn() > 0) {
            $update->execute($values);
        } else {
            try {
                $this->db->prepare('INSERT INTO setting (name, value) VALUES (:name, :value)')->execute($values);
            } catch (PDOException $e) {
                // 23000: another request added it in the meantime.
                if ((string) $e->getCode() !== '23000') {
                    throw $e;
                }
                $update->execute($values);
            }
        }
        $this->values = null;
    }

    /** @return array<string, string> */
    private function all(): array
    {
        if ($this->values !== null) {
            return $this->values;
        }

        try {
            $this->values = $this->db->query('SELECT name, value FROM setting')->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException $e) {
            // 42S02: the table arrives with a migration that has not run
            // yet (right after an update's files were copied).
            if ($e->getCode() !== '42S02') {
                throw $e;
            }
            $this->values = [];
        }

        return $this->values;
    }
}
