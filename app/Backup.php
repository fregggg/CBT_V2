<?php
declare(strict_types=1);

/**
 * Database backups written by PHP itself (shared hosting rarely allows mysqldump).
 * Files go to storage/backups as .sql.gz and can be restored with phpMyAdmin's Import.
 */
final class Backup
{
    public static function dir(): string
    {
        $dir = APP_ROOT . '/storage/backups';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        return $dir;
    }

    /** Write a full backup and remove old ones. Returns the file name. */
    public static function create(string $label = 'manual'): string
    {
        @set_time_limit(300);
        $pdo = db();
        $gz = function_exists('gzopen');
        $name = 'cbt-' . date('Y-m-d-His') . '-' . preg_replace('/[^a-z]/', '', $label) . ($gz ? '.sql.gz' : '.sql');
        $path = self::dir() . '/' . $name;
        $fh = $gz ? gzopen($path, 'wb6') : fopen($path, 'wb');
        if (!$fh) {
            throw new RuntimeException('Could not write to storage/backups. Check that the folder is writable.');
        }
        $write = function (string $s) use ($fh, $gz) {
            $gz ? gzwrite($fh, $s) : fwrite($fh, $s);
        };

        $write("-- CBT backup of `" . config('db.name') . "`, " . date('Y-m-d H:i:s') . ", version " . APP_VERSION . "\n");
        $write("-- Restore: phpMyAdmin > select the database > Import > choose this file.\n");
        $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n");

        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $create = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
            $write("DROP TABLE IF EXISTS `$table`;\n$create;\n\n");
            $rows = $pdo->query("SELECT * FROM `$table`", PDO::FETCH_NUM);
            $batch = [];
            foreach ($rows as $row) {
                $batch[] = '(' . implode(',', array_map(function ($v) use ($pdo) {
                    return $v === null ? 'NULL' : $pdo->quote((string)$v);
                }, $row)) . ')';
                if (count($batch) === 200) {
                    $write("INSERT INTO `$table` VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }
            if ($batch) {
                $write("INSERT INTO `$table` VALUES\n" . implode(",\n", $batch) . ";\n");
            }
            $write("\n");
        }
        $write("SET FOREIGN_KEY_CHECKS = 1;\n");
        $gz ? gzclose($fh) : fclose($fh);

        save_setting('last_backup', date('Y-m-d H:i:s'));
        self::prune();
        return $name;
    }

    /** Backups, newest first: [name, size, time]. */
    public static function all(): array
    {
        $out = [];
        foreach (glob(self::dir() . '/cbt-*.sql*') ?: [] as $f) {
            $out[] = ['name' => basename($f), 'size' => filesize($f), 'time' => filemtime($f)];
        }
        usort($out, function ($a, $b) { return $b['time'] <=> $a['time']; });
        return $out;
    }

    public static function path(string $name): ?string
    {
        $name = basename($name);
        $p = self::dir() . '/' . $name;
        return preg_match('/^cbt-[\w-]+\.sql(\.gz)?$/', $name) && is_file($p) ? $p : null;
    }

    /** Keep the newest N backups (setting backup_keep). */
    public static function prune(): void
    {
        $keep = max(3, (int)setting('backup_keep', '14'));
        foreach (array_slice(self::all(), $keep) as $old) {
            @unlink(self::dir() . '/' . $old['name']);
        }
    }
}
