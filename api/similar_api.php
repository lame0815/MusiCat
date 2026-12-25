<?php
declare(strict_types=1);
$base = 't.missing = 0 AND t.parentId IS NULL AND t.typ = ? AND t.id <> ? AND NOT ' . license_sql_hidden();

/** Camelot code [number, letter] from "Am", "C#m", "Db", "A minor" or "8A"; null if unknown. */
function similar_camelot(?string $key): ?array
{
    $key = trim((string)$key);
    if ($key === '') {
        return null;
    }
    if (preg_match('/^(1[0-2]|[1-9])\s*([ABab])$/', $key, $m)) {
        return [(int)$m[1], strtoupper($m[2])];
    }
    if (!preg_match('/^([A-Ga-g])([#b♯♭]?)\s*(minor|major|min|maj|m)?$/u', $key, $m)) {
        return null;
    }
    static $pitch    = ['C' => 0, 'D' => 2, 'E' => 4, 'F' => 5, 'G' => 7, 'A' => 9, 'B' => 11];
    static $majorNum = [0 => 8, 1 => 3, 2 => 10, 3 => 5, 4 => 12, 5 => 7, 6 => 2, 7 => 9, 8 => 4, 9 => 11, 10 => 6, 11 => 1];

    $n = $pitch[strtoupper($m[1])];
    if ($m[2] === '#' || $m[2] === '♯') {
        $n++;
    } elseif ($m[2] === 'b' || $m[2] === '♭') {
        $n--;
    }
    $n     = ($n + 12) % 12;
    $minor = in_array($m[3] ?? '', ['m', 'min', 'minor'], true);
    if ($minor) {
        $n = ($n + 3) % 12;   // relative major shares the Camelot number
    }
    return [$majorNum[$n], $minor ? 'A' : 'B'];
}

function similar_key_score(?array $a, ?array $b): ?float
{
    if (!$a || !$b) {
        return null;
    }
    if ($a === $b) {
        return 1.0;
    }
    $d = abs($a[0] - $b[0]);
    $d = min($d, 12 - $d);
    if (($a[1] === $b[1] && $d === 1) || ($a[1] !== $b[1] && $d === 0)) {
        return 0.7;
    }
    return 0.0;
}

function similar_bpm_score($a, $b): ?float
{
    $a = (float)$a;
    $b = (float)$b;
    if ($a <= 0 || $b <= 0) {
        return null;
    }
    $best = 0.0;
    foreach ([[1.0, 1.0], [0.5, 0.8], [2.0, 0.8]] as [$f, $factor]) {
        $d    = abs($a - $b * $f) / $a;
        $best = max($best, max(0.0, 1 - $d / SIMILAR_BPM_TOLERANCE) * $factor);
    }
    return $best;
}

/** @param array<string,int[]> $src @param array<string,int[]> $cand tag ids per category */
function similar_tag_score(array $src, array $cand): ?float
{
    $sum = 0.0;
    $wsum = 0.0;
    foreach (SIMILAR_TAG_WEIGHTS as $cat => $w) {
        $a = $src[$cat] ?? [];
        if (!$a) {
            continue;
        }
        $b     = $cand[$cat] ?? [];
        $inter = count(array_intersect($a, $b));
        $union = count(array_unique(array_merge($a, $b)));
        $sum  += $w * ($union ? $inter / $union : 0.0);
        $wsum += $w;
    }
    return $wsum > 0 ? $sum / $wsum : null;
}

/** Returns the most similar main titles for a track, best first. */
function similar_find(PDO $pdo, int $trackId, int $limit = SIMILAR_LIMIT): array
{
    $st = $pdo->prepare('SELECT id, typ, bpm, musical_key, intensity, vocals FROM tracks WHERE id = ?');
    $st->execute([$trackId]);
    $src = $st->fetch();
    if (!$src) {
        return [];
    }

    $base = 't.missing = 0 AND t.parentId IS NULL AND t.typ = ? AND t.id <> ?';
    $ids  = [];

    // Candidates sharing at least one tag
    $st = $pdo->prepare(
        "SELECT t.id FROM track_tags a
         JOIN track_tags b ON b.tag_id = a.tag_id
         JOIN tracks t ON t.id = b.track_id
         WHERE a.track_id = ? AND $base
         GROUP BY t.id ORDER BY COUNT(*) DESC LIMIT " . SIMILAR_CANDIDATES
    );
    $st->execute([$trackId, $src['typ'], $trackId]);
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);

    // Candidates with similar tempo (including half / double time)
    $bpm = (float)($src['bpm'] ?? 0);
    if ($bpm > 0) {
        $tol = SIMILAR_BPM_TOLERANCE;
        $p   = [$src['typ'], $trackId];
        $or  = [];
        foreach ([1.0, 0.5, 2.0] as $f) {
            $center = $bpm / $f;
            $or[]   = 't.bpm BETWEEN ? AND ?';
            array_push($p, $center * (1 - $tol), $center * (1 + $tol));
        }
        $st = $pdo->prepare(
            "SELECT t.id FROM tracks t WHERE $base AND (" . implode(' OR ', $or) . ') LIMIT ' . SIMILAR_CANDIDATES
        );
        $st->execute($p);
        $ids = array_merge($ids, $st->fetchAll(PDO::FETCH_COLUMN));
    }

    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) {
        return [];
    }

    // Tags of source and candidates
    $all = array_merge([$trackId], $ids);
    $in  = implode(',', array_fill(0, count($all), '?'));
    $st  = $pdo->prepare(
        "SELECT tt.track_id, tt.tag_id, g.category
         FROM track_tags tt JOIN tags g ON g.id = tt.tag_id
         WHERE tt.track_id IN ($in)"
    );
    $st->execute($all);
    $tags = [];
    foreach ($st as $r) {
        $tags[(int)$r['track_id']][$r['category']][] = (int)$r['tag_id'];
    }

    $inC = implode(',', array_fill(0, count($ids), '?'));
    $st  = $pdo->prepare(
        "SELECT id, title, filename, folder, bpm, musical_key, intensity, vocals, duration_sec, content_hash
         FROM tracks WHERE id IN ($inC)"
    );
    $st->execute($ids);

    $srcKey  = similar_camelot($src['musical_key'] ?? null);
    $srcTags = $tags[$trackId] ?? [];
    $out     = [];

    foreach ($st as $r) {
        $id    = (int)$r['id'];
        $parts = [
            'tags'      => similar_tag_score($srcTags, $tags[$id] ?? []),
            'bpm'       => similar_bpm_score($src['bpm'], $r['bpm']),
            'key'       => similar_key_score($srcKey, similar_camelot($r['musical_key'])),
            'intensity' => ($src['intensity'] !== null && $r['intensity'] !== null)
                ? max(0.0, 1 - abs((float)$src['intensity'] - (float)$r['intensity']) / SIMILAR_INTENSITY_RANGE)
                : null,
            'vocals'    => ($src['vocals'] !== null && $r['vocals'] !== null)
                ? ((int)$src['vocals'] === (int)$r['vocals'] ? 1.0 : 0.0)
                : null,
        ];

        $sum = 0.0;
        $wsum = 0.0;
        foreach ($parts as $k => $v) {
            if ($v !== null) {
                $sum  += SIMILAR_WEIGHTS[$k] * $v;
                $wsum += SIMILAR_WEIGHTS[$k];
            }
        }
        if ($wsum <= 0 || $sum / $wsum < SIMILAR_MIN_SCORE) {
            continue;
        }
        $r['score'] = (int)round($sum / $wsum * 100);
        $r['parts'] = $parts;
        $out[]      = $r;
    }

    usort($out, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    return array_slice($out, 0, $limit);
}
