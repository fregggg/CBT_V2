<?php
/**
 * Loaded first by every page: configuration, error handling, session, database and helpers.
 * Compatible with PHP 7.4 and later.
 */
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_VERSION', '2.5.0');

$configFile = APP_ROOT . '/config/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    exit('<!doctype html><meta charset="utf-8"><title>Not set up</title><div style="font-family:system-ui;max-width:560px;margin:80px auto;padding:24px;border:1px solid #ddd;border-radius:8px"><h2 style="margin-top:0">This system is not set up yet</h2><p>Configuration missing. Open <a href="setup.php">setup.php</a> to connect it to its database.</p></div>');
}
$GLOBALS['config'] = require $configFile;

date_default_timezone_set(config('timezone', 'Africa/Lagos'));

$isDev = config('environment') === 'development';
error_reporting(E_ALL);
ini_set('display_errors', $isDev ? '1' : '0');
ini_set('log_errors', '1');
if (!is_dir(APP_ROOT . '/storage/logs')) {
    @mkdir(APP_ROOT . '/storage/logs', 0750, true);
}
ini_set('error_log', APP_ROOT . '/storage/logs/php-error.log');

set_exception_handler(function (Throwable $e) use ($isDev) {
    error_log('Uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    $wantsJson = (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
        || (isset($_SERVER['SCRIPT_NAME']) && strpos($_SERVER['SCRIPT_NAME'], '/api/') !== false);
    if ($wantsJson) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['ok' => false, 'error' => $isDev ? $e->getMessage() : 'A server error occurred. Please try again.']);
    } else {
        echo '<!doctype html><meta charset="utf-8"><title>Error</title>'
           . '<div style="font-family:system-ui;max-width:560px;margin:80px auto;padding:24px;border:1px solid #ddd;border-radius:8px">'
           . '<h2 style="margin-top:0">Something went wrong</h2><p>Please try again. If it keeps happening, tell the exam administrator.</p>'
           . ($isDev ? '<pre style="white-space:pre-wrap;color:#b00">' . htmlspecialchars($e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine()) . '</pre>' : '')
           . '</div>';
    }
    exit(1);
});

require APP_ROOT . '/app/helpers.php';
require APP_ROOT . '/app/QuestionParser.php';
require APP_ROOT . '/app/ExamService.php';
require APP_ROOT . '/app/Installer.php';
require APP_ROOT . '/app/Backup.php';
require APP_ROOT . '/app/FinalResults.php';
require APP_ROOT . '/app/views/layout.php';

if (PHP_SAPI !== 'cli') {
    send_security_headers();
    start_session();
}

function config(string $key, $default = null)
{
    $value = $GLOBALS['config'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = config('db');
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], (int)($c['port'] ?? 3306), $c['name']);
        $pdo = new PDO($dsn, $c['user'], $c['password'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        // Keep MySQL's clock in step with PHP's so NOW() and date() agree.
        $pdo->exec("SET time_zone = '" . date('P') . "'");
    }
    return $pdo;
}
