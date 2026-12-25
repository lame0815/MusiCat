<?php
declare(strict_types=1);

// DaVinci Resolve "EDL with audio" import for productions.
// Requires prod_extract_hash() from productions_api.php (loaded before these functions run).

function prod_skip_ext(): array
{
    return ['mov', 'mp4', 'mxf', 'mkv', 'avi', 'mts', 'm2ts', 'mpg', 'mpeg', 'webm',
            'braw', 'r3d', 'png', 'jpg', 'jpeg', 'tif', 'tiff', 'psd', 'gif', 'exr', 'dpx'];
}

function prod_read_text(string $path): string
{
    $raw = (string)file_get_contents($path);
    if (str_starts_with($raw, "\xFF\xFE")) {
        return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
    }
    if (str_starts_with($raw, "\xFE\xFF")) {
        return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
    }
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        return substr($raw, 3);
    }
    if (!mb_check_encoding($raw, 'UTF-8')) {
        return mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }
    return $raw;
}

function prod_tc(string $v, float $fps): ?float
{
    $v = trim($v);
    if (!preg_match('/^(\d{1,3}):(\d{2}):(\d{2})(?:[:;.](\d{2,3}))?$/', $v, $m)) {
        return null;
    }
    $sec = (int)$m[1] * 3600 + (int)$m[2] * 60 + (int)$m[3];
    if (isset($m[4]) && $m[4] !== '') {
        $sec += (int)$m[4] / $fps;
    }
    return $sec;
}

function prod_norm_track(string $t): string
{
    $t = strtoupper(trim($t));
    return in_array($t, ['A', 'V'], true) ? $t . '1' : $t;
}

function prod_match_track(PDO $db, string $clip): ?array
{
    $stem = pathinfo($clip, PATHINFO_FILENAME);

    $hash = prod_extract_hash($clip);
    if ($hash !== null) {
        $st = $db->prepare(
            'SELECT id, title, filename, license_id FROM tracks
             WHERE content_hash LIKE ? OR content_hash LIKE ? LIMIT 2'
        );
        $st->execute([$hash . '%', '%:' . $hash . '%']);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) === 1) {
            return $rows[0];
        }
    }

    foreach ([['filename', $clip], ['title', $stem]] as [$col, $val]) {
        $st = $db->prepare("SELECT id, title, filename, license_id FROM tracks WHERE $col = ? LIMIT 2");
        $st->execute([$val]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) === 1) {
            return $rows[0];
        }
    }
    return null;
}

function prod_parse_edl(string $text, float $fps): array
{
    $tc = '(\d{1,3}:\d{2}:\d{2}[:;.]\d{2})';
    $re = '/^(\d{3,6})\s+(\S+)\s+(\S+)\s+([A-Z]\d*)\s+(?:(\d+)\s+)?'
        . $tc . '\s+' . $tc . '\s+' . $tc . '\s+' . $tc . '\s*$/';

    $events = [];
    $cur    = null;
    foreach (preg_split('/\R/', $text) as $line) {
        $line = rtrim($line);
        if (preg_match($re, $line, $m)) {
            if ($cur === null || $cur['no'] !== $m[1]) {
                if ($cur !== null) {
                    $events[] = $cur;
                }
                $cur = ['no' => $m[1], 'lines' => [], 'from' => null, 'to' => null];
            }
            $cur['lines'][] = ['track' => $m[3], 'trans' => $m[4], 'in' => $m[8], 'out' => $m[9]];
        } elseif ($cur !== null && preg_match('/^\*\s*FROM CLIP NAME:\s*(.*)$/i', $line, $m)) {
            $cur['from'] = trim($m[1]);
        } elseif ($cur !== null && preg_match('/^\*\s*TO CLIP NAME:\s*(.*)$/i', $line, $m)) {
            $cur['to'] = trim($m[1]);
        }
    }
    if ($cur !== null) {
        $events[] = $cur;
    }
    if (count($events) > 20000) {
        throw new InvalidArgumentException('File has too many events');
    }

    $segs = [];
    foreach ($events as $ev) {
        foreach ($ev['lines'] as $ln) {
            $in  = prod_tc($ln['in'], $fps);
            $out = prod_tc($ln['out'], $fps);
            if ($in === null || $out === null || $out <= $in) {
                continue;
            }
            $isCut = $ln['trans'][0] === 'C';
            $clip  = $isCut ? ($ev['from'] ?: $ev['to']) : ($ev['to'] ?: $ev['from']);
            if ($clip === null || $clip === '') {
                continue;
            }
            $segs[] = ['track' => prod_norm_track($ln['track']), 'clip' => $clip, 'in' => $in, 'out' => $out];
        }
    }
    usort($segs, static fn($a, $b) => [$a['in'], $a['out']] <=> [$b['in'], $b['out']]);
    return $segs;
}

function prod_import(PDO $db, int $pid, string $path, float $fps, float $offset,
                     array $tracks, bool $skipVideo, bool $merge): array
{
    $segs = prod_parse_edl(prod_read_text($path), $fps);
    if (!$segs) {
        throw new InvalidArgumentException('No events found. Export the timeline as "EDL with audio".');
    }

    $res  = ['imported' => 0, 'matched' => 0, 'external' => 0, 'skipped' => 0];
    $keep = [];
    foreach ($segs as $s) {
        if ($s['track'][0] !== 'A' && $s['track'] !== 'B') {
            continue;
        }
        if ($tracks && !in_array($s['track'], $tracks, true)) {
            $res['skipped']++;
            continue;
        }
        $ext = strtolower(pathinfo($s['clip'], PATHINFO_EXTENSION));
        if ($skipVideo && in_array($ext, prod_skip_ext(), true)) {
            $res['skipped']++;
            continue;
        }
        $keep[] = $s;
    }

    if ($merge) {
        $merged = [];
        $last   = [];
        foreach ($keep as $s) {
            $k = $s['track'] . '|' . $s['clip'];
            if (isset($last[$k]) && $s['in'] - $merged[$last[$k]]['out'] <= PRODUCTION_IMPORT_MERGE_GAP) {
                $merged[$last[$k]]['out'] = max($merged[$last[$k]]['out'], $s['out']);
                continue;
            }
            $merged[] = $s;
            $last[$k] = array_key_last($merged);
        }
        $keep = $merged;
    }

    $ins = $db->prepare(
        'INSERT INTO production_usages (production_id, track_id, license_id, title, time_in, time_out)
         VALUES (?,?,?,?,?,?)'
    );
    $seen  = [];
    $cache = [];

    $db->beginTransaction();
    try {
        foreach ($keep as $s) {
            $sin  = max(0, (int)round($s['in'] - $offset));
            $sout = max($sin, (int)round($s['out'] - $offset));
            $key  = $s['clip'] . '|' . $sin . '|' . $sout;
            if (isset($seen[$key])) {
                $res['skipped']++;
                continue;
            }
            $seen[$key] = true;

            if (!array_key_exists($s['clip'], $cache)) {
                $cache[$s['clip']] = prod_match_track($db, $s['clip']);
            }
            $t = $cache[$s['clip']];

            if ($t) {
                $title = (string)($t['title'] ?: pathinfo((string)$t['filename'], PATHINFO_FILENAME));
                $ins->execute([$pid, (int)$t['id'], $t['license_id'] !== null ? (int)$t['license_id'] : null,
                               mb_substr($title, 0, 255), $sin, $sout]);
                $res['matched']++;
            } else {
                $title = pathinfo($s['clip'], PATHINFO_FILENAME);
                $title = trim(preg_replace('/\s*\[[0-9a-f]{8,64}\]/i', '', $title) ?? $title);
                $ins->execute([$pid, null, null, mb_substr($title !== '' ? $title : $s['clip'], 0, 255), $sin, $sout]);
                $res['external']++;
            }
            $res['imported']++;
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return $res;
}

/** Validates the upload and request fields, then runs the import. Throws InvalidArgumentException. */
function prod_import_request(PDO $db, int $pid, array $in, ?array $file): array
{
    if (!$file || (int)$file['error'] !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Upload failed');
    }
    if ((int)$file['size'] > PRODUCTION_IMPORT_MAX_BYTES) {
        throw new InvalidArgumentException('File is too large');
    }
    $fps = (float)($in['fps'] ?? PRODUCTION_IMPORT_FPS);
    if ($fps < 1 || $fps > 120) {
        throw new InvalidArgumentException('Invalid frame rate');
    }
    $offStr = trim((string)($in['offset'] ?? '')) ?: '00:00:00:00';
    $off    = prod_tc($offStr, $fps);
    if ($off === null) {
        throw new InvalidArgumentException('Timeline start must be HH:MM:SS:FF');
    }
    $tracks = array_map(
        'prod_norm_track',
        preg_split('/[\s,;]+/', (string)($in['tracks'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: []
    );
    return prod_import(
        $db, $pid, (string)$file['tmp_name'], $fps, $off, $tracks,
        ($in['skip_video'] ?? '1') === '1',
        ($in['merge'] ?? '1') === '1'
    );
}