<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';
require_once __DIR__ . '/inc/license.php';

auth_require('download');

function dl_fail(int $code, string $msg): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    exit($msg);
}

$id = (int)($_GET['id'] ?? 0);

$lic = license_track_info(db(), $id);
if ($lic['no_download'] && !auth_can('license_manage')) {
    dl_fail(403, 'Download blocked: ' . $lic['message']);
}

$st = db()->prepare('SELECT rel_path, filename, ext, missing, content_hash FROM tracks WHERE id = ?');
$st->execute([$id]);
$row = $st->fetch();
if (!$row || (int)$row['missing'] === 1) {
    dl_fail(404, 'File not found.');
}

$base = realpath(MUSIC_ROOT);
$full = $base === false ? false
    : realpath($base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string)$row['rel_path']));
if ($full === false || !is_file($full)) {
    dl_fail(404, 'File not found.');
}

$b = rtrim(str_replace('\\', '/', $base), '/');
$f = str_replace('\\', '/', $full);
if (PHP_OS_FAMILY === 'Windows') {
    $b = strtolower($b);
    $f = strtolower($f);
}
if (!str_starts_with($f, $b . '/')) {
    dl_fail(403, 'Access denied.');
}

$name = (string)$row['filename'];
if ($name === '') {
    $name = basename($full);
}

if (DOWNLOAD_ADD_HASH) {
    $hash = (string)($row['content_hash'] ?? '');
    $pos  = strpos($hash, ':');
    if ($pos !== false) {
        $hash = substr($hash, $pos + 1);
    }
    $hash = preg_replace('/[^0-9a-f]/i', '', $hash) ?? '';
    $hash = substr($hash, 0, max(1, min(64, (int)DOWNLOAD_HASH_LENGTH)));
    if ($hash !== '') {
        $info = pathinfo($name);
        $ext  = isset($info['extension']) && $info['extension'] !== '' ? '.' . $info['extension'] : '';
        $name = $info['filename'] . ' [' . $hash . ']' . $ext;
    }
}
$name  = preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/u', '_', $name) ?? basename($full);
$ascii = preg_replace('/[^\x20-\x7E]/', '_', $name) ?? 'download';

$types = ['mp3' => 'audio/mpeg', 'wav' => 'audio/wav'];
$mime  = $types[strtolower((string)$row['ext'])] ?? 'application/octet-stream';

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
while (ob_get_level() > 0) {
    ob_end_clean();
}
set_time_limit(0);

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($full));
header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=0');

$fh = fopen($full, 'rb');
if ($fh === false) {
    dl_fail(500, 'File not readable.');
}
while (!feof($fh) && !connection_aborted()) {
    echo fread($fh, 65536);
    flush();
}
fclose($fh);