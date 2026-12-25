<?php
declare(strict_types=1);

// Common Helper: fmtDuration(), thumbUrl(), starCell(), folderLink(), icon()
require_once __DIR__ . '/index_api.php';

const VIEW_TRACK_COLS = 't.id, t.title, t.filename, t.folder, t.album, t.track_number, t.duration_sec,
    t.bpm, t.musical_key, t.intensity, t.rating, t.favorite, t.composer, t.missing, t.parentId, t.typ, t.ai';

const VIEW_TAG_ORDER = ['stil' => 'Style', 'mood' => 'Mood', 'szene' => 'Scene', 'setting' => 'Setting'];

function displayTitle(array $r): string
{
    return (string)(($r['title'] ?? '') ?: pathinfo((string)($r['filename'] ?? ''), PATHINFO_FILENAME));
}

/**
 * Loads Main Song, Parent-Song, Child-Songs, Songs from same album and tags
 */
function view_load(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT t.* FROM tracks t WHERE t.id = ?');
    $st->execute([$id]);
    $main = $st->fetch();
    if (!$main) {
        return null;
    }

    $parent = null;
    if ($main['parentId'] !== null) {
        $st = $pdo->prepare('SELECT id, title, filename FROM tracks WHERE id = ?');
        $st->execute([(int)$main['parentId']]);
        $parent = $st->fetch() ?: null;
    }

    $st = $pdo->prepare(
        'SELECT ' . VIEW_TRACK_COLS . "
         FROM tracks t
         WHERE t.parentId = ? AND t.missing = 0
         ORDER BY REPLACE(t.folder, '/', CHAR(1)), t.filename, t.id"
    );
    $st->execute([$id]);
    $children = $st->fetchAll();

    $album = [];
    $albumName = trim((string)($main['album'] ?? ''));
    if ($albumName !== '') {
        $st = $pdo->prepare(
            'SELECT ' . VIEW_TRACK_COLS . '
             FROM tracks t
             WHERE t.album = ? AND t.missing = 0
             ORDER BY t.track_number IS NULL, t.track_number ASC, t.filename ASC, t.id ASC
             LIMIT 500'
        );
        $st->execute([$albumName]);
        $album = $st->fetchAll();
    }

    $prev = $next = null;
    foreach ($album as $i => $a) {
        if ((int)$a['id'] === $id) {
            $prev = isset($album[$i - 1]) ? (int)$album[$i - 1]['id'] : null;
            $next = isset($album[$i + 1]) ? (int)$album[$i + 1]['id'] : null;
            break;
        }
    }

    $ids = array_values(array_unique(array_merge(
        [$id], array_map('intval', array_column($children, 'id')), array_map('intval', array_column($album, 'id'))
    )));
    $tags = [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare(
        "SELECT tt.track_id, tg.id, tg.category, tg.name
         FROM track_tags tt JOIN tags tg ON tg.id = tt.tag_id
         WHERE tt.track_id IN ($in) AND tg.category IN ('stil','mood','szene','setting')
         ORDER BY tg.name"
    );
    $st->execute($ids);
    foreach ($st as $r) {
        $tags[$r['track_id']][$r['category']][] = $r;
    }

    return [
        'main' => $main, 'parent' => $parent, 'children' => $children, 'album' => $album,
        'tags' => $tags, 'prev' => $prev, 'next' => $next,
    ];
}

function view_tag_link(string $cat, array $tg): string
{
    return '<a class="tag ' . h($cat) . '" href="index.php?'
         . h(http_build_query(['typ' => 'all', $cat => (int)$tg['id']]))
         . '" title="filter by this tag in the list">' . h((string)$tg['name']) . '</a>';
}

function view_tag_cell(string $cat, array $tags): string
{
    $out = '<td>';
    foreach ($tags as $tg) {
        $out .= view_tag_link($cat, $tg);
    }
    return $out . '</td>';
}

function view_tag_chips(array $tagsOfTrack): string
{
    $out = '';
    foreach (VIEW_TAG_ORDER as $cat => $label) {
        foreach ($tagsOfTrack[$cat] ?? [] as $tg) {
            $out .= view_tag_link($cat, $tg);
        }
    }
    return $out;
}

function view_stars(int $trackId, ?int $rating): string
{
    $r = $rating ?? 0;
    $out = '<span class="stars" data-track="' . $trackId . '" data-rating="' . $r . '"'
         . ' title="Rate by clicking, clicking to the current value deletes the rating">';
    for ($i = 1; $i <= 5; $i++) {
        $out .= '<span class="star' . ($i <= $r ? ' on' : '') . '" data-v="' . $i . '">★</span>';
    }
    return $out . '</span>';
}

function view_fmt_size($bytes): string
{
    if ($bytes === null || $bytes === '') {
        return '';
    }
    $b = (float)$bytes;
    foreach (['Byte', 'KB', 'MB', 'GB'] as $i => $unit) {
        if ($b < 1024 || $unit === 'GB') {
            return ($i === 0 ? (string)(int)$b : number_format($b, 1, ',', '')) . ' ' . $unit;
        }
        $b /= 1024;
    }
    return '';
}

/** @return array<int, array{0:string,1:string}> Pairs from Description and ready HTML */
function view_details(array $m): array
{
    $rows = [];
    $add = static function (string $label, ?string $html) use (&$rows): void {
        if ($html !== null && $html !== '') {
            $rows[] = [$label, $html];
        }
    };
    $txt = static fn(string $k): ?string => (isset($m[$k]) && trim((string)$m[$k]) !== '') ? h((string)$m[$k]) : null;
    $bool = static function (string $k) use ($m): ?string {
        if (!array_key_exists($k, $m) || $m[$k] === null || $m[$k] === '') {
            return null;
        }
        return is_numeric($m[$k]) ? (((int)$m[$k] === 1) ? 'ja' : 'nein') : h((string)$m[$k]);
    };

    $add('Composer', $txt('composer'));
    $add('Album Artist', $txt('album_artist'));
    if (trim((string)($m['album'] ?? '')) !== '') {
        $add('Album', '<a href="index.php?' . h(http_build_query(['typ' => 'all', 'album' => $m['album']])) . '">'
            . h((string)$m['album']) . '</a>');
    }
    $add('Track-Nr.', $txt('track_number'));
    $add('Subtitle', $txt('subtitle'));
    $add('Year', $txt('year'));
    $add('Publisher', $txt('publisher'));
    $add('Encoded by', $txt('encoded_by'));
    $add('BPM', $txt('bpm'));
    $add('Musical Key', $txt('musical_key'));
    $add('Intensity', $txt('intensity'));
    $add('Duration', isset($m['duration_sec']) && $m['duration_sec'] !== null ? fmtDuration($m['duration_sec']) : null);

    $fmt = [];
    if (!empty($m['samplerate'])) {
        $fmt[] = rtrim(rtrim(number_format(((float)$m['samplerate']) / 1000, 1, ',', ''), '0'), ',') . ' kHz';
    }
    if (!empty($m['bitdepth'])) {
        $fmt[] = (int)$m['bitdepth'] . ' Bit';
    }
    if (!empty($m['channels'])) {
        $c = (int)$m['channels'];
        $fmt[] = $c === 1 ? 'Mono' : ($c === 2 ? 'Stereo' : $c . ' Kanäle');
    }
    $add('Format', $fmt ? h(implode(' · ', $fmt)) : null);

    $add('Type', $txt('typ'));
    $add('Loopable', $bool('is_loopable'));
    $add('Vocals', $bool('vocals'));
    $add('File Type', isset($m['ext']) ? h(strtoupper((string)$m['ext'])) : null);
    $add('Size', h(view_fmt_size($m['size_bytes'] ?? null)));
    $add('Filename', $txt('filename'));
    $add('Folder', FolderLabel((string)($m['folder'] ?? '')));
    $add('Note', $txt('note'));
    return $rows;
}

function player_icon(string $name): string
{
    $shapes = [
        'play'  => '<polygon points="6,4 20,12 6,20"/>',
        'pause' => '<rect x="5" y="4" width="4" height="16"/><rect x="15" y="4" width="4" height="16"/>',
        'prev'  => '<rect x="5" y="4" width="3" height="16"/><polygon points="20,4 9,12 20,20"/>',
        'next'  => '<rect x="16" y="4" width="3" height="16"/><polygon points="4,4 15,12 4,20"/>',
    ];
    return '<svg class="i-' . $name . '" viewBox="0 0 24 24" aria-hidden="true">' . ($shapes[$name] ?? '') . '</svg>';
}


/** "tags 80% · bpm 95%" for the score tooltip. */
function similar_hint(array $parts): string
{
    $out = [];
    foreach ($parts as $name => $value) {
        if ($value !== null) {
            $out[] = $name . ' ' . round($value * 100) . '%';
        }
    }
    return implode(' · ', $out);
}
