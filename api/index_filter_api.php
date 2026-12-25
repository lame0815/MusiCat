<?php
declare(strict_types=1);

const INDEX_FILTER_KINDS = ['composer', 'album', 'folder'];
// Folder without leading/trailing separators, backslashes normalized to "/"
const INDEX_FOLDER_NORM  = "TRIM(BOTH '/' FROM REPLACE(folder, '\\\\', '/'))";

/**
 * SQL condition for a folder filter (the folder and all its subfolders).
 * @return array{0:string,1:array} condition and parameters
 */
function index_folder_condition(string $folder): array {
    $folder = trim(str_replace('\\', '/', $folder), '/');
    $like   = str_replace(['|', '%', '_'], ['||', '|%', '|_'], $folder) . '/%';
    return [
        '(' . INDEX_FOLDER_NORM . ' = ? OR ' . INDEX_FOLDER_NORM . " LIKE ? ESCAPE '|')",
        [$folder, $like],
    ];
}

/** Composer / album list with counts, alphabetical. */
function index_filter_list(PDO $pdo, string $kind): array {
    $col = $kind === 'album' ? 'album' : 'composer';
    $rows = $pdo->query(
        "SELECT $col AS v, COUNT(*) AS c FROM tracks
         WHERE parentId IS NULL AND $col IS NOT NULL AND $col <> ''
         GROUP BY $col ORDER BY $col"
    )->fetchAll();
    return array_map(static fn(array $r): array => ['value' => (string)$r['v'], 'count' => (int)$r['c']], $rows);
}

/** Folder tree with track counts per subtree. */
function index_filter_tree(PDO $pdo): array {
    $rows = $pdo->query(
        'SELECT folder, COUNT(*) AS c FROM tracks WHERE parentId IS NULL GROUP BY folder'
    )->fetchAll();

    $root = ['children' => []];
    foreach ($rows as $r) {
        $path = trim(str_replace('\\', '/', (string)$r['folder']), '/');
        if ($path === '') {
            continue;
        }
        $node = &$root;
        $acc = '';
        foreach (explode('/', $path) as $part) {
            $acc = $acc === '' ? $part : $acc . '/' . $part;
            if (!isset($node['children'][$part])) {
                $node['children'][$part] = ['name' => $part, 'path' => $acc, 'count' => 0, 'children' => []];
            }
            $node['children'][$part]['count'] += (int)$r['c'];
            $node = &$node['children'][$part];
        }
        unset($node);
    }

    $toList = function (array $children) use (&$toList): array {
        uksort($children, 'strcasecmp');
        $out = [];
        foreach ($children as $c) {
            $c['children'] = $toList($c['children']);
            $out[] = $c;
        }
        return $out;
    };
    return $toList($root['children']);
}

/* ---------- JSON endpoint (only when called directly) ---------- */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    require __DIR__ . '/../config.php';
    require __DIR__ . '/../auth.php';

    auth_require('view');
    session_write_close();

    header('Content-Type: application/json; charset=UTF-8');
    $kind = (string)($_GET['kind'] ?? '');
    if (!in_array($kind, INDEX_FILTER_KINDS, true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid kind']);
        exit;
    }
    $pdo = db();
    $payload = $kind === 'folder'
        ? ['kind' => $kind, 'tree' => index_filter_tree($pdo)]
        : ['kind' => $kind, 'items' => index_filter_list($pdo, $kind)];
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}