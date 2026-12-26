<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use PDO;

final class Database
{
    /** GET_LOCK() names count for the whole database server: with several sites on one, each needs its own. */
    public static function lockName(PDO $db, string $purpose): string
    {
        return 'modulento_' . $purpose . '_' . substr(hash('sha256', (string) $db->query('SELECT DATABASE()')->fetchColumn()), 0, 32);
    }

    public static function connect(array $config): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $config['host'],
            $config['port'],
            $config['name']
        );

        return new PDO($dsn, $config['user'], $config['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            // UTC on both sides (see config.php), and strict mode so an
            // invalid or oversized value is an error instead of being
            // silently truncated to 0 or cut off.
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00', sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'",
        ]);
    }
}
