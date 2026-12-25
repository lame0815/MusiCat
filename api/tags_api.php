<?php
declare(strict_types=1);

function tags_csrf(): string
{
    if (empty($_SESSION['tags_csrf'])) {
        $_SESSION['tags_csrf'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['tags_csrf'];
}

/** Known categories plus any other category found in the database. */
function tags_categories(PDO $pdo): array
{
    $cats = TAG_ADMIN_CATS;
    foreach ($pdo->query('SELECT DISTINCT category FROM tags') as $r) {
        if (!isset($cats[$r['category']])) {
            $cats[$r['category']] = (string)$r['category'];
        }
    }
    return $cats;
}

function tags_flash(string $type, string $msg): void
{
    $_SESSION['flash'] = [$type, $msg];
}

/** @return array{0:string,1:string}|null */
function tags_take_flash(): ?array
{
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function tags_clean_name(mixed $v): string
{
    return trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$v) ?? '');
}

function tags_exists(PDO $pdo, string $cat, string $name, int $exceptId = 0): bool
{
    $st = $pdo->prepare('SELECT id FROM tags WHERE category = ? AND BINARY name = BINARY ? AND id <> ? LIMIT 1');
    $st->execute([$cat, $name, $exceptId]);
    return (bool)$st->fetchColumn();
}

/** Filter and sort state from the request. */
function tags_state(array $src, array $cats): array
{
    $cat = (string)($src['cat'] ?? '');
    return [
        'cat'  => isset($cats[$cat]) ? $cat : '',
        'q'    => trim((string)($src['q'] ?? '')),
        'sort' => in_array($src['sort'] ?? '', ['cat', 'name', 'count'], true) ? (string)$src['sort'] : 'cat',
        'dir'  => (($src['dir'] ?? 'asc') === 'desc') ? 'desc' : 'asc',
    ];
}

function tags_query(array $state, array $override = []): string
{
    return http_build_query(array_filter(
        array_merge($state, $override),
        static fn($v) => $v !== ''
    ));
}

function tags_sort_link(array $state, string $col, string $label): string
{
    $newDir = ($state['sort'] === $col && $state['dir'] === 'asc') ? 'desc' : 'asc';
    $arrow  = $state['sort'] === $col ? ($state['dir'] === 'asc' ? ' ▲' : ' ▼') : '';
    return '<a href="?' . h(tags_query($state, ['sort' => $col, 'dir' => $newDir])) . '">' . h($label) . $arrow . '</a>';
}

/** Handles a POST action and stores the result as a flash message. */
function tags_handle_post(PDO $pdo, array $cats): void
{
    if (!hash_equals(tags_csrf(), (string)($_POST['csrf'] ?? ''))) {
        tags_flash('err', 'Invalid security token. Please reload the page.');
        return;
    }

    $action = (string)($_POST['action'] ?? '');
    $lenMsg = 'The name must be between 1 and ' . TAG_NAME_MAX . ' characters long.';

    try {
        if ($action === 'add') {
            $cat  = (string)($_POST['category'] ?? '');
            $name = tags_clean_name($_POST['name'] ?? '');
            if (!isset($cats[$cat])) {
                tags_flash('err', 'Invalid category.');
            } elseif ($name === '' || mb_strlen($name) > TAG_NAME_MAX) {
                tags_flash('err', $lenMsg);
            } elseif (tags_exists($pdo, $cat, $name)) {
                tags_flash('err', "The tag “{$name}” already exists in the category {$cats[$cat]}.");
            } else {
                $pdo->prepare('INSERT INTO tags (category, name) VALUES (?, ?)')->execute([$cat, $name]);
                tags_flash('ok', "Tag “{$name}” ({$cats[$cat]}) created.");
            }

        } elseif ($action === 'rename') {
            $id   = (int)($_POST['id'] ?? 0);
            $name = tags_clean_name($_POST['name'] ?? '');
            $st = $pdo->prepare('SELECT id, category, name FROM tags WHERE id = ?');
            $st->execute([$id]);
            $tag = $st->fetch();
            if (!$tag) {
                tags_flash('err', 'Tag not found.');
            } elseif ($name === '' || mb_strlen($name) > TAG_NAME_MAX) {
                tags_flash('err', $lenMsg);
            } elseif ($name === $tag['name']) {
                tags_flash('ok', 'Name unchanged.');
            } elseif (tags_exists($pdo, $tag['category'], $name, $id)) {
                tags_flash('err', "The tag “{$name}” already exists in this category. Rename cancelled. Use “Merge” to combine both.");
            } else {
                $pdo->prepare('UPDATE tags SET name = ? WHERE id = ?')->execute([$name, $id]);
                tags_flash('ok', "Tag “{$tag['name']}” renamed to “{$name}”.");
            }

        } elseif ($action === 'merge') {
            $srcId = (int)($_POST['id'] ?? 0);
            $dstId = (int)($_POST['target'] ?? 0);
            $get = $pdo->prepare('SELECT id, category, name FROM tags WHERE id = ?');
            $get->execute([$srcId]);
            $from = $get->fetch();
            $get->execute([$dstId]);
            $to = $get->fetch();

            if (!$from || !$to) {
                tags_flash('err', 'Source or target tag not found.');
            } elseif ($srcId === $dstId) {
                tags_flash('err', 'Source and target are identical.');
            } elseif ($from['category'] !== $to['category']) {
                tags_flash('err', 'Merging is only possible within one category.');
            } else {
                $pdo->beginTransaction();

                $cnt = $pdo->prepare('SELECT COUNT(*) FROM track_tags WHERE tag_id = ?');
                $cnt->execute([$srcId]);
                $total = (int)$cnt->fetchColumn();

                $move = $pdo->prepare(
                    'INSERT INTO track_tags (track_id, tag_id)
                     SELECT s.track_id, ? FROM track_tags s
                     WHERE s.tag_id = ?
                       AND NOT EXISTS (SELECT 1 FROM track_tags d WHERE d.track_id = s.track_id AND d.tag_id = ?)'
                );
                $move->execute([$dstId, $srcId, $dstId]);
                $moved = $move->rowCount();

                $pdo->prepare('DELETE FROM track_tags WHERE tag_id = ?')->execute([$srcId]);
                $pdo->prepare('DELETE FROM tags WHERE id = ?')->execute([$srcId]);
                $pdo->commit();

                $dup = $total - $moved;
                tags_flash('ok', "Tag “{$from['name']}” merged into “{$to['name']}”: $moved assignments moved"
                    . ($dup > 0 ? ", $dup already existed" : '') . ". The tag “{$from['name']}” was deleted.");
            }

        } elseif ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            $st = $pdo->prepare('SELECT id, category, name FROM tags WHERE id = ?');
            $st->execute([$id]);
            $tag = $st->fetch();
            if (!$tag) {
                tags_flash('err', 'Tag not found.');
            } else {
                $pdo->beginTransaction();
                $rel = $pdo->prepare('DELETE FROM track_tags WHERE tag_id = ?');
                $rel->execute([$id]);
                $removed = $rel->rowCount();
                $pdo->prepare('DELETE FROM tags WHERE id = ?')->execute([$id]);
                $pdo->commit();
                tags_flash('ok', "Tag “{$tag['name']}” deleted ($removed assignments removed).");
            }

        } else {
            tags_flash('err', 'Unknown action.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        tags_flash('err', $e instanceof PDOException && $e->getCode() === '23000'
            ? 'The name collides with an existing tag. Check that tags.name uses the utf8mb4_bin collation (case sensitivity).'
            : 'Error: ' . $e->getMessage());
    }
}

/** Tags with track counts, filtered and sorted. */
function tags_list(PDO $pdo, array $state): array
{
    $orderMap = [
        'cat'   => 'tg.category %1$s, tg.name %1$s',
        'name'  => 'tg.name %1$s, tg.category %1$s',
        'count' => 'active_cnt %1$s, tg.category ASC, tg.name ASC',
    ];
    $orderBy = sprintf($orderMap[$state['sort']], strtoupper($state['dir']));

    $like = '%' . addcslashes($state['q'], '%_\\') . '%';
    $st = $pdo->prepare(
        "SELECT tg.id, tg.category, tg.name,
                COUNT(DISTINCT CASE WHEN t.missing = 0 THEN tt.track_id END) AS active_cnt,
                COUNT(DISTINCT tt.track_id) AS total_cnt
         FROM tags tg
         LEFT JOIN track_tags tt ON tt.tag_id = tg.id
         LEFT JOIN tracks t ON t.id = tt.track_id
         WHERE (? = '' OR tg.category = ?) AND (? = '' OR tg.name LIKE ?)
         GROUP BY tg.id, tg.category, tg.name
         ORDER BY $orderBy"
    );
    $st->execute([$state['cat'], $state['cat'], $state['q'], $like]);
    return $st->fetchAll();
}

/** All tags per category (unfiltered), for the merge target list. */
function tags_all_by_cat(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query(
        'SELECT tg.id, tg.category, tg.name, COUNT(tt.track_id) AS cnt
         FROM tags tg LEFT JOIN track_tags tt ON tt.tag_id = tg.id
         GROUP BY tg.id, tg.category, tg.name ORDER BY tg.name'
    ) as $r) {
        $out[$r['category']][] = ['id' => (int)$r['id'], 'name' => $r['name'], 'cnt' => (int)$r['cnt']];
    }
    return $out;
}
