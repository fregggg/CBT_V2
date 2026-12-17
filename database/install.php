<?php
/**
 * Create the tables (or bring them up to date) and, optionally, the Head of Exam Office account.
 *
 *   php database/install.php
 *   php database/install.php --name="Exam Officer" --email=officer@example.com --password="a-long-password"
 *
 * Safe to run again. On shared hosting without a command line, open setup.php in the browser instead.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';

$opts = getopt('', ['name:', 'email:', 'password:']);
foreach (Installer::run() as $line) {
    echo $line, "\n";
}
if (!empty($opts['email'])) {
    try {
        Installer::createHead((string)($opts['name'] ?? 'Head of Exam Office'), (string)$opts['email'], (string)($opts['password'] ?? ''));
        echo "Head of Exam Office account {$opts['email']} created.\n";
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
} elseif (Installer::adminCount() === 0) {
    echo "No staff account exists yet. Run again with --name, --email and --password to create one.\n";
}
