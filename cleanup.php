<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/api/cleanup_api.php';

auth_require('cleanup');

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$pdo    = db();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $errors[] = 'Invalid security token. Please reload the page.';
    } else {
        $ids = cleanup_ids($_POST['ids'] ?? []);
        if (!$ids) {
            $errors[] = 'No entries selected.';
        } else {
            try {
                $deleted = cleanup_delete($pdo, $ids);
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                header('Location: cleanup.php?' . http_build_query([
                    'deleted'  => $deleted,
                    'page'     => max(1, (int)($_POST['page'] ?? 1)),
                    'per_page' => cleanup_per_page($_POST['per_page'] ?? CLEANUP_PER_PAGE_DEFAULT),
                ]));
                exit;
            } catch (Throwable $e) {
                $errors[] = 'Delete failed: ' . $e->getMessage();
            }
        }
    }
}

$perPage = cleanup_per_page($_GET['per_page'] ?? $_POST['per_page'] ?? CLEANUP_PER_PAGE_DEFAULT);
$total   = cleanup_count($pdo);
$pages   = max(1, (int)ceil($total / $perPage));
$page    = min(max(1, (int)($_GET['page'] ?? $_POST['page'] ?? 1)), $pages);
$offset  = ($page - 1) * $perPage;

$rows         = cleanup_rows($pdo, $perPage, $offset);
$tagsByTrack  = cleanup_tags_by_track($pdo, $rows);
$columns      = $rows ? array_keys($rows[0]) : [];
$deletedCount = isset($_GET['deleted']) ? (int)$_GET['deleted'] : null;
$from         = $total === 0 ? 0 : $offset + 1;
$to           = min($offset + $perPage, $total);
$pagerHtml    = cleanup_pager($page, $pages, $perPage);

$jsVersion = (int)@filemtime(__DIR__ . '/cleanup.js');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Clean up – missing entries</title>
<link rel="stylesheet" href="style.css?v=<?= (int)@filemtime(__DIR__ . '/style.css') ?>">
</head>
<body>
<?php $siteTitle = 'Music Database'; require __DIR__ . '/header.php'; ?>

<h1>Clean up missing entries</h1>
<p><a class="btn primary" href="settings.php">← Settings</a></p>

<?php if ($deletedCount !== null): ?>
  <div class="msg ok"><?= $deletedCount ?> entries deleted.</div>
<?php endif; ?>
<?php foreach ($errors as $e): ?><div class="msg err"><?= h($e) ?></div><?php endforeach; ?>

<p class="muted">
  <?= $total ?> entries with <code>missing = 1</code>.
  Deleting removes the entries including their tag assignments. The audio files themselves are not touched.
  Child tracks of deleted entries become regular entries again.
</p>

<?php if (!$rows): ?>
  <div class="msg ok">There are no missing entries.</div>
<?php else: ?>

<div class="pagebar">
  <span class="muted">Entries <?= $from ?>–<?= $to ?> of <?= $total ?></span>
  <?= $pagerHtml ?>
  <form method="get" class="perpage" id="perPageForm">
    <label for="pp">Per page</label>
    <select id="pp" name="per_page">
      <?php foreach (CLEANUP_PER_PAGE_OPTIONS as $opt): ?>
        <option value="<?= $opt ?>" <?= $opt === $perPage ? 'selected' : '' ?>><?= $opt ?></option>
      <?php endforeach; ?>
    </select>
    <input type="hidden" name="page" value="1">
  </form>
</div>

<form method="post" id="delForm">
  <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
  <input type="hidden" name="page" value="<?= $page ?>">
  <input type="hidden" name="per_page" value="<?= $perPage ?>">

  <div class="bar">
    <button type="submit" id="delBtn" class="danger" disabled>Delete selected (<span id="cnt">0</span>)</button>
    <a class="btn" href="index.php">To list</a>
    <span class="muted">The selection applies to this page only.</span>
  </div>

  <div class="wrap">
    <table>
      <thead>
        <tr>
          <th class="chk"><input type="checkbox" id="all" title="All on this page"></th>
          <?php foreach ($columns as $c): ?><th><?= h($c) ?></th><?php endforeach; ?>
          <th>tags</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td class="chk"><input type="checkbox" class="sel" name="ids[]" value="<?= (int)$r['id'] ?>"></td>
          <?php foreach ($columns as $c): ?><td><?= cleanup_cell($r[$c]) ?></td><?php endforeach; ?>
          <td><?= isset($tagsByTrack[$r['id']]) ? cleanup_cell(implode(' · ', $tagsByTrack[$r['id']])) : '<span class="null">–</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</form>

<div class="pagebar">
  <span class="muted">Entries <?= $from ?>–<?= $to ?> of <?= $total ?></span>
  <?= $pagerHtml ?>
</div>

<?php endif; ?>

<script src="./cleanup.js?v=<?= $jsVersion ?>" defer></script>
</body>
</html>