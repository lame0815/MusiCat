<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';

header('Content-Type: application/json; charset=utf-8');

function out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function dispTitle(array $r): string
{
    $t = trim((string)($r['title'] ?? ''));
    return $t !== '' ? $t : pathinfo((string)$r['filename'], PATHINFO_FILENAME);
}

function parseIds(mixed $raw): array
{
    return array_values(array_unique(array_filter(
        array_map('intval', is_array($raw) ? $raw : []),
        fn($v) => $v > 0
    )));
}

/* ---------- Validate request ---------- */

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    out(['error' => 'POST required.'], 405);
}

$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) {
    out(['error' => 'Invalid request.'], 400);
}

$action = (string)($in['action'] ?? '');

// Permission per action. Unknown actions are rejected immediately.
const ACTION_PERMS = [
    'set_rating'      => 'rate',
    'toggle_favorite' => 'edit',
    'toggle_tag'      => 'tag',
    'group_info'      => 'group',
    'group_apply'     => 'group',
];
if (!isset(ACTION_PERMS[$action])) {
    out(['error' => 'Unknown action.'], 400);
}
auth_require_api(ACTION_PERMS[$action]);   // also starts the session, 401/403 as JSON

if (!auth_check_csrf((string)($in['csrf'] ?? ''))) {
    out(['error' => 'Invalid security token. Please reload the page.'], 403);
}

$pdo = db();

try {

    /* ---------- Grouping: dialog information ---------- */
    if ($action === 'group_info') {
        $ids = parseIds($in['ids'] ?? []);
        if (count($ids) < 2 || count($ids) > 2000) {
            out(['error' => 'Please select at least two tracks.'], 400);
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare(
            "SELECT t.id, t.title, t.filename, t.folder, t.parentId,
                    (SELECT COUNT(*) FROM tracks c WHERE c.parentId = t.id) AS child_count
             FROM tracks t WHERE t.id IN ($ph)
             ORDER BY REPLACE(t.folder, '/', CHAR(1)), t.filename, t.id"
        );
        $st->execute($ids);
        $tracks = [];
        foreach ($st->fetchAll() as $r) {
            $tracks[] = [
                'id'          => (int)$r['id'],
                'title'       => dispTitle($r),
                'folder'      => (string)$r['folder'],
                'parentId'    => $r['parentId'] === null ? null : (int)$r['parentId'],
                'child_count' => (int)$r['child_count'],
            ];
        }
        out(['ok' => true, 'tracks' => $tracks]);
    }

    /* ---------- Grouping: apply ---------- */
    if ($action === 'group_apply') {
        $ids  = parseIds($in['ids'] ?? []);
        $main = (int)($in['main_id'] ?? 0);
        if (count($ids) < 2 || count($ids) > 2000) {
            out(['error' => 'Please select at least two tracks.'], 400);
        }
        if (!in_array($main, $ids, true)) {
            out(['error' => 'The main track must be part of the selection.'], 400);
        }
        $others = array_values(array_diff($ids, [$main]));

        $pdo->beginTransaction();

        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT id, title, filename, parentId FROM tracks WHERE id IN ($ph) FOR UPDATE");
        $st->execute($ids);
        $rows = [];
        foreach ($st->fetchAll() as $r) {
            $rows[(int)$r['id']] = $r;
        }
        if (count($rows) !== count($ids)) {
            $pdo->rollBack();
            out(['error' => 'At least one selected track no longer exists. Please reload the list.'], 409);
        }

        if ($rows[$main]['parentId'] !== null) {
            $pdo->rollBack();
            out(['error' => 'The main track "' . dispTitle($rows[$main]) . '" is itself assigned to another track. '
                          . 'Choose a track without a parent, otherwise a tree structure would result.'], 409);
        }

        $oph = implode(',', array_fill(0, count($others), '?'));
        $st = $pdo->prepare(
            "SELECT id, title, filename, parentId FROM tracks WHERE parentId IN ($oph) ORDER BY parentId, id LIMIT 11"
        );
        $st->execute($others);
        $blocking = $st->fetchAll();
        if ($blocking) {
            $pdo->rollBack();
            $lines = [];
            foreach (array_slice($blocking, 0, 10) as $c) {
                $parent = $rows[(int)$c['parentId']] ?? null;
                $lines[] = '"' . ($parent ? dispTitle($parent) : '#' . $c['parentId']) . '" is the main track of "' . dispTitle($c) . '"';
            }
            $more = count($blocking) > 10 ? "\n…" : '';
            out(['error' => "Grouping not possible: selected tracks (except the main track) must not have sub-tracks.\n"
                          . implode("\n", $lines) . $more], 409);
        }

        $reassigned = 0;
        $already = 0;
        foreach ($others as $oid) {
            $p = $rows[$oid]['parentId'];
            if ($p === null) {
                continue;
            }
            if ((int)$p === $main) {
                $already++;
            } else {
                $reassigned++;
            }
        }

        $upd = $pdo->prepare("UPDATE tracks SET parentId = ? WHERE id IN ($oph)");
        $upd->execute(array_merge([$main], $others));
        $pdo->commit();

        out([
            'ok'         => true,
            'main'       => dispTitle($rows[$main]),
            'updated'    => count($others) - $already,
            'already'    => $already,
            'reassigned' => $reassigned,
        ]);
    }

    /* ---------- Actions for a single track ---------- */
    $trackId = (int)($in['id'] ?? 0);
    if ($trackId <= 0) {
        out(['error' => 'Invalid ID.'], 400);
    }
    $st = $pdo->prepare('SELECT id FROM tracks WHERE id = ?');
    $st->execute([$trackId]);
    if (!$st->fetchColumn()) {
        out(['error' => 'Entry not found.'], 404);
    }

    if ($action === 'set_rating') {
        $value = (int)($in['value'] ?? 0);
        if ($value < 0 || $value > 5) {
            out(['error' => 'Rating must be between 0 and 5.'], 400);
        }
        $pdo->prepare('UPDATE tracks SET rating = ? WHERE id = ?')
            ->execute([$value === 0 ? null : $value, $trackId]);
        out(['ok' => true, 'rating' => $value]);
    }

    if ($action === 'toggle_favorite') {
        $pdo->prepare('UPDATE tracks SET favorite = IF(favorite = 1, 0, 1) WHERE id = ?')->execute([$trackId]);
        $st = $pdo->prepare('SELECT favorite FROM tracks WHERE id = ?');
        $st->execute([$trackId]);
        out(['ok' => true, 'favorite' => (int)$st->fetchColumn() === 1]);
    }

    if ($action === 'toggle_tag') {
        $cat = (string)($in['category'] ?? '');
        if (!in_array($cat, QUICK_TAG_CATS, true)) {
            out(['error' => 'Invalid category.'], 400);
        }
        $on = !empty($in['on']);

        $name = trim((string)($in['name'] ?? ''));
        if ($name !== '') {
            $name = mb_substr($name, 0, 100);
            $sel = $pdo->prepare('SELECT id, name FROM tags WHERE category = ? AND BINARY name = BINARY ?');
            $sel->execute([$cat, $name]);
            $tag = $sel->fetch();
            if (!$tag) {
                try {
                    $pdo->prepare('INSERT INTO tags (category, name) VALUES (?, ?)')->execute([$cat, $name]);
                    $tag = ['id' => (int)$pdo->lastInsertId(), 'name' => $name];
                } catch (PDOException $e) {
                    out(['error' => 'The tag could not be created. It may already exist with different capitalization (check the collation of tags.name).'], 409);
                }
            }
        } else {
            $tid = (int)($in['tag_id'] ?? 0);
            $sel = $pdo->prepare('SELECT id, name FROM tags WHERE id = ? AND category = ?');
            $sel->execute([$tid, $cat]);
            $tag = $sel->fetch();
            if (!$tag) {
                out(['error' => 'Tag not found.'], 404);
            }
        }

        if ($on) {
            $pdo->prepare('INSERT IGNORE INTO track_tags (track_id, tag_id) VALUES (?, ?)')
                ->execute([$trackId, $tag['id']]);
        } else {
            $pdo->prepare('DELETE FROM track_tags WHERE track_id = ? AND tag_id = ?')
                ->execute([$trackId, $tag['id']]);
        }
        out(['ok' => true, 'on' => $on, 'tag' => ['id' => (int)$tag['id'], 'name' => $tag['name'], 'category' => $cat]]);
    }

    out(['error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    out(['error' => 'Server error: ' . $e->getMessage()], 500);
}