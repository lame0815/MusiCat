<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../inc/license.php';
require_once __DIR__ . '/index_filter_api.php';

const INDEX_FROM = 'tracks t LEFT JOIN licenses l ON l.id = t.license_id';

/* ---------- Session / CSRF ---------- */

function index_csrf(): string
{
    return auth_csrf();
}

/* ---------- Parameters ---------- */

function index_params(array $get): array
{
    $typ = (string)($get['typ'] ?? 'music');
    if ($typ !== 'all' && !isset(TYP_VALUES[$typ])) {
        $typ = 'music';
    }

    $tri = static function (string $key) use ($get): string {
        $v = (string)($get[$key] ?? '');
        return in_array($v, ['0', '1'], true) ? $v : '';
    };

    $sort = (string)($get['sort'] ?? 'folder');
    $dir  = (($get['dir'] ?? 'asc') === 'desc') ? 'DESC' : 'ASC';
    $folderKey = "REPLACE(t.folder, '/', CHAR(1))";
    $sortMap = [
        'title'     => 'COALESCE(t.title, t.filename)',
        'bpm'       => 't.bpm',
        'rating'    => 't.rating',
        'intensity' => 't.intensity',
        'duration'  => 't.duration_sec',
        'new'       => 't.created_at',
    ];
    if ($sort === 'folder' || !isset($sortMap[$sort])) {
        $sort = 'folder';
        $orderBy = "$folderKey $dir, t.filename $dir, t.id $dir";
    } else {
        $orderBy = $sortMap[$sort] . " $dir, $folderKey ASC, t.filename ASC, t.id ASC";
    }

    $tagSel = [];
    foreach (TAG_CATS as $cat => $label) {
        $tagSel[$cat] = (int)($get[$cat] ?? 0);
    }

    $licState = (string)($get['lic_state'] ?? '');
    if (!in_array($licState, ['none', 'valid', 'expired'], true)) {
        $licState = '';
    }
    $validity = (string)($get['validity'] ?? '');
    if (!isset(LICENSE_VALIDITY[$validity])) {
        $validity = '';
    }
    $ai = (string)($get['ai'] ?? '');
    if (!in_array($ai, ['only', 'hide'], true)) {
        $ai = '';
    }

    return [
        'q'           => trim((string)($get['q'] ?? '')),
        'typ'         => $typ,
        'loopable'    => $tri('loopable'),
        'vocals'      => $tri('vocals'),
        'composer'    => trim((string)($get['composer'] ?? '')),
        'album'       => trim((string)($get['album'] ?? '')),
        'folder'      => trim((string)($get['folder'] ?? '')),
        'bpmMin'      => ($get['bpm_min'] ?? '') !== '' ? (int)$get['bpm_min'] : null,
        'bpmMax'      => ($get['bpm_max'] ?? '') !== '' ? (int)$get['bpm_max'] : null,
        'ratMin'      => (int)($get['rating_min'] ?? 0),
        'license'     => max(0, (int)($get['license'] ?? 0)),
        'licState'    => $licState,
        'validity'    => $validity,
        'showBlocked' => isset($get['show_blocked']),
        'fav'         => isset($get['fav']),
        'sort'        => $sort,
        'dir'         => $dir,
        'orderBy'     => $orderBy,
        'page'        => max(1, (int)($get['page'] ?? 1)),
        'tagSel'      => $tagSel,
        'ai'          => $ai,
    ];
}

/* ---------- Query ---------- */

function index_like(string $s): string
{
    return '%' . addcslashes($s, '%_\\') . '%';
}

/** @return array{0:string,1:array} */
function index_where(array $p): array
{
    $where  = ['t.missing = 0', 't.parentId IS NULL'];
    $params = [];

    if ($p['typ'] !== 'all') {
        $where[] = 't.typ = ?';
        $params[] = $p['typ'];
    }
    if ($p['q'] !== '') {
        $like = index_like($p['q']);
        $where[] = '(t.title LIKE ? OR t.filename LIKE ? OR t.folder LIKE ? OR t.composer LIKE ? OR t.album LIKE ? OR t.note LIKE ?)';
        array_push($params, $like, $like, $like, $like, $like, $like);
    }
    if ($p['composer'] !== '') {
        $where[] = 't.composer LIKE ?';
        $params[] = index_like($p['composer']);
    }
    if ($p['album'] !== '') {
        $where[] = 't.album LIKE ?';
        $params[] = index_like($p['album']);
    }
    if ($p['folder'] !== '') {
        [$fSql, $fParams] = index_folder_condition($p['folder'], 't.folder');
        $where[]  = $fSql;
        $params   = array_merge($params, $fParams);
    }
    foreach (['loopable' => 'is_loopable', 'vocals' => 'vocals'] as $key => $col) {
        if ($p[$key] === '1') {
            $where[] = "t.$col = 1";
        } elseif ($p[$key] === '0') {
            $where[] = "(t.$col = 0 OR t.$col IS NULL)";
        }
    }
    foreach ($p['tagSel'] as $tagId) {
        if ($tagId > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM track_tags x WHERE x.track_id = t.id AND x.tag_id = ?)';
            $params[] = $tagId;
        }
    }
    if ($p['bpmMin'] !== null) {
        $where[] = 't.bpm >= ?';
        $params[] = $p['bpmMin'];
    }
    if ($p['bpmMax'] !== null) {
        $where[] = 't.bpm <= ?';
        $params[] = $p['bpmMax'];
    }
    if ($p['ratMin'] >= 1 && $p['ratMin'] <= 5) {
        $where[] = 't.rating >= ?';
        $params[] = $p['ratMin'];
    }
    if ($p['license'] > 0) {
        $where[]  = 't.license_id = ?';
        $params[] = $p['license'];
    }
    if ($p['licState'] !== '') {
        $where[]  = license_sql_state() . ' = ?';
        $params[] = $p['licState'];
    }
    if ($p['validity'] !== '') {
        $where[]  = 'l.validity_status = ?';
        $params[] = $p['validity'];
    }
    if ($p['ai'] === 'only') {
        $where[] = 't.ai = 1';
    } elseif ($p['ai'] === 'hide') {
        $where[] = 't.ai = 0';
    }
    if (!$p['showBlocked']) {
        $where[] = 'NOT ' . license_sql_hidden();
    }
    if ($p['fav']) {
        $where[] = 't.favorite = 1';
    }
    return [implode(' AND ', $where), $params];
}

function index_load(PDO $pdo, array $p): array
{
    [$whereSql, $params] = index_where($p);

    $st = $pdo->prepare("SELECT COUNT(*) FROM " . INDEX_FROM . " WHERE $whereSql");
    $st->execute($params);
    $total  = (int)$st->fetchColumn();
    $pages  = max(1, (int)ceil($total / PER_PAGE));
    $page   = min($p['page'], $pages);
    $offset = ($page - 1) * PER_PAGE;

    $st = $pdo->prepare(
        "SELECT t.id, t.title, t.filename, t.folder, t.album, t.duration_sec, t.bpm, t.musical_key,
                t.intensity, t.rating, t.favorite, t.composer, t.content_hash, t.typ, t.ai,
                t.license_id, t.blocked, t.block_note,
                l.label AS lic_label, l.validity_status AS lic_validity,
                l.validity_note AS lic_note, l.valid_until AS lic_until,
                (SELECT COUNT(*) FROM tracks c WHERE c.parentId = t.id) AS child_count
         FROM " . INDEX_FROM . "
         WHERE $whereSql
         ORDER BY {$p['orderBy']}
         LIMIT " . PER_PAGE . " OFFSET " . $offset
    );
    $st->execute($params);
    $rows = $st->fetchAll();

    $tagsByTrack = [];
    if ($rows) {
        $ids = array_column($rows, 'id');
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare(
            "SELECT tt.track_id, tg.id, tg.category, tg.name
             FROM track_tags tt JOIN tags tg ON tg.id = tt.tag_id
             WHERE tt.track_id IN ($in) AND tg.category IN ('stil','mood','szene','setting')
             ORDER BY tg.name"
        );
        $st->execute($ids);
        foreach ($st as $r) {
            $tagsByTrack[$r['track_id']][$r['category']][] = $r;
        }
    }

    $tagOptions = array_fill_keys(array_keys(TAG_CATS), []);
    $st = $pdo->query(
        "SELECT id, category, name FROM tags
         WHERE category IN ('mood','stil','szene','setting') ORDER BY name"
    );
    foreach ($st as $r) {
        $tagOptions[$r['category']][] = $r;
    }

    $tagsJs = [];
    foreach (['stil', 'mood', 'szene', 'setting'] as $c) {
        $tagsJs[$c] = [];
        foreach ($tagOptions[$c] ?? [] as $t) {
            $tagsJs[$c][] = ['id' => (int)$t['id'], 'name' => $t['name']];
        }
    }

    return [
        'rows' => $rows, 'tagsByTrack' => $tagsByTrack, 'tagOptions' => $tagOptions,
        'tagsJs' => $tagsJs, 'total' => $total, 'pages' => $pages, 'page' => $page,
    ];
}

/* ---------- CSV export (all results, no paging) ---------- */

function index_export_csv(PDO $pdo, array $p): void
{
    if (!auth_can('export_permission')) {
        http_response_code(403);
        exit('Forbidden');
    }
    @set_time_limit(0);

    [$whereSql, $params] = index_where($p);
    $st = $pdo->prepare(
        "SELECT t.folder, t.filename, t.title, t.composer
         FROM " . INDEX_FROM . "
         WHERE $whereSql
         ORDER BY {$p['orderBy']}"
    );
    $st->execute($params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="musicat-export-' . date('Ymd-His') . '.csv"');
    header('Cache-Control: no-store');

    $safe = static function (string $v): string {
        return ($v !== '' && strpos("=+-@\t\r", $v[0]) !== false) ? "'" . $v : $v;
    };

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['File path', 'Title', 'Composer'], ';', '"', '');

    while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        $folder = trim((string)($r['folder'] ?? ''), '/\\');
        $file   = (string)$r['filename'];
        $path   = $folder === '' ? $file : $folder . '/' . $file;
        $title  = (string)(($r['title'] ?? '') !== '' ? $r['title'] : pathinfo($file, PATHINFO_FILENAME));
        fputcsv($out, [$safe($path), $safe($title), $safe((string)($r['composer'] ?? ''))], ';', '"', '');
    }
    fclose($out);
}

/* ---------- Display helpers ---------- */

function qs(array $override = []): string
{
    return h(http_build_query(array_filter(
        array_merge($_GET, $override),
        fn($v) => $v !== '' && $v !== null
    )));
}

function sortLink(string $col, string $label, string $cur, string $dir): string
{
    $newDir = ($cur === $col && $dir === 'ASC') ? 'desc' : 'asc';
    $arrow  = $cur === $col ? ($dir === 'ASC' ? ' ▲' : ' ▼') : '';
    return '<a href="?' . qs(['sort' => $col, 'dir' => $newDir, 'page' => 1]) . '">' . h($label) . $arrow . '</a>';
}

function fmtDuration($s): string
{
    if ($s === null) {
        return '–';
    }
    $s = (int)round((float)$s);
    return sprintf('%d:%02d', intdiv($s, 60), $s % 60);
}

function back_url(string $default): string
{
    $b = (string)($_GET['back'] ?? '');
    if ($b !== '' && preg_match('~^[a-z_]+\.php(\?[A-Za-z0-9_=&%.\-]*)?$~', $b)) {
        return $b;
    }
    return $default;
}

function icon(string $name): string
{
    static $paths = [
        'settings' => '<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/>',
        'pencil'   => '<path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/><path d="m15 5 4 4"/>',
        'unlink'   => '<path d="m18.84 12.25 1.72-1.71h-.02a5.004 5.004 0 0 0-.12-7.07 5.006 5.006 0 0 0-6.95 0l-1.72 1.71"/><path d="m5.17 11.75-1.71 1.71a5.004 5.004 0 0 0 .12 7.07 5.006 5.006 0 0 0 6.95 0l1.71-1.71"/><line x1="8" y1="2" x2="8" y2="5"/><line x1="2" y1="8" x2="5" y2="8"/><line x1="16" y1="19" x2="16" y2="22"/><line x1="19" y1="16" x2="22" y2="16"/>',
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
        'folder'   => '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>',
    ];
    return '<svg class="icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor"'
         . ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
         . ($paths[$name] ?? '') . '</svg>';
}

function thumbUrl(?string $contentHash): ?string
{
    $hex = strtolower(preg_replace('/^[a-z0-9]+:/i', '', (string)$contentHash) ?? '');
    if (!preg_match('/^[a-f0-9]{16,128}$/', $hex)) {
        return null;
    }
    $dir = defined('THUMB_DIR') ? rtrim(str_replace('\\', '/', (string)THUMB_DIR), '/') : __DIR__ . '/../thumbdata';
    return is_file($dir . '/' . $hex . '.jpg') ? 'thumbdata/' . $hex . '.jpg' : null;
}

/** Folder link (file: link), used in view.php. */
function folderLink(string $folder, bool $indent = false): string
{
    $url   = localFolderUrl($folder);
    $path  = localFolderPath($folder);
    $depth = $folder === '' ? 0 : substr_count($folder, '/');
    $style = $indent ? ' style="margin-left:' . ($depth * 1.1) . 'rem"' : '';
    return '<a class="folder-link" href="' . h($url) . '" data-path="' . h($path) . '"'
         . ' title="Open folder: ' . h($path) . '"' . $style . '>'
         . '<span class="icon">📂</span><span class="path">'
         . h($folder !== '' ? $folder : '(root folder)') . '</span></a>';
}

/** Folder name as plain text. */
function folderLabel(string $folder, bool $indent = false): string
{
    $depth = $folder === '' ? 0 : substr_count($folder, '/');
    $style = $indent ? ' style="margin-left:' . ($depth * 1.1) . 'rem"' : '';
    return '<span class="folder-label"' . $style . '>📂 '
         . h($folder !== '' ? $folder : '(root folder)') . '</span>';
}

/** Download icon; the file is served by download.php with its original name. */
function downloadLink(int $trackId, bool $locked = false): string
{
    if ($locked) {
        return '<span class="icon-btn disabled" title="Download blocked">' . icon('download') . '</span>';
    }
    return '<a class="icon-btn dl-link" href="download.php?id=' . $trackId . '"'
         . ' title="Download" aria-label="Download">' . icon('download') . '</a>';
}

/** Tag chip that filters the list by this tag (by tag id). */
function tagLink(string $cat, int $tagId, string $name, bool $active = false): string
{
    $href = '?' . qs([$cat => $tagId, 'page' => 1]);
    return '<a class="badge-tag' . ($active ? ' active' : '') . '" href="' . h($href) . '">' . h($name) . '</a>';
}

function tagCell(int $trackId, string $cat, array $tags): string
{
    $out = '<td class="tagcell" data-cat="' . h($cat) . '" data-track="' . $trackId . '">';
    foreach ($tags as $tg) {
        $out .= '<a class="tag ' . h($cat) . '" data-id="' . (int)$tg['id'] . '" href="?'
              . qs([$cat => (int)$tg['id'], 'page' => 1]) . '" title="Filter by this tag">'
              . h((string)$tg['name']) . '</a>';
    }
    $add = auth_can('tag')
        ? '<button type="button" class="addtag" title="Edit tags">＋</button>'
        : '';
    return $out . $add . '</td>';
}

/** Inline tag group (chips + plus button) for the first column. */
function tagInline(int $trackId, string $cat, array $tags): string
{
    $label = (string)(TAG_CATS[$cat] ?? $cat);
    $out = '<span class="tagcell inline" data-cat="' . h($cat) . '" data-track="' . $trackId . '">'
         . '<span class="xlabel">' . h($label) . ':</span>';
    foreach ($tags as $tg) {
        $out .= '<a class="tag ' . h($cat) . '" data-id="' . (int)$tg['id'] . '" href="?'
              . qs([$cat => (int)$tg['id'], 'page' => 1]) . '" title="Filter by this tag">'
              . h((string)$tg['name']) . '</a>';
    }
    if (auth_can('tag')) {
        $out .= '<button type="button" class="addtag" title="Edit ' . h(strtolower($label)) . ' tags">＋</button>';
    }
    return $out . '</span>';
}

function starCell(int $trackId, ?int $rating): string
{
    $r = $rating ?? 0;
    $out = '<td class="stars" data-track="' . $trackId . '" data-rating="' . $r . '"'
         . ' title="Click sets the rating, click on the current value clears it">';
    for ($i = 1; $i <= 5; $i++) {
        $out .= '<span class="star' . ($i <= $r ? ' on' : '') . '" data-v="' . $i . '">★</span>';
    }
    return $out . '</td>';
}

function pagerHtml(int $page, int $pages): string
{
    $out = '<nav class="pager" aria-label="Pages">';
    if ($page > 1) {
        $out .= '<a href="?' . qs(['page' => 1]) . '" title="First page">«</a>'
              . '<a href="?' . qs(['page' => $page - 1]) . '">‹ previous</a>';
    }
    $out .= '<span>Page ' . $page . ' / ' . $pages . '</span>';
    if ($page < $pages) {
        $out .= '<a href="?' . qs(['page' => $page + 1]) . '">next ›</a>'
              . '<a href="?' . qs(['page' => $pages]) . '" title="Last page">»</a>';
    }
    return $out . '</nav>';
}

function triOptions(string $sel): string
{
    $out = '';
    foreach (['' => 'any', '1' => 'yes', '0' => 'no'] as $v => $label) {
        $out .= '<option value="' . $v . '"' . ($sel === (string)$v ? ' selected' : '') . '>' . $label . '</option>';
    }
    return $out;
}

/** License chip (filter by license) plus warning mark. Empty if the track has no license and no warning. */
function licenseChip(array $row): string
{
    $info = license_info($row);
    $out  = '';
    if ($info['id'] > 0) {
        $class = $info['no_download'] ? 'blocked' : ($info['warn'] ? 'warn' : $info['state']);
        $title = 'License #' . $info['id'] . ($info['state'] === 'expired' ? ' (expired)' : '') . ' – filter by this license';
        $out  .= '<a class="badge-lic lic-' . h($class) . '" href="?' . qs(['license' => $info['id'], 'page' => 1]) . '"'
               . ' title="' . h($title) . '">' . h($info['label'] !== '' ? $info['label'] : '#' . $info['id']) . '</a>';
    }
    if ($info['warn']) {
        $out .= '<span class="lic-warn-mark" title="' . h($info['message']) . '">⚠</span>';
    }
    return $out;
}

/** Small icon for the track type (music / sfx). Empty for other types. */
function typeIcon(?string $typ): string
{
    return match ($typ) {
        'music' => '<svg class="ico ico-music" viewBox="0 0 16 16" role="img" aria-label="Music">'
                 . '<title>Music</title><path d="M6 12V3l7-1.5V10"/><circle cx="4.5" cy="12" r="1.7"/><circle cx="11.5" cy="10" r="1.7"/></svg>',
        'sfx'   => '<svg class="ico ico-sfx" viewBox="0 0 16 16" role="img" aria-label="Sound effect">'
                 . '<title>Sound effect</title><path d="M2 7v2M5 5v6M8 2v12M11 4.5v7M14 7v2"/></svg>',
        default => '',
    };
}

/** Small "AI" badge for AI-generated tracks. */
function aiBadge(): string
{
    return '<span class="ai-badge" title="AI generated" aria-label="AI generated">AI</span>';
}

/** Icons shown in front of a track title: type icon and AI badge. */
function trackIcons(array $row): string
{
    return typeIcon($row['typ'] ?? null) . (!empty($row['ai']) ? aiBadge() : '');
}

/** Warning banner for the detail page. */
function licenseNotice(array $info): string
{
    if (!$info['warn']) {
        return '';
    }
    $class = $info['no_download'] ? 'blocked' : 'warn';
    return '<div class="notice ' . $class . '">⚠ ' . h($info['message']) . '</div>';
}

function metaChips(array $row, array $tagsOfTrack): string
{
    $out = licenseChip($row);

    foreach (array_keys(TAG_CATS) as $cat) {
        if (in_array($cat, ['stil', 'mood', 'szene', 'setting'], true)) {
            continue;
        }
        foreach ($tagsOfTrack[$cat] ?? [] as $tag) {
            if (!is_array($tag)) {
                continue;
            }
            $name = (string)($tag['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $out .= '<a class="tag ' . h((string)$cat) . '"'
                  . ' href="?' . qs([$cat => (int)($tag['id'] ?? 0), 'page' => 1]) . '">'
                  . h($name) . '</a>';
        }
    }
    return $out;
}