<?php
declare(strict_types=1);

function cleanup_per_page(mixed $v): int
{
    $n = (int)$v;
    return in_array($n, CLEANUP_PER_PAGE_OPTIONS, true) ? $n : CLEANUP_PER_PAGE_DEFAULT;
}

/** Positive, unique ids from the request. */
function cleanup_ids(mixed $raw): array
{
    return array_values(array_unique(array_filter(
        array_map('intval', (array)$raw),
        static fn(int $v): bool => $v > 0
    )));
}

function cleanup_count(PDO $pdo): int
{
    return (int)$pdo->query('SELECT COUNT(*) FROM tracks WHERE missing = 1')->fetchColumn();
}

function cleanup_rows(PDO $pdo, int $perPage, int $offset): array
{
    return $pdo->query(
        'SELECT * FROM tracks WHERE missing = 1
         ORDER BY REPLACE(folder, \'/\', CHAR(1)), filename, id
         LIMIT ' . $perPage . ' OFFSET ' . $offset
    )->fetchAll();
}

/** @return array<int,string[]> "category: name" labels per track id */
function cleanup_tags_by_track(PDO $pdo, array $rows): array
{
    $out = [];
    if (!$rows) {
        return $out;
    }
    $ids = array_column($rows, 'id');
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $st  = $pdo->prepare(
        "SELECT tt.track_id, tg.category, tg.name
         FROM track_tags tt JOIN tags tg ON tg.id = tt.tag_id
         WHERE tt.track_id IN ($in) ORDER BY tg.category, tg.name"
    );
    $st->execute($ids);
    foreach ($st as $r) {
        $out[$r['track_id']][] = $r['category'] . ': ' . $r['name'];
    }
    return $out;
}

/**
 * Deletes the selected entries (only those with missing = 1) including their tag assignments.
 * Child tracks of deleted entries become regular entries again.
 * @return int number of deleted entries
 */
function cleanup_delete(PDO $pdo, array $ids): int
{
    $pdo->beginTransaction();
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT id FROM tracks WHERE missing = 1 AND id IN ($in)");
        $st->execute($ids);
        $valid = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

        $deleted = 0;
        if ($valid) {
            $vin = implode(',', array_fill(0, count($valid), '?'));
            $pdo->prepare("UPDATE tracks SET parentId = NULL WHERE parentId IN ($vin)")->execute($valid);
            $pdo->prepare("DELETE FROM track_tags WHERE track_id IN ($vin)")->execute($valid);
            $del = $pdo->prepare("DELETE FROM tracks WHERE missing = 1 AND id IN ($vin)");
            $del->execute($valid);
            $deleted = $del->rowCount();
        }
        $pdo->commit();
        return $deleted;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/* ---------- Display helpers ---------- */

function cleanup_cell(mixed $v): string
{
    if ($v === null) {
        return '<span class="null">–</span>';
    }
    $s     = (string)$v;
    $short = mb_strlen($s) > 60 ? mb_substr($s, 0, 60) . '…' : $s;
    return '<span title="' . h($s) . '">' . h($short) . '</span>';
}

function cleanup_page_url(int $p, int $perPage): string
{
    return h('?' . http_build_query(['page' => $p, 'per_page' => $perPage]));
}

function cleanup_pager(int $page, int $pages, int $perPage): string
{
    if ($pages <= 1) {
        return '';
    }
    $link = static fn(int $p, string $label): string
        => '<a class="pg" href="' . cleanup_page_url($p, $perPage) . '">' . $label . '</a>';
    $off  = static fn(string $label): string => '<span class="pg off">' . $label . '</span>';

    $out = '<nav class="pager" aria-label="Pages">';
    $out .= $page > 1 ? $link(1, '« First') . $link($page - 1, '‹') : $off('« First') . $off('‹');

    $show = [1, $pages];
    for ($i = $page - 2; $i <= $page + 2; $i++) {
        if ($i >= 1 && $i <= $pages) {
            $show[] = $i;
        }
    }
    $show = array_values(array_unique($show));
    sort($show);

    $prev = 0;
    foreach ($show as $p) {
        if ($prev && $p - $prev > 1) {
            $out .= '<span class="gap">…</span>';
        }
        $out .= $p === $page
            ? '<span class="pg cur" aria-current="page">' . $p . '</span>'
            : $link($p, (string)$p);
        $prev = $p;
    }

    $out .= $page < $pages ? $link($page + 1, '›') . $link($pages, 'Last »') : $off('›') . $off('Last »');
    return $out . '</nav>';
}
