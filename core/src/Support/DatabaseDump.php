<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use PDO;

/**
 * A plain-SQL dump of the whole database, written straight to a file - no
 * mysqldump binary, since an operator on ordinary shared hosting usually
 * has no shell to run one. Schema (one CREATE TABLE per table, from the
 * database's own SHOW CREATE TABLE) and data (batched INSERTs, named
 * columns so column order in the database never matters on restore).
 */
final class DatabaseDump
{
    private const BATCH_SIZE = 500;

    public function __construct(private PDO $db)
    {
    }

    public function toFile(string $path): void
    {
        $out = fopen($path, 'w');
        if ($out === false) {
            throw new BackupException('core.backup.error.not_writable', ['path' => $path]);
        }

        self::write($out, "-- Modulento database backup\n-- Created " . Clock::now() . " UTC\n\n");
        self::write($out, "SET FOREIGN_KEY_CHECKS=0;\nSET NAMES utf8mb4;\n\n");

        // All tables as they were at one moment, or an order that comes in
        // meanwhile is in one table and missing in the next. Nothing is locked.
        $mysql = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($mysql) {
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        }
        try {
            foreach ($this->tables() as $table) {
                $this->writeTable($out, $table, $mysql);
            }
        } finally {
            if ($mysql) {
                $this->db->exec('COMMIT');
            }
        }

        self::write($out, "SET FOREIGN_KEY_CHECKS=1;\n");
        // Some file systems only report a full disk here.
        if (!fclose($out)) {
            throw new BackupException('core.backup.error.not_writable', ['path' => $path]);
        }
    }

    /**
     * Half a dump looks like a whole one until somebody needs it.
     *
     * @param resource $out
     */
    private static function write($out, string $text): void
    {
        if (@fwrite($out, $text) !== strlen($text)) {
            throw new BackupException('core.backup.error.not_writable', ['path' => (string) (stream_get_meta_data($out)['uri'] ?? '')]);
        }
    }

    /** @return list<string> without views, which hold no data and which Modulento does not use */
    private function tables(): array
    {
        return $this->db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @param resource $out */
    private function writeTable($out, string $table, bool $mysql): void
    {
        $quotedTable = '`' . str_replace('`', '``', $table) . '`';

        $create = $this->db->query('SHOW CREATE TABLE ' . $quotedTable)->fetch(PDO::FETCH_ASSOC);
        self::write($out, "--\n-- {$table}\n--\nDROP TABLE IF EXISTS {$quotedTable};\n" . $create['Create Table'] . ";\n\n");

        $columns = array_map(
            fn (array $column) => '`' . str_replace('`', '``', $column['Field']) . '`',
            $this->db->query('SHOW COLUMNS FROM ' . $quotedTable)->fetchAll(PDO::FETCH_ASSOC)
        );
        if ($columns === []) {
            return;
        }

        // Row by row from the database, so a large table does not have to
        // fit into PHP's memory.
        if ($mysql) {
            $this->db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }
        $stmt = null;
        try {
            $stmt = $this->db->query('SELECT * FROM ' . $quotedTable);
            $batch = [];
            foreach ($stmt as $row) {
                $batch[] = '(' . implode(',', array_map(fn (mixed $v) => $v === null ? 'NULL' : $this->db->quote((string) $v), $row)) . ')';
                if (count($batch) >= self::BATCH_SIZE) {
                    $this->flush($out, $quotedTable, $columns, $batch);
                    $batch = [];
                }
            }
            $this->flush($out, $quotedTable, $columns, $batch);
        } finally {
            // Also after an error: an unfinished result blocks the connection.
            $stmt?->closeCursor();
            if ($mysql) {
                $this->db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            }
        }
        self::write($out, "\n");
    }

    /**
     * @param resource $out
     * @param list<string> $columns
     * @param list<string> $batch
     */
    private function flush($out, string $quotedTable, array $columns, array $batch): void
    {
        if ($batch === []) {
            return;
        }
        self::write($out, "INSERT INTO {$quotedTable} (" . implode(',', $columns) . ") VALUES\n" . implode(",\n", $batch) . ";\n");
    }
}
