<?php
declare(strict_types=1);

// ---------------------------------------------------------------- output

/** Escape for HTML. */
function e($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** URL of a path inside the application, e.g. url('admin/exams.php'). */
function url(string $path = '', array $query = []): string
{
    static $base = null;
    if ($base === null) {
        $base = rtrim((string)config('base_url', ''), '/');
        if ($base === '' && isset($_SERVER['SCRIPT_NAME'], $_SERVER['SCRIPT_FILENAME'])) {
            $script = str_replace('\\', '/', (string)realpath($_SERVER['SCRIPT_FILENAME']));
            $root = str_replace('\\', '/', APP_ROOT);
            $relative = ltrim(substr($script, strlen($root)), '/');
            $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME']);
            $base = rtrim(substr($scriptName, 0, strlen($scriptName) - strlen($relative)), '/');
        }
    }
    $u = $base . '/' . ltrim($path, '/');
    if ($query) {
        $u .= '?' . http_build_query($query);
    }
    return $u;
}

function asset(string $path): string
{
    $file = APP_ROOT . '/assets/' . ltrim($path, '/');
    $v = is_file($file) ? (string)filemtime($file) : APP_VERSION;
    return url('assets/' . ltrim($path, '/'), ['v' => $v]);
}

function redirect(string $path, array $query = []): void
{
    header('Location: ' . url($path, $query));
    exit;
}

function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function format_datetime(?string $value, string $format = 'j M Y, g:i a'): string
{
    if (!$value) {
        return '—';
    }
    $t = strtotime($value);
    return $t ? date($format, $t) : '—';
}

function format_duration(int $seconds): string
{
    $seconds = max(0, $seconds);
    $h = intdiv($seconds, 3600);
    $m = intdiv($seconds % 3600, 60);
    $s = $seconds % 60;
    return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
}

// ---------------------------------------------------------------- request

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function input(string $key, $default = '')
{
    $v = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $v;
}

function input_int(string $key, int $default = 0): int
{
    $v = input($key, '');
    return is_numeric($v) ? (int)$v : $default;
}

function client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

// ---------------------------------------------------------------- session & security

function send_security_headers(): void
{
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    // The camera is allowed for this site only (proctoring snapshots); nothing else may use it.
    header('Permissions-Policy: geolocation=(), microphone=(), camera=(self)');
    if (is_https()) {
        header('Strict-Transport-Security: max-age=15552000');
    }
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $secure = is_https();
    // Keep sessions in our own folder: shared hosts clear their common session folder after
    // about 24 minutes, which would sign staff out mid-way through an exam.
    $dir = APP_ROOT . '/storage/sessions';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    if (is_dir($dir) && is_writable($dir)) {
        ini_set('session.save_path', $dir);
        ini_set('session.gc_maxlifetime', '43200');
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '200');
    }
    session_name('CBTSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => url(''),
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">';
}

/** Stop the request unless it carries this session's CSRF token. */
function verify_csrf(): void
{
    $sent = $_POST['_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $sent)) {
        if (strpos((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/api/') !== false || !empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            json_response(['ok' => false, 'error' => 'Your session has expired. Please reload the page.', 'reload' => true], 419);
        }
        flash('error', 'Your session expired before the form was sent. Please try again.');
        header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? url('')));
        exit;
    }
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/**
 * True when an action has failed too often recently. Failed attempts are recorded in the
 * audit log with action "<action>_failed". With a $subject (a registration number or an
 * email, as written in the log's details) failures are counted for that account from any
 * computer; without one, for this IP address.
 *
 * On shared hosting a whole exam hall reaches the server through one public IP address,
 * so per-IP limits must stay generous and per-account limits do the real work.
 */
function too_many_attempts(string $action, int $max = 10, int $minutes = 15, ?string $subject = null): bool
{
    if ($subject !== null) {
        $stmt = db()->prepare('SELECT COUNT(*) FROM audit_log WHERE action = ? AND details = ? AND created_at > (NOW() - INTERVAL ? MINUTE)');
        $stmt->execute([$action . '_failed', $subject, $minutes]);
    } else {
        $stmt = db()->prepare('SELECT COUNT(*) FROM audit_log WHERE action = ? AND ip_address = ? AND created_at > (NOW() - INTERVAL ? MINUTE)');
        $stmt->execute([$action . '_failed', client_ip(), $minutes]);
    }
    return (int)$stmt->fetchColumn() >= $max;
}

// ---------------------------------------------------------------- audit & settings

function audit(string $action, string $details = '', ?string $actorType = null, ?int $actorId = null): void
{
    if ($actorType === null) {
        if (!empty($_SESSION['admin_id'])) {
            $actorType = 'admin';
            $actorId = (int)$_SESSION['admin_id'];
        } elseif (!empty($_SESSION['candidate_id'])) {
            $actorType = 'candidate';
            $actorId = (int)$_SESSION['candidate_id'];
        } else {
            $actorType = 'system';
        }
    }
    $stmt = db()->prepare('INSERT INTO audit_log (actor_type, actor_id, action, details, ip_address) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([$actorType, $actorId, $action, mb_substr($details, 0, 1000), client_ip()]);
}

function setting(string $name, string $default = ''): string
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (db()->query('SELECT name, value FROM settings') as $row) {
            $cache[$row['name']] = (string)$row['value'];
        }
    }
    return $cache[$name] ?? $default;
}

function save_setting(string $name, string $value): void
{
    $stmt = db()->prepare('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
    $stmt->execute([$name, $value]);
}

function logo_url(): ?string
{
    $logo = setting('logo_file');
    if ($logo !== '' && is_file(APP_ROOT . '/assets/uploads/' . $logo)) {
        return asset('uploads/' . $logo);
    }
    return is_file(APP_ROOT . '/assets/img/logo.png') ? asset('img/logo.png') : null;
}

/** Inline SVG icon (stroke icons, 24px grid). */
function icon(string $name, string $class = ''): string
{
    static $paths = [
        'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
        'exam'      => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M8 13h8M8 17h5"/>',
        'users'     => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
        'monitor'   => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'results'   => '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>',
        'shield'    => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        'settings'  => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'log'       => '<path d="M12 8v4l3 3"/><circle cx="12" cy="12" r="9"/>',
        'logout'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5M21 12H9"/>',
        'plus'      => '<path d="M12 5v14M5 12h14"/>',
        'upload'    => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M17 8l-5-5-5 5M12 3v12"/>',
        'download'  => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M7 10l5 5 5-5M12 15V3"/>',
        'edit'      => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
        'trash'     => '<path d="M3 6h18M8 6V4h8v2M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>',
        'clock'     => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'flag'      => '<path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><path d="M4 22v-7"/>',
        'check'     => '<path d="M20 6L9 17l-5-5"/>',
        'x'         => '<path d="M18 6L6 18M6 6l12 12"/>',
        'left'      => '<path d="M15 18l-6-6 6-6"/>',
        'right'     => '<path d="M9 18l6-6-6-6"/>',
        'calc'      => '<rect x="4" y="2" width="16" height="20" rx="2"/><path d="M8 6h8M8 11h.01M12 11h.01M16 11h.01M8 15h.01M12 15h.01M16 15h.01M8 19h.01M12 19h4"/>',
        'wifi'      => '<path d="M5 12.55a11 11 0 0 1 14 0M8.5 16.4a6 6 0 0 1 7 0M12 20h.01M2 8.8a16 16 0 0 1 20 0"/>',
        'wifi-off'  => '<path d="M1 1l22 22M16.7 11.1A11 11 0 0 1 19 12.6M5 12.6a11 11 0 0 1 5.2-2.5M10.7 5.1A16 16 0 0 1 22 8.8M2 8.8a16 16 0 0 1 4.5-2.9M8.5 16.4a6 6 0 0 1 7 0M12 20h.01"/>',
        'megaphone' => '<path d="M3 11v2a1 1 0 0 0 1 1h2l5 4V6L6 10H4a1 1 0 0 0-1 1z"/><path d="M15.5 8.5a5 5 0 0 1 0 7M19 5a10 10 0 0 1 0 14"/>',
        'search'    => '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/>',
        'eye'       => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'refresh'   => '<path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/>',
        'printer'   => '<path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
        'user'      => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/>',
        'menu'      => '<path d="M3 6h18M3 12h18M3 18h18"/>',
        'alert'     => '<path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
        'play'      => '<path d="M6 4l14 8-14 8z"/>',
        'layers'    => '<path d="M12 2l10 5-10 5L2 7z"/><path d="M2 17l10 5 10-5M2 12l10 5 10-5"/>',
        'calendar'  => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'lock'      => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'building'  => '<path d="M3 21h18M5 21V7l7-4 7 4v14M9 21v-6h6v6M9 10h.01M15 10h.01"/>',
        'up'        => '<path d="M18 15l-6-6-6 6"/>',
        'down'      => '<path d="M6 9l6 6 6-6"/>',
        'award'     => '<circle cx="12" cy="8" r="6"/><path d="M8.2 13.4L7 22l5-3 5 3-1.2-8.6"/>',
        'filter'    => '<path d="M22 3H2l8 9.5V19l4 2v-8.5z"/>',
        'image'     => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/>',
        'database'  => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.7-4 3-9 3s-9-1.3-9-3M3 5v14c0 1.7 4 3 9 3s9-1.3 9-3V5"/>',
        'grid'      => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/>',
        'list'      => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
        'activity'  => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
        'card'      => '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/>',
        'scroll'    => '<path d="M8 21h10a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2H8a2 2 0 0 0-2 2v14a2 2 0 0 1-2 2"/><path d="M10 8h6M10 12h6M10 16h4"/>',
    ];
    $p = $paths[$name] ?? '';
    return '<svg class="icon ' . e($class) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

// ---------------------------------------------------------------- admin auth

const ROLE_LABELS = [
    'superadmin'  => 'Head of Exam Office',
    'admin'       => 'Exam officer',
    'ict'         => 'ICT administrator',
    'invigilator' => 'Invigilator',
];

/**
 * What each role may do.
 *   view      see candidates, papers and sittings     monitor   live monitor, add time, lock/unlock
 *   manage    set papers, questions and candidates     results   see scores and answer keys
 *   release   show results to candidates, or hide them (ICT only)   admins / settings   staff accounts, portal settings
 *   cards     make, print and withdraw result scratch cards (Head of Exam Office and ICT)
 *   publish   make papers available to candidates, close them, submit unfinished attempts
 * Invigilators never see scores or answer keys, and cannot open a paper.
 */
const ROLE_ABILITIES = [
    'superadmin'  => ['view', 'monitor', 'manage', 'results', 'publish', 'admins', 'settings', 'cards'],
    'admin'       => ['view', 'monitor', 'manage', 'results', 'publish'],
    'ict'         => ['view', 'monitor', 'results', 'release', 'publish', 'admins', 'settings', 'cards'],
    'invigilator' => ['view', 'monitor'],
];

function current_admin(): ?array
{
    static $admin = false;
    if ($admin === false) {
        $admin = null;
        if (!empty($_SESSION['admin_id'])) {
            $stmt = db()->prepare('SELECT id, name, email, role, is_active FROM admins WHERE id = ?');
            $stmt->execute([(int)$_SESSION['admin_id']]);
            $row = $stmt->fetch();
            if ($row && (int)$row['is_active'] === 1) {
                $admin = $row;
            }
        }
    }
    return $admin;
}

function admin_can(string $ability): bool
{
    $a = current_admin();
    return $a !== null && in_array($ability, ROLE_ABILITIES[$a['role']] ?? [], true);
}

/** Require a signed-in administrator, optionally with an ability. */
function require_admin(string $ability = 'view'): array
{
    $a = current_admin();
    if ($a === null) {
        if (strpos((string)($_SERVER['SCRIPT_NAME'] ?? ''), 'api') !== false) {
            json_response(['ok' => false, 'error' => 'Signed out'], 401);
        }
        redirect('admin/index.php', ['next' => $_SERVER['REQUEST_URI'] ?? '']);
    }
    // Sign out after 8 hours without activity.
    if (isset($_SESSION['admin_seen']) && time() - (int)$_SESSION['admin_seen'] > 8 * 3600) {
        unset($_SESSION['admin_id']);
        flash('info', 'You were signed out after a period of inactivity.');
        redirect('admin/index.php');
    }
    $_SESSION['admin_seen'] = time();
    if (!admin_can($ability)) {
        http_response_code(403);
        flash('error', 'Your account does not have permission to do that.');
        redirect('admin/dashboard.php');
    }
    return $a;
}

// ---------------------------------------------------------------- candidate auth

function current_candidate(): ?array
{
    static $c = false;
    if ($c === false) {
        $c = null;
        if (!empty($_SESSION['candidate_id'])) {
            $stmt = db()->prepare('SELECT * FROM candidates WHERE id = ?');
            $stmt->execute([(int)$_SESSION['candidate_id']]);
            $c = $stmt->fetch() ?: null;
        }
    }
    return $c;
}

function require_candidate(): array
{
    $c = current_candidate();
    if ($c === null) {
        if (strpos((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/api/') !== false) {
            json_response(['ok' => false, 'error' => 'You are signed out. Please sign in again.', 'reload' => true], 401);
        }
        redirect('index.php');
    }
    return $c;
}

// ---------------------------------------------------------------- misc

/** Build pagination info. */
function paginate(int $total, int $perPage = 50): array
{
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min(max(1, input_int('page', 1)), $pages);
    return ['page' => $page, 'pages' => $pages, 'per_page' => $perPage, 'offset' => ($page - 1) * $perPage, 'total' => $total];
}

function pagination_links(array $p): string
{
    if ($p['pages'] <= 1) {
        return '';
    }
    $q = $_GET;
    $html = '<nav><ul class="pagination pagination-sm mb-0">';
    for ($i = 1; $i <= $p['pages']; $i++) {
        if ($p['pages'] > 12 && abs($i - $p['page']) > 2 && $i !== 1 && $i !== $p['pages']) {
            if ($i === 2 || $i === $p['pages'] - 1) {
                $html .= '<li class="page-item disabled"><span class="page-link">…</span></li>';
            }
            continue;
        }
        $q['page'] = $i;
        $html .= '<li class="page-item' . ($i === $p['page'] ? ' active' : '') . '"><a class="page-link" href="?' . e(http_build_query($q)) . '">' . $i . '</a></li>';
    }
    return $html . '</ul></nav>';
}

/** Send rows as a CSV download (opens in Excel). */
function send_csv(string $filename, array $header, iterable $rows): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows names correctly
    fputcsv($out, $header);
    foreach ($rows as $row) {
        // Stop spreadsheet formulas being injected through data (e.g. a name starting with "=").
        $row = array_map(function ($v) {
            $v = (string)$v;
            return ($v !== '' && strpos('=+-@', $v[0]) !== false && !is_numeric($v)) ? "'" . $v : $v;
        }, $row);
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

/** Read an uploaded CSV into an array of associative rows keyed by lower-cased header. */
function read_csv_upload(string $field): array
{
    if (empty($_FILES[$field]) || $_FILES[$field]['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Please choose a CSV file to upload.');
    }
    if ($_FILES[$field]['size'] > 5 * 1024 * 1024) {
        throw new RuntimeException('The file is larger than 5 MB.');
    }
    $fh = fopen($_FILES[$field]['tmp_name'], 'r');
    $header = null;
    $rows = [];
    while (($line = fgetcsv($fh)) !== false) {
        if ($header === null) {
            if (isset($line[0])) {
                $line[0] = preg_replace('/^\xEF\xBB\xBF/', '', $line[0]);
            }
            $header = array_map(function ($h) {
                return strtolower(trim(preg_replace('/\s+/', '_', (string)$h)));
            }, $line);
            continue;
        }
        if (count(array_filter($line, function ($v) { return trim((string)$v) !== ''; })) === 0) {
            continue;
        }
        $row = [];
        foreach ($header as $i => $h) {
            $row[$h] = to_utf8(trim((string)($line[$i] ?? '')));
        }
        $rows[] = $row;
    }
    fclose($fh);
    return $rows;
}

/** Convert text saved as Windows-1252 (e.g. by older Excel) to UTF-8. */
function to_utf8(string $s): string
{
    if ($s === '' || mb_check_encoding($s, 'UTF-8')) {
        return $s;
    }
    return mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
}

// ---------------------------------------------------------------- passports and media

/** Save an uploaded passport for a candidate. Returns the stored file name. */
function store_candidate_photo(int $candidateId, string $tmpFile, int $size): string
{
    if ($size <= 0 || $size > 2 * 1024 * 1024) {
        throw new RuntimeException('A passport photo must be an image under 2 MB.');
    }
    $info = @getimagesize($tmpFile);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($types[$info[2]])) {
        throw new RuntimeException('A passport photo must be a JPG, PNG or WebP image.');
    }
    $dir = APP_ROOT . '/storage/photos';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $name = $candidateId . '-' . bin2hex(random_bytes(6)) . '.' . $types[$info[2]];
    if (!(is_uploaded_file($tmpFile) ? move_uploaded_file($tmpFile, "$dir/$name") : copy($tmpFile, "$dir/$name"))) {
        throw new RuntimeException('The photo could not be saved. Check that storage/photos is writable.');
    }
    $old = db()->prepare('SELECT photo FROM candidates WHERE id = ?');
    $old->execute([$candidateId]);
    $previous = (string)$old->fetchColumn();
    db()->prepare('UPDATE candidates SET photo = ? WHERE id = ?')->execute([$name, $candidateId]);
    if ($previous !== '' && is_file("$dir/$previous")) {
        @unlink("$dir/$previous");
    }
    return $name;
}

/** URL of a candidate's passport, or null when there is none. */
function photo_url(array $candidate): ?string
{
    if (empty($candidate['photo'])) {
        return null;
    }
    return url('media.php', ['photo' => (int)$candidate['id'], 'v' => substr(md5((string)$candidate['photo']), 0, 8)]);
}

/** A passport image, or the nursing emblem when no photo has been uploaded. */
function passport(array $candidate, string $class = ''): string
{
    $src = photo_url($candidate);
    if ($src) {
        return '<img class="passport ' . e($class) . '" src="' . e($src) . '" alt="Passport of ' . e($candidate['full_name']) . '">';
    }
    return '<span class="passport passport-none ' . e($class) . '" title="No passport uploaded">' . nurse_emblem() . '</span>';
}

/** Nursing emblem (cap with a cross) used in place of a missing passport. */
function nurse_emblem(): string
{
    return '<svg viewBox="0 0 64 64" aria-hidden="true"><circle cx="32" cy="32" r="32" fill="#e8ecf8"/>'
        . '<circle cx="32" cy="35" r="11" fill="#c5cde8"/><path d="M12 60c2-11 10-16 20-16s18 5 20 16z" fill="#c5cde8"/>'
        . '<path d="M17 22c0-6 7-10 15-10s15 4 15 10v4H17z" fill="#fff" stroke="#2b4199" stroke-width="2"/>'
        . '<rect x="29" y="14.5" width="6" height="10" rx="1" fill="#e2231a"/><rect x="27" y="16.5" width="10" height="6" rx="1" fill="#e2231a"/></svg>';
}

/** A score for staff screens. Staff without the results permission see that it is restricted. */
function staff_score($percent): string
{
    if (!admin_can('results')) {
        return '<span class="text-muted small" title="Scores are visible to the Exam Office and ICT only">' . icon('lock') . 'Restricted</span>';
    }
    return $percent !== null ? e(number_format((float)$percent, 1)) . '%' : '—';
}

// ---------------------------------------------------------------- candidate PINs

/**
 * Give candidates new sign-in PINs. Only the hash is stored, so a PIN can be shown (and printed)
 * once, when it is issued. Returns [candidate id => PIN].
 */
function issue_pins(array $candidateIds, bool $onlyMissing): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $candidateIds))));
    if (!$ids) {
        return [];
    }
    if ($onlyMissing) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = db()->prepare("SELECT id FROM candidates WHERE id IN ($in) AND pin_hash IS NULL");
        $s->execute($ids);
        $ids = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
    }
    $u = db()->prepare('UPDATE candidates SET pin_hash = ?, pin_issued_at = ? WHERE id = ?');
    $out = [];
    $now = date('Y-m-d H:i:s');
    foreach ($ids as $id) {
        $pin = (string)random_int(100000, 999999);
        // A cheaper hash cost keeps issuing hundreds of PINs fast; the per-account limit stops guessing.
        $u->execute([password_hash($pin, PASSWORD_BCRYPT, ['cost' => 8]), $now, $id]);
        $out[$id] = $pin;
    }
    if ($out) {
        audit('pins_issued', count($out) . ' candidate(s)' . ($onlyMissing ? '' : ', replacing earlier PINs'));
    }
    return $out;
}

// ---------------------------------------------------------------- question pictures

/** Save a picture for a question (kept outside the public folders). Returns the stored name. */
function store_question_image(int $questionId, string $tmpFile, int $size): string
{
    if ($size <= 0 || $size > 3 * 1024 * 1024) {
        throw new RuntimeException('pictures must be under 3 MB');
    }
    $info = @getimagesize($tmpFile);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
    if (!$info || !isset($types[$info[2]])) {
        throw new RuntimeException('not a JPG, PNG, GIF or WebP picture');
    }
    $dir = APP_ROOT . '/storage/questions';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $name = $questionId . '-' . bin2hex(random_bytes(6)) . '.' . $types[$info[2]];
    // copy, not move: one uploaded picture may be used by several questions.
    if (!copy($tmpFile, "$dir/$name")) {
        throw new RuntimeException('could not be saved; check that storage/questions is writable');
    }
    $old = db()->prepare('SELECT image FROM questions WHERE id = ?');
    $old->execute([$questionId]);
    $previous = (string)$old->fetchColumn();
    db()->prepare('UPDATE questions SET image = ? WHERE id = ?')->execute([$name, $questionId]);
    if ($previous !== '' && $previous !== $name && is_file("$dir/$previous")) {
        // Another question uploaded from the same file may share it; only delete when unused.
        $u = db()->prepare('SELECT COUNT(*) FROM questions WHERE image = ?');
        $u->execute([$previous]);
        if (!(int)$u->fetchColumn()) {
            @unlink("$dir/$previous");
        }
    }
    return $name;
}

function question_image_url(array $q): ?string
{
    return empty($q['image']) ? null : url('media.php', ['q' => (int)$q['id'], 'v' => substr(md5((string)$q['image']), 0, 8)]);
}

/** A short code that ties a printed result to the stored attempt; a changed score gives a different code. */
function result_code(array $attempt): string
{
    $key = (string)(config('app_key') ?: config('db.password', '') . config('db.name', ''));
    $h = strtoupper(hash_hmac('sha256', $attempt['id'] . '|' . $attempt['candidate_id'] . '|' . $attempt['exam_id'] . '|' . $attempt['correct_count'] . '/' . $attempt['total_count'] . '|' . $attempt['submitted_at'], $key));
    return substr($h, 0, 4) . '-' . substr($h, 4, 4) . '-' . (int)$attempt['id'];
}

// ---------------------------------------------------------------- grades

/** The default grading scale: lowest percentage for the grade, the letter, and the remark. */
const DEFAULT_GRADE_SCALE = "70 A Excellent\n60 B Very good\n50 C Good\n45 D Fair\n40 E Poor\n0 F Fail";

/**
 * The grading scale from Settings, highest band first: [['min' => 70.0, 'letter' => 'A', 'remark' => 'Excellent'], ...].
 * Each line of the setting is "minimum letter remark", e.g. "70 A Excellent".
 */
function grade_scale(): array
{
    static $scale = null;
    if ($scale === null) {
        $scale = parse_grade_scale(setting('grade_scale', DEFAULT_GRADE_SCALE)) ?: parse_grade_scale(DEFAULT_GRADE_SCALE);
    }
    return $scale;
}

/** Parse a grading scale; returns [] if it is not usable (it must cover 0%). */
function parse_grade_scale(string $text): array
{
    $bands = [];
    foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
        if (!preg_match('/^\s*(\d{1,3}(?:\.\d+)?)\s*%?\s*[-:=,]?\s*([A-Za-z][A-Za-z0-9+\-]{0,3})\b\s*[-:,]?\s*(.*)$/u', $line, $m)) {
            continue;
        }
        $min = (float)$m[1];
        if ($min < 0 || $min > 100) {
            continue;
        }
        $bands[] = ['min' => $min, 'letter' => strtoupper($m[2]), 'remark' => trim($m[3])];
    }
    usort($bands, function ($a, $b) { return $b['min'] <=> $a['min']; });
    return ($bands && end($bands)['min'] == 0) ? $bands : [];
}

/** The grade for a percentage: ['letter' => 'B', 'remark' => 'Very good'], or blanks when there is no score. */
function grade_for($percent): array
{
    if ($percent === null || $percent === '') {
        return ['letter' => '', 'remark' => ''];
    }
    foreach (grade_scale() as $band) {
        if ((float)$percent + 1e-9 >= $band['min']) {
            return ['letter' => $band['letter'], 'remark' => $band['remark']];
        }
    }
    return ['letter' => '', 'remark' => ''];
}

/** A coloured grade badge for screens and printouts. */
function grade_chip($percent): string
{
    $g = grade_for($percent);
    if ($g['letter'] === '') {
        return '';
    }
    $scale = grade_scale();
    $tone = $g['letter'] === $scale[0]['letter'] ? 'g-top' : ($g['letter'] === end($scale)['letter'] ? 'g-low' : 'g-mid');
    return '<span class="grade ' . $tone . '" title="' . e($g['remark']) . '">' . e($g['letter']) . '</span>';
}

// ---------------------------------------------------------------- Excel

/**
 * Send an Excel workbook (.xlsx) with one sheet and stop.
 * $title: lines printed above the table (institution, paper, date). PHP ints and floats become
 * numbers; everything else (matric numbers included) stays text, exactly as written.
 * Needs no PHP extension: the file is assembled with a small built-in zip writer.
 */
function send_xlsx(string $filename, string $sheetName, array $header, iterable $rows, array $title = []): void
{
    $x = function ($s): string {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string)$s);
        return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    };
    $col = function (int $i): string {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }
        return $s;
    };
    $widths = array_map(function ($h) { return mb_strlen((string)$h); }, $header);
    $sheetRows = [];
    $r = 0;
    foreach ($title as $k => $line) {
        $r++;
        $sheetRows[] = '<row r="' . $r . '"><c r="A' . $r . '" t="inlineStr" s="' . ($k === 0 ? 3 : 4) . '"><is><t xml:space="preserve">' . $x($line) . '</t></is></c></row>';
    }
    if ($title) {
        $r++;
    }
    $headRow = ++$r;
    $cells = '';
    foreach ($header as $i => $h) {
        $cells .= '<c r="' . $col($i) . $r . '" t="inlineStr" s="1"><is><t xml:space="preserve">' . $x($h) . '</t></is></c>';
    }
    $sheetRows[] = '<row r="' . $r . '">' . $cells . '</row>';
    foreach ($rows as $row) {
        $r++;
        $cells = '';
        foreach (array_values($row) as $i => $v) {
            $ref = $col($i) . $r;
            if (is_int($v) || is_float($v)) {
                $cells .= '<c r="' . $ref . '" s="' . (is_float($v) ? 2 : 0) . '"><v>' . (is_float($v) ? round($v, 4) : $v) . '</v></c>';
                $len = strlen((string)(is_float($v) ? number_format($v, 1) : $v));
            } elseif ($v === null || $v === '') {
                $len = 0;
            } else {
                $cells .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . $x($v) . '</t></is></c>';
                $len = mb_strlen((string)$v);
            }
            $widths[$i] = max($widths[$i] ?? 0, $len);
        }
        $sheetRows[] = '<row r="' . $r . '">' . $cells . '</row>';
    }
    $cols = '';
    foreach ($widths as $i => $w) {
        $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . min(60, max(6, $w + 2)) . '" customWidth="1"/>';
    }
    $last = $col(max(0, count($header) - 1));
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . $headRow . '" topLeftCell="A' . ($headRow + 1) . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<cols>' . $cols . '</cols><sheetData>' . implode('', $sheetRows) . '</sheetData>'
        . '<autoFilter ref="A' . $headRow . ':' . $last . max($headRow, $r) . '"/>'
        . '<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>';
    $sheetName = mb_substr(preg_replace('/[\\\\\/?*\[\]:]/u', ' ', $sheetName) ?: 'Sheet1', 0, 31);
    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . $x($sheetName) . '" sheetId="1" r:id="rId1"/></sheets><definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">\'' . str_replace("'", "''", $x($sheetName)) . '\'!$A$' . $headRow . ':$' . $last . '$' . max($headRow, $r) . '</definedName><definedName name="_xlnm.Print_Titles" localSheetId="0">\'' . str_replace("'", "''", $x($sheetName)) . '\'!$' . $headRow . ':$' . $headRow . '</definedName></definedNames></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
        'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="0.0"/></numFmts>'
            . '<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="14"/><color rgb="FF16255C"/><name val="Calibri"/></font><font><sz val="11"/><color rgb="FF555555"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF16255C"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="5"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
        'xl/worksheets/sheet1.xml' => $sheet,
    ];
    $data = zip_build($files);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) . '"');
    header('Content-Length: ' . strlen($data));
    header('Cache-Control: no-store');
    echo $data;
    exit;
}

/** Build a zip archive in memory from [name => contents] (deflated when zlib is available). */
function zip_build(array $files): string
{
    $out = '';
    $central = '';
    $time = (int)((date('Y') - 1980) << 25 | (int)date('n') << 21 | (int)date('j') << 16 | (int)date('G') << 11 | (int)date('i') << 5 | (int)date('s') >> 1);
    foreach ($files as $name => $content) {
        $crc = crc32($content);
        $deflated = function_exists('gzdeflate') ? gzdeflate($content, 6) : false;
        $method = $deflated !== false ? 8 : 0;
        $body = $deflated !== false ? $deflated : $content;
        $local = pack('VvvvVVVVvv', 0x04034b50, 20, 0x0800, $method, $time, $crc, strlen($body), strlen($content), strlen($name), 0) . $name;
        $central .= pack('VvvvvVVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $method, $time, $crc, strlen($body), strlen($content), strlen($name), 0, 0, 0, 0, 0, strlen($out)) . $name;
        $out .= $local . $body;
    }
    return $out . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), strlen($out), 0);
}
