<?php
declare(strict_types=1);
require_once __DIR__ . '/productions_import_resolve.php';

function prod_csrf(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
}

function prod_date(mixed $v): ?string
{
    $v = trim((string)$v);
    if ($v === '') {
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) {
        throw new InvalidArgumentException('Date must be YYYY-MM-DD');
    }
    return $v;
}

function prod_time_parse(mixed $v): ?int
{
    $v = trim((string)$v);
    if ($v === '') {
        return null;
    }
    if (!preg_match('/^(\d{1,3}):([0-5]\d):([0-5]\d)$/', $v, $m)) {
        throw new InvalidArgumentException('Time must be HH:MM:SS');
    }
    return (int)$m[1] * 3600 + (int)$m[2] * 60 + (int)$m[3];
}

function prod_time_fmt(?int $s): string
{
    if ($s === null) {
        return '';
    }
    return sprintf('%02d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);
}

/**
 * Productions list. Filters: 'pd' (production date) and 'rd' (release date),
 * each '' (any), 'none' (no date) or a four-digit year.
 */
function prod_list(PDO $db, array $filter = []): array
{
    $where  = [];
    $params = [];
    foreach (['production_date' => 'pd', 'release_date' => 'rd'] as $col => $key) {
        $v = prod_filter_param($filter[$key] ?? '');
        if ($v === 'none') {
            $where[] = "p.$col IS NULL";
        } elseif ($v !== '') {
            $where[]  = "(p.$col >= ? AND p.$col <= ?)";
            $params[] = $v . '-01-01';
            $params[] = $v . '-12-31';
        }
    }

    $st = $db->prepare(
        'SELECT p.*, (SELECT COUNT(*) FROM production_usages u WHERE u.production_id = p.id) AS usage_count
         FROM productions p'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY COALESCE(p.release_date, p.production_date) DESC, p.id DESC'
    );
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Normalizes a date filter value: 'none', a four-digit year, or '' (any). */
function prod_filter_param(mixed $v): string
{
    $v = trim((string)$v);
    return ($v === 'none' || preg_match('/^\d{4}$/', $v)) ? $v : '';
}

/** Distinct years of a date column, newest first. */
function prod_years(PDO $db, string $col): array
{
    if (!in_array($col, ['production_date', 'release_date'], true)) {
        throw new InvalidArgumentException('Invalid column');
    }
    $years = $db->query(
        "SELECT DISTINCT YEAR($col) AS y FROM productions WHERE $col IS NOT NULL ORDER BY y DESC"
    )->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_filter(array_map('strval', $years), static fn(string $y): bool => $y !== '0'));
}

function prod_get(PDO $db, int $id): ?array
{
    $st = $db->prepare('SELECT * FROM productions WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function prod_warnings(array $u, array $prod): array
{
    $w   = [];
    $add = static function (string $level, string $text) use (&$w): void {
        $w[] = ['level' => $level, 'text' => $text];
    };
    $day = static fn($v) => $v ? substr((string)$v, 0, 10) : null;

    $pd = $day($prod['production_date'] ?? null);
    $rd = $day($prod['release_date'] ?? null);

    if ($u['track_id'] !== null && $u['track_title'] === null) {
        $add('info', 'Track no longer exists');
        return $w;
    }
    if ($u['track_id'] === null) {
        return $w;
    }

    if ((int)$u['track_blocked'] === 1 || $u['c_status'] === 'blocked') {
        $add('warn', 'Track is blocked');
    }
    if ($u['c_status'] === 'dispute') {
        $add('warn', 'License is disputed');
    }

    if ($u['license_id'] === null) {
        $add('info', 'License unclear');
    } else {
        if (in_array($u['s_status'], ['unknown', 'legal_review'], true)) {
            $add('info', 'License unclear');
        }
        $from  = $day($u['s_from']);
        $until = $day($u['s_until']);
        if ($until !== null && $pd !== null && $until < $pd) {
            $add('warn', 'License expired before production');
        }
        if ($until !== null && $rd !== null && $until < $rd) {
            $add('note', 'License expires before release');
        }
        if ($from !== null && $pd !== null && $from > $pd) {
            $add('note', 'License not yet valid at production');
        }
    }

    if ($u['cur_license_id'] !== null && (int)$u['cur_license_id'] !== (int)($u['license_id'] ?? 0)) {
        $add('note', 'Track has a newer license');
    }
    return $w;
}

function prod_usages(PDO $db, array $prod): array
{
    $st = $db->prepare(
        'SELECT u.*, t.title AS track_title, t.blocked AS track_blocked, t.license_id AS cur_license_id,
                ls.valid_from AS s_from, ls.valid_until AS s_until, ls.validity_status AS s_status,
                lc.validity_status AS c_status
         FROM production_usages u
         LEFT JOIN tracks t    ON t.id  = u.track_id
         LEFT JOIN licenses ls ON ls.id = u.license_id
         LEFT JOIN licenses lc ON lc.id = t.license_id
         WHERE u.production_id = ?
         ORDER BY (u.time_in IS NULL), u.time_in, u.id'
    );
    $st->execute([(int)$prod['id']]);

    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $in  = $u['time_in']  !== null ? (int)$u['time_in']  : null;
        $end = $u['time_out'] !== null ? (int)$u['time_out'] : null;
        $w   = prod_warnings($u, $prod);
        $out[] = [
            'id'         => (int)$u['id'],
            'track_id'   => $u['track_id'] !== null ? (int)$u['track_id'] : null,
            'license_id' => $u['license_id'] !== null ? (int)$u['license_id'] : null,
            'title'      => $u['title'],
            'time_in'    => prod_time_fmt($in),
            'time_out'   => prod_time_fmt($end),
            'duration'   => ($in !== null && $end !== null) ? prod_time_fmt($end - $in) : '',
            'note'       => (string)$u['note'],
            'warnings'   => $w,
            'can_adopt'  => in_array('Track has a newer license', array_column($w, 'text'), true),
        ];
    }
    return $out;
}

function prod_reply(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function prod_handle(PDO $db): never
{
    $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
    $in     = $isPost ? $_POST : $_GET;
    $action = (string)($in['action'] ?? '');

    try {
        if (!auth_can('view')) {
            prod_reply(['ok' => false, 'error' => 'Forbidden'], 403);
        }

        if ($isPost) {
            $token = (string)($_POST['csrf'] ?? '');
            if (!hash_equals(prod_csrf(), $token)) {
                prod_reply(['ok' => false, 'error' => 'Invalid CSRF token'], 403);
            }
            $needed = $action === 'delete_production' ? 'production_delete' : 'production_edit';
            if (!auth_can($needed)) {
                prod_reply(['ok' => false, 'error' => 'Forbidden'], 403);
            }
        }

        switch ($action) {
        	  case 'import_cues':
                $pid = (int)($in['production_id'] ?? 0);
                if (!prod_get($db, $pid)) {
                    prod_reply(['ok' => false, 'error' => 'Production not found'], 404);
                }
                prod_reply(['ok' => true] + prod_import_request($db, $pid, $in, $_FILES['file'] ?? null));
             case 'search_tracks':
                $q = trim((string)($in['q'] ?? ''));
                if (mb_strlen($q) < 2) {
                    prod_reply(['ok' => true, 'tracks' => [], 'by_hash' => false]);
                }
                $rows   = [];
                $byHash = false;
                $hash   = prod_extract_hash($q);
                        if ($hash !== null) {
                    $st = $db->prepare(
                        'SELECT id, title, filename, folder FROM tracks
                         WHERE content_hash LIKE ? OR content_hash LIKE ?
                         ORDER BY title LIMIT 20'
                    );
                    $st->execute([$hash . '%', '%:' . $hash . '%']);
                    $rows   = $st->fetchAll(PDO::FETCH_ASSOC);
                    $byHash = $rows !== [];
                }
                if (!$rows) {
                    $like = '%' . addcslashes($q, '%_\\') . '%';
                    $st = $db->prepare(
                        'SELECT id, title, filename, folder FROM tracks
                         WHERE title LIKE ? OR filename LIKE ? ORDER BY title LIMIT 20'
                    );
                    $st->execute([$like, $like]);
                    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
                }
                prod_reply(['ok' => true, 'tracks' => $rows, 'by_hash' => $byHash]);
            case 'list_usages':
                $prod = prod_get($db, (int)($in['production_id'] ?? 0));
                if (!$prod) {
                    prod_reply(['ok' => false, 'error' => 'Production not found'], 404);
                }
                prod_reply(['ok' => true, 'usages' => prod_usages($db, $prod)]);

            case 'save_production':
                $id    = (int)($in['id'] ?? 0);
                $title = trim((string)($in['title'] ?? ''));
                if ($title === '') {
                    throw new InvalidArgumentException('Title is required');
                }
                $vals = [
                    $title,
                    trim((string)($in['customer'] ?? '')) ?: null,
                    prod_date($in['production_date'] ?? ''),
                    prod_date($in['release_date'] ?? ''),
                    trim((string)($in['notes'] ?? '')) ?: null,
                ];
                if ($id > 0) {
                    $db->prepare('UPDATE productions SET title=?, customer=?, production_date=?, release_date=?, notes=? WHERE id=?')
                       ->execute([...$vals, $id]);
                } else {
                    $db->prepare('INSERT INTO productions (title, customer, production_date, release_date, notes) VALUES (?,?,?,?,?)')
                       ->execute($vals);
                    $id = (int)$db->lastInsertId();
                }
                prod_reply(['ok' => true, 'id' => $id]);

            case 'delete_production':
                $db->prepare('DELETE FROM productions WHERE id = ?')->execute([(int)($in['id'] ?? 0)]);
                prod_reply(['ok' => true]);

            case 'add_usage':
            case 'update_usage':
                $pid = (int)($in['production_id'] ?? 0);
                if (!prod_get($db, $pid)) {
                    prod_reply(['ok' => false, 'error' => 'Production not found'], 404);
                }
                $tin  = prod_time_parse($in['time_in'] ?? '');
                $tout = prod_time_parse($in['time_out'] ?? '');
                if ($tin !== null && $tout !== null && $tout < $tin) {
                    throw new InvalidArgumentException('End must not be before start');
                }
                $note = trim((string)($in['note'] ?? '')) ?: null;

                if ($action === 'update_usage') {
                    $db->prepare('UPDATE production_usages SET time_in=?, time_out=?, note=? WHERE id=? AND production_id=?')
                       ->execute([$tin, $tout, $note, (int)($in['id'] ?? 0), $pid]);
                    prod_reply(['ok' => true]);
                }

                $trackId = (int)($in['track_id'] ?? 0);
                $licId   = null;
                if ($trackId > 0) {
                    $st = $db->prepare('SELECT title, filename, license_id FROM tracks WHERE id = ?');
                    $st->execute([$trackId]);
                    $t = $st->fetch(PDO::FETCH_ASSOC);
                    if (!$t) {
                        throw new InvalidArgumentException('Track not found');
                    }
                    $title = (string)($t['title'] ?: pathinfo((string)$t['filename'], PATHINFO_FILENAME));
                    $licId = $t['license_id'] !== null ? (int)$t['license_id'] : null;
                } else {
                    $trackId = null;
                    $title   = trim((string)($in['title'] ?? ''));
                    if ($title === '') {
                        throw new InvalidArgumentException('Title is required');
                    }
                }
                $db->prepare('INSERT INTO production_usages (production_id, track_id, license_id, title, time_in, time_out, note) VALUES (?,?,?,?,?,?,?)')
                   ->execute([$pid, $trackId, $licId, mb_substr($title, 0, 255), $tin, $tout, $note]);
                prod_reply(['ok' => true, 'id' => (int)$db->lastInsertId()]);

            case 'delete_usage':
                $db->prepare('DELETE FROM production_usages WHERE id = ? AND production_id = ?')
                   ->execute([(int)($in['id'] ?? 0), (int)($in['production_id'] ?? 0)]);
                prod_reply(['ok' => true]);

            case 'adopt_license':
                $db->prepare(
                    'UPDATE production_usages u JOIN tracks t ON t.id = u.track_id
                     SET u.license_id = t.license_id
                     WHERE u.id = ? AND u.production_id = ?'
                )->execute([(int)($in['id'] ?? 0), (int)($in['production_id'] ?? 0)]);
                prod_reply(['ok' => true]);
                

            case 'link_usage':
                $pid     = (int)($in['production_id'] ?? 0);
                $uid     = (int)($in['id'] ?? 0);
                $trackId = (int)($in['track_id'] ?? 0);

                $st = $db->prepare('SELECT id FROM production_usages WHERE id = ? AND production_id = ? AND track_id IS NULL');
                $st->execute([$uid, $pid]);
                if (!$st->fetchColumn()) {
                    throw new InvalidArgumentException('Entry not found or already linked');
                }
                $st = $db->prepare('SELECT title, filename, license_id FROM tracks WHERE id = ?');
                $st->execute([$trackId]);
                $t = $st->fetch(PDO::FETCH_ASSOC);
                if (!$t) {
                    throw new InvalidArgumentException('Track not found');
                }
                $title = (string)($t['title'] ?: pathinfo((string)$t['filename'], PATHINFO_FILENAME));
                $db->prepare('UPDATE production_usages SET track_id = ?, license_id = ?, title = ? WHERE id = ? AND production_id = ?')
                   ->execute([
                       $trackId,
                       $t['license_id'] !== null ? (int)$t['license_id'] : null,
                       mb_substr($title, 0, 255),
                       $uid,
                       $pid,
                   ]);
                prod_reply(['ok' => true]);

            case 'delete_externals':
                $pid = (int)($in['production_id'] ?? 0);
                if (!prod_get($db, $pid)) {
                    prod_reply(['ok' => false, 'error' => 'Production not found'], 404);
                }
                $st = $db->prepare('DELETE FROM production_usages WHERE production_id = ? AND track_id IS NULL');
                $st->execute([$pid]);
                prod_reply(['ok' => true, 'deleted' => $st->rowCount()]);
            default:
                prod_reply(['ok' => false, 'error' => 'Unknown action'], 400);
        }
    } catch (InvalidArgumentException $e) {
        prod_reply(['ok' => false, 'error' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        error_log($e->getMessage());
        prod_reply(['ok' => false, 'error' => 'Server error'], 500);
    }
}

if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    require dirname(__DIR__) . '/config.php';
    require dirname(__DIR__) . '/auth.php';
    prod_handle(db());
}


function prod_extract_hash(string $q): ?string
{
    if (preg_match('/\[([0-9a-f]{8,64})\]/i', $q, $m)) {
        return strtolower($m[1]);
    }
    if (preg_match('/^[0-9a-f]{8,64}$/i', $q)) {
        return strtolower($q);
    }
    return null;
}


function prod_for_track(PDO $db, int $trackId): array
{
    $st = $db->prepare(
        'SELECT p.id, p.title, p.customer, p.production_date, p.release_date,
                u.time_in, u.time_out, u.note
         FROM production_usages u
         JOIN productions p ON p.id = u.production_id
         WHERE u.track_id = ?
         ORDER BY COALESCE(p.release_date, p.production_date) DESC, p.id DESC, u.time_in'
    );
    $st->execute([$trackId]);

    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r['time_in']  = prod_time_fmt($r['time_in']  !== null ? (int)$r['time_in']  : null);
        $r['time_out'] = prod_time_fmt($r['time_out'] !== null ? (int)$r['time_out'] : null);
        $out[] = $r;
    }
    return $out;
}