<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';
require_once __DIR__ . '/scan/ScanControl.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

auth_require_api('scan');

// Form field -> command line option. Compare with "php scan.php --help".
const SCAN_FLAGS = [
    'quick'        => '--quick',
    'retag'        => '--retag',
    'dry_run'      => '--dry-run',
    'no_thumbs'    => '--no-thumbs',
    'typ_existing' => '--typ-existing',
];

function out(array $data, int $code = 200)
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function phpCli(): string
{
    if (defined('PHP_CLI') && PHP_CLI !== '') {
        return (string)PHP_CLI;
    }
    $b = PHP_BINARY;
    if ($b !== '' && preg_match('~/php(\d+(\.\d+)*)?(\.exe)?$~i', str_replace('\\', '/', $b))) {
        return $b;
    }
    return 'php';
}

/** Absolute path if it exists and lies inside MUSIC_ROOT. */
function resolveInRoot(string $path): ?string
{
    $base = realpath(MUSIC_ROOT);
    if ($base === false) {
        return null;
    }
    $isAbs = (bool)preg_match('~^([A-Za-z]:[\\\\/]|/|\\\\\\\\)~', $path);
    $real = realpath($isAbs ? $path : $base . DIRECTORY_SEPARATOR . $path);
    if ($real === false || !is_dir($real)) {
        return null;
    }
    $b = rtrim(str_replace('\\', '/', $base), '/');
    $r = rtrim(str_replace('\\', '/', $real), '/');
    if (PHP_OS_FAMILY === 'Windows') {
        $b = strtolower($b);
        $r = strtolower($r);
    }
    return ($r === $b || str_starts_with($r, $b . '/')) ? $real : null;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = $_POST;
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false) {
    $j = json_decode((string)file_get_contents('php://input'), true);
    if (is_array($j)) {
        $in = $j;
    }
}
$action = (string)($_GET['action'] ?? $in['action'] ?? 'status');

if ($method === 'POST' && !empty($_SERVER['HTTP_ORIGIN']) && !empty($_SERVER['HTTP_HOST'])) {
    $o = parse_url((string)$_SERVER['HTTP_ORIGIN']);
    $originHost = strtolower(($o['host'] ?? '') . (isset($o['port']) ? ':' . $o['port'] : ''));
    if ($originHost !== strtolower((string)$_SERVER['HTTP_HOST'])) {
        out(['error' => 'Request from a foreign origin rejected.'], 403);
    }
}

switch ($action) {
    case 'status':
        out(['ok' => true] + ScanControl::read() + ['log' => ScanControl::logTail()]);

    case 'stop':
        if ($method !== 'POST') {
            out(['error' => 'POST required.'], 405);
        }
        if (!ScanControl::isRunning()) {
            out(['error' => 'No scan is running.'], 409);
        }
        ScanControl::requestStop();
        out(['ok' => true, 'message' => 'Stop requested.']);

    case 'start':
        if ($method !== 'POST') {
            out(['error' => 'POST required.'], 405);
        }
        if (ScanControl::isRunning()) {
            out(['error' => 'A scan is already running.'], 409);
        }

        $typ = (string)($in['typ'] ?? '');
        $path = trim((string)($in['path'] ?? ''));
        if (!in_array($typ, ['music', 'sfx', 'unknown'], true)) {
            out(['error' => 'Please select a type.'], 400);
        }
        if ($path === '') {
            out(['error' => 'Please enter a path.'], 400);
        }
        $real = resolveInRoot($path);
        if ($real === null) {
            out(['error' => 'Path not found or outside the music folder.'], 400);
        }

        $licenseId = (int)($in['license'] ?? 0);
        if ($licenseId <= 0) {
            out(['error' => 'Please select a license.'], 400);
        }
        $st = db()->prepare('SELECT COUNT(*) FROM licenses WHERE id = ?');
        $st->execute([$licenseId]);
        if ((int)$st->fetchColumn() === 0) {
            out(['error' => 'The selected license does not exist.'], 400);
        }

        if (!function_exists('popen') && !function_exists('exec')) {
            out(['error' => 'popen/exec are disabled in PHP (disable_functions).'], 500);
        }

        $parts = [phpCli(), __DIR__ . '/scan.php', $real, '--typ=' . $typ, '--license=' . $licenseId];
        foreach (SCAN_FLAGS as $field => $flag) {
            if (filter_var($in[$field] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $parts[] = $flag;
            }
        }
        $cmd = implode(' ', array_map('escapeshellarg', $parts));
        $log = escapeshellarg(ScanControl::path('scan.log'));
        $stamp = date('Y-m-d H:i:s');

        @unlink(ScanControl::path('scan.log'));
        if (PHP_OS_FAMILY === 'Windows') {
            pclose(popen('start "" /B ' . $cmd . ' > ' . $log . ' 2>&1', 'r'));
        } else {
            exec('nohup ' . $cmd . ' > ' . $log . ' 2>&1 &');
        }

        $st = null;
        for ($i = 0; $i < 27; $i++) {
            usleep(150000);
            $st = ScanControl::read();
            if (($st['started'] ?? '') >= $stamp) {
                break;
            }
        }
        if (($st['started'] ?? '') < $stamp) {
            out(['error' => 'Scan could not be started.', 'log' => ScanControl::logTail()], 500);
        }
        out(['ok' => true] + $st + ['log' => ScanControl::logTail()]);

    default:
        out(['error' => 'Unknown action.'], 400);
}