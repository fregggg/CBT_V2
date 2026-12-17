<?php
declare(strict_types=1);

/**
 * Creates the tables and brings an existing database up to date.
 * Used by database/install.php (command line) and setup.php (browser, for shared hosting).
 * Safe to run any number of times: it never removes data.
 */
final class Installer
{
    /** @return string[] what was done */
    public static function run(): array
    {
        $pdo = db();
        $log = [];
        $sql = (string)file_get_contents(APP_ROOT . '/database/schema.sql');
        foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', preg_replace('/^--.*$/m', '', $sql)))) as $stmt) {
            $pdo->exec($stmt);
        }
        $log[] = 'Tables checked.';

        if (!self::hasColumn('exams', 'sitting_id')) {
            $pdo->exec('ALTER TABLE exams ADD COLUMN sitting_id INT UNSIGNED NULL AFTER id, ADD COLUMN sitting_position INT UNSIGNED NOT NULL DEFAULT 0 AFTER sitting_id,
                        ADD KEY idx_exams_sitting (sitting_id, sitting_position),
                        ADD CONSTRAINT fk_exams_sitting FOREIGN KEY (sitting_id) REFERENCES sittings(id) ON DELETE SET NULL');
            $log[] = 'Upgraded: exams can now belong to a sitting.';
        }

        $columns = [
            // 2.2: passports, proctoring, resumable clock, controlled release of results
            ['candidates', 'photo', 'VARCHAR(120) NULL AFTER semester'],
            ['exams', 'results_released_at', 'DATETIME NULL AFTER show_result'],
            ['exams', 'results_released_by', 'INT UNSIGNED NULL AFTER results_released_at'],
            ['exams', 'proctoring', 'TINYINT(1) NOT NULL DEFAULT 1 AFTER results_released_by'],
            ['exams', 'max_violations', 'INT UNSIGNED NOT NULL DEFAULT 3 AFTER proctoring'],
            ['exams', 'violation_action', "ENUM('warn','lock','submit') NOT NULL DEFAULT 'lock' AFTER max_violations"],
            ['exams', 'webcam', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER violation_action'],
            ['exams', 'pause_offline', 'TINYINT(1) NOT NULL DEFAULT 1 AFTER webcam'],
            ['attempts', 'time_used_seconds', 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER extra_seconds'],
            ['attempts', 'last_tick_at', 'DATETIME NULL AFTER time_used_seconds'],
            ['attempts', 'pausable', 'TINYINT(1) NOT NULL DEFAULT 1 AFTER last_tick_at'],
            ['attempts', 'current_index', 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER pausable'],
            ['attempts', 'violations', 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER current_index'],
            ['attempts', 'locked_at', 'DATETIME NULL AFTER violations'],
            ['attempts', 'lock_reason', 'VARCHAR(255) NULL AFTER locked_at'],
            ['attempts', 'snapshot_at', 'DATETIME NULL AFTER lock_reason'],
            // 2.3: candidate PINs, pictures in questions
            ['candidates', 'pin_hash', 'VARCHAR(255) NULL AFTER photo'],
            ['candidates', 'pin_issued_at', 'DATETIME NULL AFTER pin_hash'],
            ['questions', 'image', 'VARCHAR(120) NULL AFTER correct'],
            ['questions', 'image_ref', 'VARCHAR(190) NULL AFTER image'],
        ];
        $added = 0;
        foreach ($columns as [$table, $column, $definition]) {
            if (!self::hasColumn($table, $column)) {
                $pdo->exec("ALTER TABLE $table ADD COLUMN $column $definition");
                $added++;
                if ($table === 'attempts' && $column === 'time_used_seconds') {
                    // Attempts already running keep the old behaviour: their clock is charged from the start time.
                    $pdo->exec("UPDATE attempts SET pausable = 0 WHERE status = 'in_progress'");
                }
            }
        }
        if ($added) {
            $log[] = "Upgraded: $added new column(s) added.";
        }
        $pdo->exec("ALTER TABLE admins MODIFY role ENUM('superadmin','admin','ict','invigilator') NOT NULL DEFAULT 'admin'");
        $pdo->exec("ALTER TABLE attempts MODIFY submit_reason ENUM('candidate','timeout','admin','proctor','closed','imported') NULL");
        $pdo->exec("INSERT IGNORE INTO settings (name, value) VALUES ('require_pin', '1'), ('snapshot_days', '30'), ('backup_keep', '14')");

        foreach (['storage/logs', 'storage/sessions', 'storage/photos', 'storage/snapshots', 'storage/questions', 'storage/backups', 'storage/imports'] as $dir) {
            $path = APP_ROOT . '/' . $dir;
            if (!is_dir($path)) {
                @mkdir($path, 0750, true);
            }
        }
        $log[] = 'Database is up to date (version ' . APP_VERSION . ').';
        return $log;
    }

    public static function hasColumn(string $table, string $column): bool
    {
        $s = db()->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $s->execute([$table, $column]);
        return (int)$s->fetchColumn() > 0;
    }

    public static function adminCount(): int
    {
        try {
            return (int)db()->query('SELECT COUNT(*) FROM admins')->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function createHead(string $name, string $email, string $password): void
    {
        $email = strtolower(trim($email));
        if (trim($name) === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) {
            throw new RuntimeException('Give a name, a valid email and a password of at least 10 characters.');
        }
        $s = db()->prepare('SELECT COUNT(*) FROM admins WHERE email = ?');
        $s->execute([$email]);
        if ($s->fetchColumn()) {
            throw new RuntimeException("An account with $email already exists.");
        }
        db()->prepare("INSERT INTO admins (name, email, password_hash, role) VALUES (?, ?, ?, 'superadmin')")
            ->execute([trim($name), $email, password_hash($password, PASSWORD_DEFAULT)]);
    }
}
