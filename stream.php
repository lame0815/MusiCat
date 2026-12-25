<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';

const ALLOWED_TYPES = [
    'wav' => 'audio/wav',
    'mp3' => 'audio/mpeg',
];

auth_require('view');
session_write_close();   // release the session lock before streaming

function fail(int $code, string $msg): never {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    exit($msg);
}

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    fail(400, 'Invalid ID.');
}

$st = db()->prepare('SELECT rel_path, ext FROM tracks WHERE id = ? AND missing = 0');
$st->execute([$id]);
$track = $st->fetch();
if (!$track) {
    fail(404, 'Entry not found.');
}

$ext = strtolower((string)$track['ext']);
if (!isset(ALLOWED_TYPES[$ext])) {
    fail(415, 'File type not allowed.');
}

$base = realpath(MUSIC_ROOT);
if ($base === false) {
    fail(500, 'Music folder not reachable.');
}

$full = realpath($base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string)$track['rel_path']));
if ($full === false || !is_file($full)) {
    fail(404, 'File not found.');
}

$baseCmp = rtrim($base, '\\/') . DIRECTORY_SEPARATOR;
$inside = DIRECTORY_SEPARATOR === '\\'
    ? stripos($full, $baseCmp) === 0
    : strpos($full, $baseCmp) === 0;
if (!$inside) {
    fail(403, 'Access denied.');
}

$size = filesize($full);
$mtime = filemtime($full);
if ($size === false || $mtime === false) {
    fail(500, 'File not readable.');
}

$etag = '"' . sha1($full . $size . $mtime) . '"';

$fh = fopen($full, 'rb');
if ($fh === false) {
    fail(500, 'Cannot open file.');
}

while (ob_get_level() > 0) {
    ob_end_clean();
}
@ini_set('zlib.output_compression', '0');
set_time_limit(0);
ignore_user_abort(false);

$start = 0;
$end = $size - 1;
$status = 200;

$range = $_SERVER['HTTP_RANGE'] ?? '';
if ($range !== '' && $size > 0) {
    if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m) || ($m[1] === '' && $m[2] === '')) {
        header('Content-Range: bytes */' . $size);
        fail(416, 'Invalid range.');
    }
    if ($m[1] === '') {
        $len = (int)$m[2];
        if ($len <= 0) {
            header('Content-Range: bytes */' . $size);
            fail(416, 'Invalid range.');
        }
        $start = max(0, $size - $len);
    } else {
        $start = (int)$m[1];
        if ($m[2] !== '') {
            $end = min((int)$m[2], $size - 1);
        }
    }
    if ($start > $end || $start >= $size) {
        header('Content-Range: bytes */' . $size);
        fail(416, 'Range not satisfiable.');
    }
    $status = 206;
}

$length = $end - $start + 1;

http_response_code($status);
header('Content-Type: ' . ALLOWED_TYPES[$ext]);
header('Accept-Ranges: bytes');
header('Content-Length: ' . $length);
header('Content-Disposition: inline; filename="track-' . $id . '.' . $ext . '"');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
header('ETag: ' . $etag);
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
if ($status === 206) {
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    fclose($fh);
    exit;
}

if ($start > 0) {
    fseek($fh, $start);
}

$remaining = $length;
$chunk = 8192 * 8;
while ($remaining > 0 && !feof($fh)) {
    $buf = fread($fh, (int)min($chunk, $remaining));
    if ($buf === false || $buf === '') {
        break;
    }
    echo $buf;
    $remaining -= strlen($buf);
    flush();
    if (connection_aborted()) {
        break;
    }
}
fclose($fh);