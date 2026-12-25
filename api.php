<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';

session_start();
header('Content-Type: application/json; charset=utf-8');

function out(array $data, int $code = 200): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    out(['error' => 'POST only.'], 405);
}

$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) {
    out(['error' => 'Invalid Request.'], 400);
}

$token = (string)($_SESSION['api_csrf'] ?? '');
if ($token === '' || !hash_equals($token, (string)($in['csrf'] ?? ''))) {
    out(['error' => 'Security-Token invalid. Bitte Seite neu laden.'], 403);
}

$pdo = db();
$action  = (string)($in['action'] ?? '');
$trackId = (int)($in['id'] ?? 0);

if ($trackId <= 0) {
    out(['error' => 'Ungültige ID.'], 400);
}
$st = $pdo->prepare('SELECT id FROM tracks WHERE id = ?');
$st->execute([$trackId]);
if (!$st->fetchColumn()) {
    out(['error' => 'Eintrag nicht gefunden.'], 404);
}

try {
    if ($action === 'set_rating') {    	
    	auth_require_api('view'); 
        $value = (int)($in['value'] ?? 0);
        if ($value < 0 || $value > 5) {
            out(['error' => 'Rating muss zwischen 0 und 5 liegen.'], 400);
        }
        $pdo->prepare('UPDATE tracks SET rating = ? WHERE id = ?')
            ->execute([$value === 0 ? null : $value, $trackId]);
        out(['ok' => true, 'rating' => $value]);
    }

    if ($action === 'toggle_tag') {
    	auth_require('edit'); 
        $cat = (string)($in['category'] ?? '');
        if (!in_array($cat, ['stil', 'mood'], true)) {
            out(['error' => 'Invalid Category.'], 400);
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
                    out(['error' => 'Tag konnte nicht angelegt werden. Es existiert evtl. schon mit anderer Groß-/Kleinschreibung (Sortierung von tags.name prüfen).'], 409);
                }
            }
        } else {
            $tid = (int)($in['tag_id'] ?? 0);
            $sel = $pdo->prepare('SELECT id, name FROM tags WHERE id = ? AND category = ?');
            $sel->execute([$tid, $cat]);
            $tag = $sel->fetch();
            if (!$tag) {
                out(['error' => 'Tag nicht gefunden.'], 404);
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

    out(['error' => 'Unbekannte Aktion.'], 400);
} catch (Throwable $e) {
    out(['error' => 'Serverfehler: ' . $e->getMessage()], 500);
}
